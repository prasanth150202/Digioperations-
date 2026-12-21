<?php
// Shopify Admin API access for a brand, in either of the two ways Shopify allows:
//
//  1. 'token'  — a permanent Admin API token (shpat_…) from an app created in the store's admin
//                before Shopify moved custom apps to the Dev Dashboard. Already-connected brands
//                use this and keep working.
//  2. 'client_credentials' — the brand's own Dev Dashboard app: its client ID and client secret.
//                Each time we need Shopify we exchange them for a new Admin API token
//                (POST https://{shop}.myshopify.com/admin/oauth/access_token,
//                 grant_type=client_credentials; Shopify's tokens last 24 hours).
//                Shopify only allows this when the app and the store belong to the same Shopify
//                organization, so the brand creates the app in their own Dev Dashboard, installs it
//                on their store, and shares the client ID and secret with us.
//
// A new token is requested every time the system needs one (each sync, report build or
// connection test); tokens are never stored.

/** Which way this brand connects. Client credentials win when both a client ID and secret are saved. */
function shopifyAuthMode(array $int): string {
    if (($int['shopify_auth_mode'] ?? '') === 'token') return 'token';
    if (trim($int['shopify_client_id'] ?? '') !== '' && trim($int['shopify_client_secret'] ?? '') !== '') return 'client_credentials';
    return 'token';
}

/** Turns "https://x.myshopify.com/admin" or "x.myshopify.com" into "x". */
function shopifyCleanSubdomain(string $sd): string {
    $sd = preg_replace('#^https?://#i', '', trim($sd));
    $sd = preg_replace('#\.myshopify\.com.*$#i', '', $sd);
    return trim($sd, "/ \t\n\r\0\x0B");
}

/**
 * Asks Shopify for a 24-hour Admin API token with the client credentials grant.
 * Returns ['token' => …, 'expires_at' => unix time, 'scope' => …] or ['error' => readable reason].
 */
function shopifyClientCredentialsToken(string $sub, string $clientId, string $clientSecret): array {
    $sub = shopifyCleanSubdomain($sub);
    if ($sub === '' || $clientId === '' || $clientSecret === '') return ['error' => 'Store subdomain, client ID and client secret are all needed.'];
    $ch = curl_init("https://{$sub}.myshopify.com/admin/oauth/access_token");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'client_credentials', 'client_id' => $clientId, 'client_secret' => $clientSecret]),
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    if ($raw === false) return ['error' => "Could not reach {$sub}.myshopify.com ({$curlErr})."];
    $r = json_decode((string)$raw, true) ?: [];
    if ($code === 200 && !empty($r['access_token'])) {
        return ['token' => $r['access_token'], 'expires_at' => time() + (int)($r['expires_in'] ?? 86399), 'scope' => (string)($r['scope'] ?? '')];
    }
    return ['error' => shopifyTokenErrorText($code, $r, $sub)];
}

/** Shopify's token errors, in words the team can act on. */
function shopifyTokenErrorText(int $code, array $r, string $sub): string {
    $err = (string)($r['error'] ?? '');
    $desc = trim((string)($r['error_description'] ?? (is_string($r['errors'] ?? null) ? $r['errors'] : '')));
    $hint = match ($err) {
        'shop_not_permitted' => 'Shopify only gives this kind of token when the app and the store are in the same Shopify organization. Ask the brand to create the app in their own Dev Dashboard (dev.shopify.com) and share that app\'s client ID and secret.',
        'app_not_installed' => 'The app is not installed on this store yet. In the Dev Dashboard, open the app and install it on ' . $sub . '.myshopify.com.',
        'invalid_client' => 'The client ID or client secret is wrong. Copy both again from the app\'s Settings page in the Dev Dashboard.',
        default => '',
    };
    if ($code === 404 && $err === '') $hint = "No Shopify store answered at {$sub}.myshopify.com. Check the store subdomain.";
    $msg = $hint !== '' ? $hint : 'Shopify refused the token request';
    $said = implode(' – ', array_filter([$err, $desc], fn($x) => $x !== ''));
    if ($said !== '') $msg .= " (Shopify: {$said})";
    return $msg . ($code ? " [HTTP {$code}]" : '');
}

/**
 * A new Admin API token for the brand, requested from Shopify every time this is called — no token
 * is stored. Only within one PHP request (one sync, one report build, one connection test) is the
 * token reused, so a single run doesn't ask Shopify several times within the same few seconds.
 * A MySQL named lock keeps two runs from requesting at the same moment, as Shopify asks.
 * The outcome (time of the last good token, or the last error) is saved on the brand for the
 * integrations form; the token itself never is.
 *
 * Returns ['token' => …, 'mode' => 'token'|'client_credentials', 'expires_at' => ?int] or ['error' => …].
 */
function shopifyAccessToken(string $brandId): array {
    static $thisRun = [];
    $b = dbGet('SELECT integrations_json FROM brands WHERE id=?', [$brandId]);
    $int = json_decode($b['integrations_json'] ?? '{}', true) ?: [];
    $mode = shopifyAuthMode($int);
    if ($mode === 'token') {
        $tok = trim($int['shopify_access_token'] ?? '');
        return $tok !== '' ? ['token' => $tok, 'mode' => 'token', 'expires_at' => null] : ['error' => 'No Shopify access token or client ID and secret saved for this brand.'];
    }

    $sub = (string)($int['shopify_subdomain'] ?? '');
    $id = trim($int['shopify_client_id'] ?? '');
    $secret = trim($int['shopify_client_secret'] ?? '');
    $key = $brandId . '|' . md5($sub . '|' . $id . '|' . $secret);
    if (isset($thisRun[$key])) return $thisRun[$key];

    $lock = 'shopify_token_' . substr(md5($brandId), 0, 16);
    $locked = false;
    try { $locked = (bool)db()->query("SELECT GET_LOCK(" . db()->quote($lock) . ", 25)")->fetchColumn(); } catch (Throwable $e) {}
    try {
        $res = shopifyClientCredentialsToken($sub, $id, $secret);
    } finally {
        if ($locked) { try { db()->query("SELECT RELEASE_LOCK(" . db()->quote($lock) . ")"); } catch (Throwable $e) {} }
    }

    // Record only the outcome, as single keys, so a brand being saved at the same moment is not overwritten.
    try {
        if (isset($res['error'])) {
            dbRun("UPDATE brands SET integrations_json = JSON_REMOVE(JSON_SET(COALESCE(NULLIF(integrations_json,''),'{}'), '$.shopify_token_error', ?, '$.shopify_token_error_at', ?), '$.shopify_token_cache') WHERE id=?", [$res['error'], date('c'), $brandId]);
        } else {
            dbRun("UPDATE brands SET integrations_json = JSON_REMOVE(JSON_SET(COALESCE(NULLIF(integrations_json,''),'{}'), '$.shopify_token_fetched_at', ?, '$.shopify_token_scope', ?, '$.shopify_token_error', ''), '$.shopify_token_cache') WHERE id=?", [date('c'), $res['scope'], $brandId]);
        }
    } catch (Throwable $e) {}

    $out = isset($res['error']) ? ['error' => $res['error'], 'mode' => $mode] : ['token' => $res['token'], 'mode' => $mode, 'expires_at' => $res['expires_at']];
    if (!isset($res['error'])) $thisRun[$key] = $out; // a failure is retried on the next call
    return $out;
}
