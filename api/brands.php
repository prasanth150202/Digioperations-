<?php
require_once __DIR__ . '/config.php';
$user   = requireAuth();
$method = $_SERVER['REQUEST_METHOD'];
$id     = $_GET['id'] ?? '';

function obfuscateIntegrations(?string $json): ?string {
    if (!$json) return null;
    $arr = json_decode($json, true);
    if (!is_array($arr)) return $json;
    $keysToObfuscate = ['shopify_access_token', 'meta_access_token', 'shopify_client_secret', 'clarity_token'];
    foreach ($keysToObfuscate as $k) {
        if (!empty($arr[$k])) {
            $arr[$k] = str_repeat('·', 8);
        }
    }
    unset($arr['shopify_token_cache']); // left by an earlier version; tokens are no longer stored
    return json_encode($arr);
}

// GET /api/brands.php — list all brands
if ($method === 'GET' && !$id) {
    // Allow if user has access to at least one valid page
    $allowedPages = ['dashboard', 'strategy', 'pricing', 'budget', 'reports', 'monthly_reports', 'poa', 'worklog'];
    $hasAccess = false;
    foreach ($allowedPages as $ap) {
        if ($user['role'] === 'superadmin' || in_array($ap, $user['pages'])) {
            $hasAccess = true;
            break;
        }
    }
    if (!$hasAccess) json_err('Access denied', 403);

    $brands = dbAll('SELECT b.id, b.slug, b.name, b.industry, b.platform, b.channels_config, b.integrations_json, b.logo,
        (SELECT COUNT(*) FROM pricing_products WHERE brand_id = b.id) AS product_count,
        (SELECT COUNT(*) FROM strategy_generations WHERE brand_id = b.id) AS generation_count
        FROM brands b ORDER BY b.name');
    if ($user['role'] !== 'superadmin' && $user['brands'] !== '*') {
        $allowed = is_array($user['brands']) ? $user['brands'] : [];
        $brands  = array_values(array_filter($brands, fn($b) => in_array($b['slug'], $allowed)));
    }
    $brands = wlToolBrands($brands);
    // People who only log work need the client names, not the ad account and store settings.
    if ($user['role'] !== 'superadmin' && !array_intersect(array_diff($allowedPages, ['poa', 'worklog', 'dashboard']), $user['pages'])) {
        $brands = array_map(fn($b) => array_intersect_key($b, array_flip(['id', 'slug', 'name', 'industry', 'logo'])), $brands);
    }
    // Obfuscate sensitive credentials for all brands in GET list
    foreach ($brands as &$b) {
        if (!empty($b['integrations_json'])) {
            $b['integrations_json'] = obfuscateIntegrations($b['integrations_json']);
        }
    }
    json_out($brands);
}

// POST /api/brands.php — create brand
if ($method === 'POST') {
    if (!canManage($user)) json_err('Insufficient permissions', 403);
    $name     = trim(bodyGet('name', ''));
    $industry = trim(bodyGet('industry', ''));
    $platform = trim(bodyGet('platform', ''));
    if (!$name) json_err('Brand name required');
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    if ($slug === '') json_err('Use at least one letter or number in the name');
    if (brandNameTaken($name, $slug)) json_err('Brand already exists', 409);
    $bid = uuid4();
    
    $channels_config = bodyGet('channels_config', '["meta","google"]');
    if (is_array($channels_config)) $channels_config = json_encode($channels_config);
    
    $integrations_json = bodyGet('integrations_json', '{}');
    if (is_array($integrations_json)) $integrations_json = json_encode($integrations_json);
    
    dbRun('INSERT INTO brands (id,slug,name,industry,platform,channels_config,memory_json,integrations_json) VALUES (?,?,?,?,?,?,?,?)', [$bid,$slug,$name,$industry,$platform,$channels_config,'{}',$integrations_json]);
    auditLog($user['id'], $user['name'], 'CREATE_BRAND', $name);
    json_out(['ok' => true, 'id' => $bid, 'slug' => $slug]);
}

// GET /api/brands.php?id=slug — get one brand
if ($method === 'GET' && $id) {
    if (!canAccessBrand($user, $id)) json_err('Access denied', 403);
    if ($user['role'] !== 'superadmin' && !array_intersect(['strategy', 'pricing', 'budget', 'reports', 'monthly_reports'], $user['pages'])) json_err('Access denied', 403);
    $brand = dbGet('SELECT * FROM brands WHERE slug=?', [$id]);
    if (!$brand) json_err('Not found', 404);
    $brand['memory_json'] = json_decode($brand['memory_json'] ?? '{}', true);
    $brand['integrations_json'] = json_decode(obfuscateIntegrations($brand['integrations_json'] ?? '{}'), true) ?: new stdClass();
    json_out($brand);
}

// PUT /api/brands.php?id=slug — update brand
if ($method === 'PUT' && $id) {
    if (!canManage($user)) json_err('Insufficient permissions', 403);
    if (!canAccessBrand($user, $id)) json_err('You can only change brands assigned to you', 403);
    $brand = dbGet('SELECT * FROM brands WHERE slug=?', [$id]);
    if (!$brand) json_err('Not found', 404);
    
    $name = bodyGet('name', $brand['name']);
    $industry = bodyGet('industry', $brand['industry']);
    $platform = bodyGet('platform', $brand['platform']);
    
    $channels_config = bodyGet('channels_config', $brand['channels_config']);
    if (is_array($channels_config)) $channels_config = json_encode($channels_config);
    
    $incoming = bodyGet('integrations_json', null);
    $finalIntegrations = $brand['integrations_json'] ?? '{}';
    $changed = [];
    if ($incoming !== null) {
        if (!is_array($incoming)) $incoming = json_decode($incoming, true) ?: [];
        $existing = json_decode($brand['integrations_json'] ?? '{}', true) ?: [];
        
        // Token outcome keys are written only by shopify_auth.php, never by the form.
        unset($incoming['shopify_token_cache'], $incoming['shopify_token_fetched_at'], $incoming['shopify_token_scope'], $incoming['shopify_token_error'], $incoming['shopify_token_error_at']);
        $merged = array_merge($existing, $incoming);
        foreach ($incoming as $k => $v) {
            if ($v === str_repeat('·', 8) && isset($existing[$k])) {
                $merged[$k] = $existing[$k];
            }
        }
        // A new store, client ID, secret or connection method makes the cached 24-hour token invalid.
        foreach (['shopify_subdomain', 'shopify_client_id', 'shopify_client_secret', 'shopify_auth_mode'] as $k) {
            if (($merged[$k] ?? '') !== ($existing[$k] ?? '')) { unset($merged['shopify_token_cache'], $merged['shopify_token_error'], $merged['shopify_token_error_at'], $merged['shopify_token_fetched_at'], $merged['shopify_token_scope']); break; }
        }
        // Normalize the Shopify subdomain field on save — the label asks for just the bare
        // subdomain, but pasting a full URL (e.g. "http://blackape.myshopify.com") silently
        // breaks the sync/test URL later ("https://http://blackape.myshopify.com.myshopify.com").
        if (!empty($merged['shopify_subdomain'])) {
            $sd = trim($merged['shopify_subdomain']);
            $sd = preg_replace('#^https?://#i', '', $sd);
            $sd = preg_replace('#\.myshopify\.com.*$#i', '', $sd);
            $merged['shopify_subdomain'] = trim($sd, "/ \t\n\r\0\x0B");
        }
        // Normalize the GSC site URL on save too — "sc-domain:example.com" should never be
        // preceded by http(s)://, but it's an easy mistake to combine the two conventions.
        // Also undo an accidentally pre-encoded colon and repair a stray leading ":" left behind
        // if "sc-domain" itself got lost in an earlier bad edit.
        if (!empty($merged['gsc_site_url'])) {
            $g = trim($merged['gsc_site_url']);
            $g = str_ireplace('%3a', ':', $g);
            $g = preg_replace('#^https?://(sc-domain:)#i', '$1', $g);
            $g = preg_replace('#^:#', 'sc-domain:', $g);
            $merged['gsc_site_url'] = $g;
        }
        $finalIntegrations = json_encode($merged);
        // For the activity log: which settings changed, never their values.
        foreach (array_keys($incoming) as $k) if (($merged[$k] ?? '') != ($existing[$k] ?? '')) $changed[] = $k;
    }
    
    // Logo: omitted = keep, '' = remove, otherwise a data: URL of a small image.
    $logo = bodyGet('logo', null);
    $finalLogo = $brand['logo'] ?? null;
    if ($logo !== null) {
        if ($logo === '') {
            $finalLogo = null;
        } elseif (!is_string($logo) || !preg_match('#^data:image/(png|jpeg|webp|gif);base64,[A-Za-z0-9+/=]+$#', $logo)) {
            json_err('Logo must be a PNG, JPEG, WebP or GIF image');
        } elseif (strlen($logo) > 300000) {
            json_err('Logo is too large');
        } else {
            $finalLogo = $logo;
        }
    }

    dbRun('UPDATE brands SET name=?, industry=?, platform=?, channels_config=?, integrations_json=?, logo=? WHERE slug=?', [$name, $industry, $platform, $channels_config, $finalIntegrations, $finalLogo, $id]);
    if ($changed) auditLog($user['id'], $user['name'], 'EDIT_INTEGRATIONS', $brand['name'] . ': ' . implode(', ', $changed));
    json_out(['ok' => true]);
}

// DELETE /api/brands.php?id=slug — delete brand (superadmin only)
if ($method === 'DELETE' && $id) {
    if ($user['role'] !== 'superadmin') json_err('Only superadmin can delete brands', 403);
    $brand = dbGet('SELECT * FROM brands WHERE slug=?', [$id]);
    if (!$brand) json_err('Brand not found', 404);
    if (dbGet('SELECT id FROM wl_logs WHERE brand_id=? LIMIT 1', [$brand['id']])) json_err('This client has work logs, so it cannot be deleted. Switch it off in Work Log Setup instead', 409);
    try {
        dbRun('BEGIN');
        dbRun('DELETE FROM budget_days WHERE month_id IN (SELECT id FROM budget_months WHERE brand_id=?)', [$brand['id']]);
        dbRun('DELETE FROM budget_months WHERE brand_id=?', [$brand['id']]);
        dbRun('DELETE FROM brands WHERE id=?', [$brand['id']]);
        dbRun('COMMIT');
        auditLog($user['id'], $user['name'], 'DELETE_BRAND', $brand['name']);
        json_out(['ok' => true]);
    } catch (Throwable $e) {
        dbRun('ROLLBACK');
        json_err('Delete failed: ' . $e->getMessage(), 500);
    }
}

json_err('Not found', 404);
