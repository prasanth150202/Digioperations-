<?php
// Shopify Admin API access for a brand. Three ways, picked per brand (integrations_json.shopify_auth_mode):
//
//  1. 'oauth' — the usual case for client stores. The app lives in Digifyce's Dev Dashboard (custom
//               distribution, one app per store) and the brand installs it with the install link.
//               Shopify redirects to /api/shopify-oauth.php, which swaps the code for an EXPIRING
//               offline token (expiring=1): a 1-hour access token plus a 90-day refresh token.
//               Every time we need Shopify we send client ID + client secret + refresh token
//               (grant_type=refresh_token) and get a new access token and a new refresh token.
//               Since Dec 1 2026 Shopify refuses non-expiring tokens from newly created apps
//               ("Non-expiring access tokens are no longer accepted for the Admin API"), so this is
//               how a new app must work on a store owned by another organization.
//               An existing shpat_ token can also be converted to this mode (token exchange).
//  2. 'client_credentials' — the brand's own Dev Dashboard app (same Shopify organization as the
//               store): client ID + secret are exchanged for a 24-hour token on every pull.
//               Shopify refuses this for another organization's store (shop_not_permitted).
//  3. 'token' — a permanent shpat_ token from an app created before Shopify's change.
//
// Access tokens are never stored. Refresh tokens are kept in their own table (shopify_tokens), not in
// integrations_json, so saving the brand form can never write back a refresh token that was already replaced.

const SHOPIFY_SCOPES = 'read_orders,read_all_orders,read_customers,read_products,read_reports';

/** Which way this brand connects. An explicit choice wins; otherwise client credentials when an ID and secret are saved. */
function shopifyAuthMode(array $int): string {
    $m = $int['shopify_auth_mode'] ?? '';
    if ($m === 'token' || $m === 'oauth') return $m;
    if (trim($int['shopify_client_id'] ?? '') !== '' && trim($int['shopify_client_secret'] ?? '') !== '') return 'client_credentials';
    return 'token';
}

