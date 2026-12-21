<?php
// Connects a brand's Shopify store with expiring offline tokens (see shopify_auth.php, mode 'oauth').
//
// Set this URL as both the app's "App URL" and an "Allowed redirection URL" in Digifyce's Dev Dashboard:
//     https://<our domain>/api/shopify-oauth.php
//
//  GET  ?action=start&brand=<slug>     (logged-in team) sends the browser to Shopify's consent screen.
//  GET  ?shop=…&hmac=…&timestamp=…     Shopify opens this after the brand installs the app from the
//                                      install link: checked with the brand's client secret, then the
//                                      same consent redirect (no Digifyce login needed).
//  GET  ?code=…&state=…&hmac=…&shop=…  Shopify's callback: the code is swapped for an expiring token
//                                      (expiring=1) and the refresh token is saved.
//  GET  ?action=status&brand=<slug>    JSON for the integrations form.
//  POST ?action=convert                {brand}: converts the saved shpat_ token into an expiring one.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/shopify_auth.php';

function shopifyRedirectUri(): string {
    $isSecure = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    return ($isSecure ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . '/api/shopify-oauth.php';
}

/** A small page for the person in the browser (often the brand owner, who has no Digifyce login). */
function shopifyOauthPage(string $title, string $msg, bool $ok): never {
    http_response_code($ok ? 200 : 400);
    header('Content-Type: text/html; charset=utf-8');
    $c = $ok ? '#15803d' : '#b91c1c';
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
        . htmlspecialchars($title) . '</title></head><body style="font-family:system-ui,sans-serif;max-width:560px;margin:60px auto;padding:0 20px;color:#1f2937">'
        . '<h2 style="color:' . $c . '">' . htmlspecialchars($title) . '</h2><p style="line-height:1.6">' . htmlspecialchars($msg) . '</p>'
        . '<p style="color:#6b7280;font-size:13px">You can close this tab.</p></body></html>';
    exit;
}

/** Shopify signs its redirects: HMAC-SHA256 of the sorted query (without hmac) with the app's client secret. */
function shopifyHmacValid(array $q, string $secret): bool {
    $given = (string)($q['hmac'] ?? '');
    if ($given === '' || $secret === '') return false;
    unset($q['hmac'], $q['signature']);
    ksort($q);
    $plain = [];
    foreach ($q as $k => $v) $plain[] = $k . '=' . (is_array($v) ? '["' . implode('", "', $v) . '"]' : $v);
    // Shopify's libraries differ on encoding; accept the raw join or the URL-encoded one.
    foreach ([implode('&', $plain), http_build_query($q)] as $msg) {
        if (hash_equals(hash_hmac('sha256', $msg, $secret), strtolower($given))) return true;
    }
    return false;
}

function shopifyValidShop(string $shop): bool {
    return (bool)preg_match('/^[a-zA-Z0-9][a-zA-Z0-9\-]*\.myshopify\.com$/', $shop);
}

function brandIntegrations(array $brand): array {
    return json_decode($brand['integrations_json'] ?? '{}', true) ?: [];
}

/** New state, saved on the brand's token row, then off to Shopify's consent screen (offline token, our scopes). */
function shopifyGoAuthorize(array $brand): never {
    $int = brandIntegrations($brand);
    $sub = shopifyCleanSubdomain((string)($int['shopify_subdomain'] ?? ''));
    $id = trim($int['shopify_client_id'] ?? '');
    if ($sub === '' || $id === '' || trim($int['shopify_client_secret'] ?? '') === '') {
        shopifyOauthPage('Not ready to connect', 'Save the store subdomain, client ID and client secret in the brand\'s Shopify settings first.', false);
    }
    shopifyTokensTable();
    $state = bin2hex(random_bytes(16));
    db()->prepare("INSERT INTO shopify_tokens (brand_id, oauth_state, oauth_state_at) VALUES (?,?,NOW())
        ON DUPLICATE KEY UPDATE oauth_state=VALUES(oauth_state), oauth_state_at=NOW()")->execute([$brand['id'], $state]);
    $url = "https://{$sub}.myshopify.com/admin/oauth/authorize?" . http_build_query([
        'client_id' => $id, 'scope' => SHOPIFY_SCOPES, 'redirect_uri' => shopifyRedirectUri(), 'state' => $state,
    ]);
    header('Location: ' . $url);
    exit;
}

$action = $_GET['action'] ?? '';

// ── Shopify's callback ────────────────────────────────────────
if (!empty($_GET['code']) && !empty($_GET['state'])) {
    shopifyTokensTable();
    $row = dbGet('SELECT * FROM shopify_tokens WHERE oauth_state=? AND oauth_state_at > (NOW() - INTERVAL 30 MINUTE)', [(string)$_GET['state']]);
    if (!$row) shopifyOauthPage('Link expired', 'This connection request has expired or was already used. Start again from the brand\'s Shopify settings or the install link.', false);
    $brand = dbGet('SELECT * FROM brands WHERE id=?', [$row['brand_id']]);
    if (!$brand) shopifyOauthPage('Brand not found', 'The brand for this connection no longer exists.', false);
    $int = brandIntegrations($brand);
    $sub = shopifyCleanSubdomain((string)($int['shopify_subdomain'] ?? ''));
    $id = trim($int['shopify_client_id'] ?? '');
    $secret = trim($int['shopify_client_secret'] ?? '');
    $shop = strtolower((string)($_GET['shop'] ?? ''));
    if (!shopifyHmacValid($_GET, $secret)) shopifyOauthPage('Could not verify Shopify', 'The request\'s signature did not match this app\'s client secret. Check the client secret saved for the brand.', false);
    if (!shopifyValidShop($shop) || $shop !== strtolower($sub) . '.myshopify.com') {
        shopifyOauthPage('Wrong store', "Shopify connected {$shop}, but this brand is set up for {$sub}.myshopify.com.", false);
    }
    $r = shopifyExchangeCode($sub, $id, $secret, (string)$_GET['code']);
    if (isset($r['error'])) shopifyOauthPage('Shopify did not connect', $r['error'], false);
    if (!shopifySaveTokenSet($brand['id'], $sub, $id, $r, 'oauth')) shopifyOauthPage('Could not save the connection', 'Shopify connected, but saving failed. Please try again.', false);
    dbRun("UPDATE brands SET integrations_json = JSON_SET(COALESCE(NULLIF(integrations_json,''),'{}'), '$.shopify_auth_mode', 'oauth', '$.shopify_token_error', '', '$.shopify_token_fetched_at', ?, '$.shopify_token_scope', ?) WHERE id=?",
        [date('c'), (string)($r['scope'] ?? ''), $brand['id']]);
    shopifyOauthPage('Shopify connected', "{$brand['name']} ({$sub}.myshopify.com) is connected to Digifyce. A new access token is generated from the refresh token every time we pull data.", true);
}

// ── Opened by Shopify after the brand installs the app (App URL) ──
if ($action === '' && !empty($_GET['shop']) && !empty($_GET['hmac'])) {
    $shop = strtolower((string)$_GET['shop']);
    if (!shopifyValidShop($shop)) shopifyOauthPage('Unknown store', 'This request did not come from a valid Shopify store.', false);
    $sub = substr($shop, 0, -strlen('.myshopify.com'));
    if (abs(time() - (int)($_GET['timestamp'] ?? 0)) > 86400) shopifyOauthPage('Link expired', 'Please open the app again from your Shopify admin.', false);
    foreach (dbAll('SELECT * FROM brands') as $b) {
        $int = brandIntegrations($b);
        if (strtolower(shopifyCleanSubdomain((string)($int['shopify_subdomain'] ?? ''))) !== $sub) continue;
        if (shopifyHmacValid($_GET, trim($int['shopify_client_secret'] ?? ''))) shopifyGoAuthorize($b);
    }
    shopifyOauthPage('Store not set up yet', "Digifyce has no brand set up for {$shop} with this app's client ID and secret. Please ask your Digifyce contact to finish the setup, then open the app again.", false);
}

// ── Team actions (login needed) ──────────────────────────────
$user = requireAuth();
if (!canManage($user)) json_err('Insufficient permissions', 403);
$slug = (string)($_GET['brand'] ?? bodyGet('brand', ''));
$brand = $slug !== '' ? dbGet('SELECT * FROM brands WHERE slug=?', [$slug]) : null;
if (!$brand || !canAccessBrand($user, $brand['slug'])) json_err('Brand not found', 404);

if ($action === 'start') shopifyGoAuthorize($brand);

if ($action === 'status') {
    $int = brandIntegrations($brand);
    $row = shopifyTokenRow($brand['id']);
    $connected = $row && !empty($row['refresh_token']);
    $sub = shopifyCleanSubdomain((string)($int['shopify_subdomain'] ?? ''));
    json_out([
        'redirect_uri' => shopifyRedirectUri(),
        'scopes' => SHOPIFY_SCOPES,
        'connected' => $connected,
        'matches_settings' => $connected && $row['shop'] === $sub && $row['client_id'] === trim($int['shopify_client_id'] ?? ''),
        'connected_at' => $row['connected_at'] ?? null,
        'connected_via' => $row['connected_via'] ?? null,
        'last_refresh_at' => $row['last_refresh_at'] ?? null,
        'refresh_expires_at' => $row['refresh_expires_at'] ?? null,
        'scope' => $row['scope'] ?? '',
        'last_error' => $row['last_error'] ?? null,
    ]);
}

if ($action === 'convert' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $int = brandIntegrations($brand);
    $sub = shopifyCleanSubdomain((string)($int['shopify_subdomain'] ?? ''));
    $id = trim($int['shopify_client_id'] ?? '');
    $secret = trim($int['shopify_client_secret'] ?? '');
    $old = trim($int['shopify_access_token'] ?? '');
    if ($sub === '' || $id === '' || $secret === '' || $old === '') json_err('Save the store subdomain, the access token, and the client ID and secret of the app that issued that token first.');
    $r = shopifyMigrateToken($sub, $id, $secret, $old);
    if (isset($r['error'])) json_err($r['error']);
    if (!shopifySaveTokenSet($brand['id'], $sub, $id, $r, 'migrated')) {
        json_err('Shopify converted the token but saving failed. Click Convert again within 7 days: Shopify returns the same token pair.', 500);
    }
    // The old token no longer works, so drop it and switch the brand to refresh tokens.
    dbRun("UPDATE brands SET integrations_json = JSON_REMOVE(JSON_SET(COALESCE(NULLIF(integrations_json,''),'{}'), '$.shopify_auth_mode', 'oauth', '$.shopify_token_error', '', '$.shopify_token_fetched_at', ?), '$.shopify_access_token') WHERE id=?",
        [date('c'), $brand['id']]);
    json_out(['ok' => true]);
}

json_err('Unknown action', 400);
