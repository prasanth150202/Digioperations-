<?php
// The view-only pricing link for the team. One link per brand; it opens only for people signed in to the tool.
//  GET  ?token=…          any signed-in person: the brand's saved prices, read only
//  GET  ?brand=<slug>     managers of the brand: the current link, if there is one
//  POST {brand, do}       managers of the brand: do = create | off
require_once __DIR__ . '/config.php';
$user   = requireAuth();
$method = $_SERVER['REQUEST_METHOD'];

try {
    db()->exec("CREATE TABLE IF NOT EXISTS `pricing_links` (
      `brand_id`   VARCHAR(36)  NOT NULL PRIMARY KEY,
      `token`      VARCHAR(64)  NOT NULL UNIQUE,
      `created_by` VARCHAR(255) NOT NULL DEFAULT '',
      `created_at` DATETIME     NOT NULL DEFAULT NOW()
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} catch (Throwable) {}

if ($method === 'GET' && isset($_GET['token'])) {
    $token = is_string($_GET['token']) ? $_GET['token'] : '';
    $brand = preg_match('/^[a-f0-9]{32}$/', $token)
        ? dbGet('SELECT b.id, b.name, b.logo FROM pricing_links l JOIN brands b ON b.id = l.brand_id WHERE l.token=?', [$token]) : null;
    if (!$brand) json_err('This link has been turned off. Ask the person who sent it for a new one', 404);
    $rows = dbAll('SELECT id, name, mfg_per_pc, variant_type, extras_json, variants_json, globals_json, updated_at FROM pricing_products WHERE brand_id=? ORDER BY updated_at', [$brand['id']]);
    $updated = null;
    foreach ($rows as &$p) {
        foreach (['extras_json', 'variants_json', 'globals_json'] as $k) $p[$k] = json_decode($p[$k] ?? '[]', true) ?: [];
        $updated = max($updated, $p['updated_at']);
        unset($p['updated_at']);
    }
    unset($p);
    json_out(['brand' => ['name' => $brand['name'], 'logo' => $brand['logo']], 'products' => $rows, 'updated_at' => $updated]);
}

requirePage($user, 'pricing');
if (!canManage($user)) json_err('Only managers can share prices', 403);
$slug = $method === 'POST' ? bodyGet('brand', '') : ($_GET['brand'] ?? '');
if (!is_string($slug) || $slug === '') json_err('Brand required');
if (!canAccessBrand($user, $slug)) json_err('Access denied', 403);
$brand = dbGet('SELECT id, name FROM brands WHERE slug=?', [$slug]);
if (!$brand) json_err('Brand not found', 404);
$link = fn() => dbGet('SELECT token FROM pricing_links WHERE brand_id=?', [$brand['id']])['token'] ?? null;

if ($method === 'GET') json_out(['token' => $link()]);

if ($method === 'POST' && bodyGet('do') === 'create') {
    if (!$link()) {
        dbRun('INSERT IGNORE INTO pricing_links (brand_id, token, created_by) VALUES (?,?,?)', [$brand['id'], bin2hex(random_bytes(16)), $user['name']]);
        auditLog($user['id'], $user['name'], 'SHARE_PRICING', $brand['name']);
    }
    json_out(['ok' => true, 'token' => $link()]);
}
if ($method === 'POST' && bodyGet('do') === 'off') {
    dbRun('DELETE FROM pricing_links WHERE brand_id=?', [$brand['id']]);
    auditLog($user['id'], $user['name'], 'STOP_SHARE_PRICING', $brand['name']);
    json_out(['ok' => true]);
}
json_err('Not found', 404);