/** The table that holds each brand's refresh token and OAuth state. Created on first use. */
function shopifyTokensTable(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS `shopify_tokens` (
          `brand_id`           VARCHAR(36)  NOT NULL PRIMARY KEY,
          `shop`               VARCHAR(255) NOT NULL DEFAULT '',
          `client_id`          VARCHAR(255) NOT NULL DEFAULT '',
          `refresh_token`      TEXT         NULL,
          `refresh_expires_at` DATETIME     NULL,
          `scope`              VARCHAR(500) NOT NULL DEFAULT '',
          `connected_at`       DATETIME     NULL,
          `connected_via`      VARCHAR(20)  NOT NULL DEFAULT '',
          `last_refresh_at`    DATETIME     NULL,
          `last_error`         TEXT         NULL,
          `oauth_state`        VARCHAR(64)  NULL,
          `oauth_state_at`     DATETIME     NULL,
          `updated_at`         DATETIME     NOT NULL DEFAULT NOW() ON UPDATE NOW(),
          KEY `idx_st_state` (`oauth_state`),
          CONSTRAINT `fk_st_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands`(`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {}
}

function shopifyTokenRow(string $brandId): ?array {
    shopifyTokensTable();
    try {
        $s = db()->prepare('SELECT * FROM shopify_tokens WHERE brand_id=?');
        $s->execute([$brandId]);
        return $s->fetch() ?: null;
    } catch (Throwable $e) { return null; }
}

/**
 * Saves a token set from Shopify. With $via (a new connection: 'oauth' or 'migrated') the row is
 * created or replaced; without it only the refresh token is rotated. Returns false if the write failed.
 */
function shopifySaveTokenSet(string $brandId, string $shop, string $clientId, array $r, ?string $via = null): bool {
    shopifyTokensTable();
    $exp = !empty($r['refresh_token_expires_in']) ? date('Y-m-d H:i:s', time() + (int)$r['refresh_token_expires_in']) : null;
    try {
        if ($via !== null) {
            $s = db()->prepare("INSERT INTO shopify_tokens (brand_id, shop, client_id, refresh_token, refresh_expires_at, scope, connected_at, connected_via, last_refresh_at, last_error, oauth_state, oauth_state_at)
                VALUES (?,?,?,?,?,?,NOW(),?,NOW(),NULL,NULL,NULL)
                ON DUPLICATE KEY UPDATE shop=VALUES(shop), client_id=VALUES(client_id), refresh_token=VALUES(refresh_token), refresh_expires_at=VALUES(refresh_expires_at),
                  scope=VALUES(scope), connected_at=NOW(), connected_via=VALUES(connected_via), last_refresh_at=NOW(), last_error=NULL, oauth_state=NULL, oauth_state_at=NULL");
            $s->execute([$brandId, $shop, $clientId, $r['refresh_token'] ?? null, $exp, (string)($r['scope'] ?? ''), $via]);
        } else {
            $s = db()->prepare('UPDATE shopify_tokens SET refresh_token=?, refresh_expires_at=?, scope=?, last_refresh_at=NOW(), last_error=NULL WHERE brand_id=?');
            $s->execute([$r['refresh_token'] ?? null, $exp, (string)($r['scope'] ?? ''), $brandId]);
        }
        return true;
    } catch (Throwable $e) { return false; }
}

function shopifySetTokenError(string $brandId, string $msg): void {
    try { db()->prepare('UPDATE shopify_tokens SET last_error=? WHERE brand_id=?')->execute([$msg, $brandId]); } catch (Throwable $e) {}
}

/** One POST to /admin/oauth/access_token. Returns [httpCode (0 = no answer), decodedBody, curlError]. */
function shopifyTokenPost(string $sub, array $fields): array {
    $ch = curl_init("https://{$sub}.myshopify.com/admin/oauth/access_token");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => http_build_query($fields),
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [$raw === false ? 0 : $code, json_decode((string)$raw, true) ?: [], $raw === false ? $err : ''];
}

/** Swaps the OAuth code for an expiring offline token (1-hour access token + 90-day refresh token). */
function shopifyExchangeCode(string $sub, string $clientId, string $clientSecret, string $code): array {
    [$http, $r, $cerr] = shopifyTokenPost($sub, ['client_id' => $clientId, 'client_secret' => $clientSecret, 'code' => $code, 'expiring' => 1]);
    if ($http === 0) return ['error' => "Could not reach {$sub}.myshopify.com ({$cerr})."];
    if ($http === 200 && !empty($r['access_token'])) {
        if (empty($r['refresh_token'])) return ['error' => 'Shopify returned a token without a refresh token, so it cannot be renewed. Try connecting again.'];
        return $r;
    }
    return ['error' => shopifyTokenErrorText($http, $r, $sub)];
}

/**
 * Converts a permanent shpat_ token into an expiring one (token exchange). After this Shopify
 * permanently stops accepting the old token for Admin API requests.
 */
function shopifyMigrateToken(string $sub, string $clientId, string $clientSecret, string $oldToken): array {
    [$http, $r, $cerr] = shopifyTokenPost($sub, [
        'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
        'client_id' => $clientId, 'client_secret' => $clientSecret,
        'subject_token' => $oldToken,
        'subject_token_type' => 'urn:shopify:params:oauth:token-type:offline-access-token',
        'requested_token_type' => 'urn:shopify:params:oauth:token-type:offline-access-token',
        'expiring' => 1,
    ]);
    if ($http === 0) return ['error' => "Could not reach {$sub}.myshopify.com ({$cerr})."];
    if ($http === 200 && !empty($r['access_token']) && !empty($r['refresh_token'])) return $r;
    return ['error' => shopifyTokenErrorText($http, $r, $sub)];
}

/** A new access token (and a new refresh token) from the stored refresh token. Retries once on no answer, 429 or 5xx. */
function shopifyRefresh(string $sub, string $clientId, string $clientSecret, string $refreshToken): array {
    $fields = ['client_id' => $clientId, 'client_secret' => $clientSecret, 'grant_type' => 'refresh_token', 'refresh_token' => $refreshToken];
    $http = 0; $r = []; $cerr = '';
    for ($try = 0; $try < 2; $try++) {
        [$http, $r, $cerr] = shopifyTokenPost($sub, $fields);
        if ($http === 200 && !empty($r['access_token'])) return $r;
        if (($http === 0 || $http === 429 || $http >= 500) && $try === 0) { sleep(2); continue; }
        break;
    }
    if ($http === 0) return ['error' => "Could not reach {$sub}.myshopify.com ({$cerr})."];
    if ($http === 401 || ($r['error'] ?? '') === 'invalid_request') {
        return ['error' => 'The Shopify connection has ended (its refresh token is no longer active). Open the brand\'s Shopify settings and click "Connect store" again.'];
    }
    return ['error' => shopifyTokenErrorText($http, $r, $sub)];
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
        'shop_not_permitted' => 'Client ID and secret alone only work when the app and the store are in the same Shopify organization, and this store is in a different one. Switch "How we connect" to "Install link" and click "Connect store" (or send the brand the install link).',
        'app_not_installed' => 'The app is not installed on this store yet. In the Dev Dashboard, open the app and install it on ' . $sub . '.myshopify.com.',
        'invalid_client' => 'The client ID or client secret is wrong. Copy both again from the app\'s Settings page in the Dev Dashboard.',
        'invalid_subject_token' => 'Shopify did not accept the saved access token for conversion. It must be a shpat_ token issued by the app whose client ID and secret are saved.',
        'invalid_request' => 'Shopify rejected the request (the code or refresh token is no longer valid). Click "Connect store" again.',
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

    $sub = shopifyCleanSubdomain((string)($int['shopify_subdomain'] ?? ''));
    $id = trim($int['shopify_client_id'] ?? '');
    $secret = trim($int['shopify_client_secret'] ?? '');
    $key = $mode . '|' . $brandId . '|' . md5($sub . '|' . $id . '|' . $secret);
    if (isset($thisRun[$key])) return $thisRun[$key];

    $lock = 'shopify_token_' . substr(md5($brandId), 0, 16);
    $locked = false;
    try { $locked = (bool)db()->query("SELECT GET_LOCK(" . db()->quote($lock) . ", 25)")->fetchColumn(); } catch (Throwable $e) {}
    try {
        if ($mode === 'oauth') {
            // Read the refresh token inside the lock: another run may just have replaced it.
            $row = shopifyTokenRow($brandId);
            if ($id === '' || $secret === '') {
                $res = ['error' => 'Save the app\'s client ID and client secret first.'];
            } elseif (!$row || empty($row['refresh_token'])) {
                $res = ['error' => 'This store is not connected yet. Open the brand\'s Shopify settings and click "Connect store" (or send the brand the install link).'];
            } elseif ($row['shop'] !== $sub || $row['client_id'] !== $id) {
                $res = ['error' => 'The store or client ID was changed after the store was connected. Click "Connect store" again.'];
            } else {
                $r = shopifyRefresh($sub, $id, $secret, (string)$row['refresh_token']);
                if (isset($r['error'])) {
                    $res = ['error' => $r['error']];
                    shopifySetTokenError($brandId, $r['error']);
                } else {
                    // If this write fails the old refresh token still works: Shopify retires it only once the new one is used.
                    shopifySaveTokenSet($brandId, $sub, $id, $r);
                    $res = ['token' => $r['access_token'], 'expires_at' => time() + (int)($r['expires_in'] ?? 3600), 'scope' => (string)($r['scope'] ?? '')];
                }
            }
        } else {
            $res = shopifyClientCredentialsToken($sub, $id, $secret);
        }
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
