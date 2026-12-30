<?php
// The reconnect box (assets/connect.js): what one connection is missing, and saving only that.
//   GET  ?action=status&service=shopify|meta|google|clarity|ai&brand=<slug or id>
//   POST ?action=save   {service, brand, fields…}   checked with the provider first, saved only if it works
// Saved keys are never sent back: only whether one is there.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/shopify_auth.php';

$user = requireAuth(); $action = $_GET['action'] ?? ''; $post = $_SERVER['REQUEST_METHOD'] === 'POST';
$service = (string)($post ? bodyGet('service', '') : ($_GET['service'] ?? ''));
if (!in_array($service, ['shopify', 'meta', 'google', 'clarity', 'ai'], true)) json_err('Unknown connection');
$shared = $service === 'google' || $service === 'ai';      // one connection for the whole agency
if ($shared ? $user['role'] !== 'superadmin' : !canManage($user)) json_err($shared ? 'Only a superadmin can reconnect this. Please ask yours.' : 'Only a manager can reconnect this. Please ask yours.', 403);
$brand = null; $int = [];
if (!$shared) {
    $key = (string)($post ? bodyGet('brand', '') : ($_GET['brand'] ?? ''));
    $brand = $key !== '' ? dbGet('SELECT * FROM brands WHERE slug=? OR id=?', [$key, $key]) : null;
    if (!$brand || !canAccessBrand($user, $brand['slug'])) json_err('Brand not found', 404);
    $int = json_decode($brand['integrations_json'] ?? '{}', true) ?: [];
}
session_write_close();
$has = fn(string $k) => trim((string)($int[$k] ?? '')) !== '';

if ($action === 'status') {
    $out = ['service' => $service, 'brand' => $brand ? ['slug' => $brand['slug'], 'name' => $brand['name']] : null];
    if ($service === 'shopify') {
        $row = shopifyTokenRow($brand['id']); $sub = shopifyCleanSubdomain((string)($int['shopify_subdomain'] ?? '')); $id = trim((string)($int['shopify_client_id'] ?? ''));
        $out += ['mode' => shopifyAuthMode($int), 'subdomain' => $sub, 'client_id' => $id, 'has_secret' => $has('shopify_client_secret'), 'has_token' => $has('shopify_access_token'),
            'connected' => $row && !empty($row['refresh_token']) && $row['shop'] === $sub && $row['client_id'] === $id, 'connected_at' => $row['connected_at'] ?? null, 'error' => (string)($int['shopify_token_error'] ?? '')];
    }
    if ($service === 'meta') $out += ['accounts' => (string)($int['meta_ad_account_ids'] ?? ''), 'has_token' => $has('meta_access_token')];
    if ($service === 'clarity') $out += ['has_token' => $has('clarity_token')];
    if ($service === 'google') $out += ['has_client' => getSetting('google_client_id') !== '' && getSetting('google_client_secret') !== '', 'mark' => substr(hash('sha256', 'g' . getSetting('google_refresh_token')), 0, 12)];
    if ($service === 'ai') $out += ['provider' => getSetting('ai_provider', 'anthropic'), 'has' => ['anthropic' => getSetting('anthropic_api_key') !== '', 'openai' => getSetting('openai_api_key') !== '']];
    json_out($out);
}

if ($action !== 'save' || !$post) json_err('Not found', 404);

/** GET a JSON address and return [http status, decoded body]. */
function connectGet(string $url, array $headers = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => $headers]);
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, json_decode((string)$raw, true) ?: []];
}
/** Write single settings of the brand, so nothing saved elsewhere at the same moment is lost. */
function connectSave(array $user, array $brand, array $set): void {
    $sql = "JSON_REMOVE(COALESCE(NULLIF(integrations_json,''),'{}'), '$.shopify_token_cache')"; $args = [];
    foreach ($set as $k => $v) { $sql = "JSON_SET($sql, '$.$k', ?)"; $args[] = $v; }
    dbRun("UPDATE brands SET integrations_json=$sql WHERE id=?", [...$args, $brand['id']]);
    auditLog($user['id'], $user['name'], 'EDIT_INTEGRATIONS', $brand['name'] . ': ' . implode(', ', array_keys($set)));
}
$in = fn(string $k) => is_string($v = bodyGet($k, '')) ? trim($v) : '';

if ($service === 'shopify') {
    $sub = shopifyCleanSubdomain($in('subdomain') ?: (string)($int['shopify_subdomain'] ?? ''));
    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9\-]*$/', $sub)) json_err('Enter the store name only, for example my-store for my-store.myshopify.com');
    if ($in('access_token') !== '') {
        [$code] = connectGet("https://{$sub}.myshopify.com/admin/api/2025-01/shop.json", ['X-Shopify-Access-Token: ' . $in('access_token')]);
        if ($code !== 200) json_err("Shopify did not accept this access token (HTTP $code). Nothing was changed.");
        connectSave($user, $brand, ['shopify_subdomain' => $sub, 'shopify_access_token' => $in('access_token'), 'shopify_auth_mode' => 'token', 'shopify_enabled' => 1, 'shopify_token_error' => '']);
        json_out(['ok' => true, 'approve' => false]);
    }
    $id = $in('client_id') ?: trim((string)($int['shopify_client_id'] ?? '')); $secret = $in('client_secret') ?: trim((string)($int['shopify_client_secret'] ?? ''));
    if ($id === '' || $secret === '') json_err('Enter the client ID and client secret');
    $set = ['shopify_subdomain' => $sub, 'shopify_client_id' => $id, 'shopify_client_secret' => $secret, 'shopify_enabled' => 1, 'shopify_token_error' => ''];
    if (shopifyAuthMode($int) === 'client_credentials') {      // the brand's own app: no approval page
        $t = shopifyClientCredentialsToken($sub, $id, $secret);
        if (!isset($t['error'])) { connectSave($user, $brand, $set + ['shopify_auth_mode' => 'client_credentials']); json_out(['ok' => true, 'approve' => false]); }
        if (!str_contains($t['error'], 'shop_not_permitted')) json_err($t['error']);
    }
    connectSave($user, $brand, $set + ['shopify_auth_mode' => 'oauth']);
    json_out(['ok' => true, 'approve' => true]);
}

if ($service === 'meta') {
    $tok = $in('access_token'); $accts = array_values(array_filter(array_map('trim', explode(',', $in('accounts') ?: (string)($int['meta_ad_account_ids'] ?? '')))));
    if ($tok === '' || !$accts) json_err('Enter the access token and the ad account ID');
    foreach ($accts as $a) {
        if (!preg_match('/^(act_)?\d+$/', $a)) json_err("$a is not an ad account ID. It is a number, for example 1234567890.");
        [$code, $r] = connectGet('https://graph.facebook.com/v21.0/' . (str_starts_with($a, 'act_') ? $a : "act_$a") . '?fields=id,name', ['Authorization: Bearer ' . $tok]);
        if ($code !== 200) json_err("Meta did not accept this token for account $a: " . ($r['error']['message'] ?? "HTTP $code") . '. Nothing was changed.');
    }
    connectSave($user, $brand, ['meta_access_token' => $tok, 'meta_ad_account_ids' => implode(',', $accts)]);
    json_out(['ok' => true]);
}

if ($service === 'clarity') {
    $tok = $in('access_token'); if ($tok === '') json_err('Paste the Clarity token');
    [$code] = connectGet('https://www.clarity.ms/export-data/api/v1/project-live-insights?numOfDays=1', ['Authorization: Bearer ' . $tok, 'Content-Type: application/json']);
    // 429 means the token is right but today's 10 requests are used up.
    if ($code !== 200 && $code !== 429) json_err("Clarity did not accept this token (HTTP $code). Nothing was changed.");
    connectSave($user, $brand, ['clarity_token' => $tok]);
    json_out(['ok' => true]);
}

if ($service === 'ai') {
    require_once __DIR__ . '/ai.php';
    $p = $in('provider') === 'openai' ? 'openai' : 'anthropic'; $k = $in('key');
    if ($k === '') json_err('Paste the new key');
    try { $p === 'openai' ? callOpenAI($k, 'You are a test.', 'Reply with just: OK', 10) : callClaude($k, 'You are a test.', 'Reply with just: OK', 10); }
    catch (Throwable $e) { json_err($e->getMessage() . '. Nothing was changed.'); }
    setSetting($p . '_api_key', $k, $user['name']); setSetting('ai_provider', $p, $user['name']);
    auditLog($user['id'], $user['name'], 'AI_KEY_CHANGED', $p);
    json_out(['ok' => true]);
}
json_err('This connection is approved on Google\'s own page');
