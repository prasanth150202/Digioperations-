<?php
// Monthly plan of action. Order of work: brand profile → products and personas → monthly inputs → plan.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/poa_lib.php';

$user   = requireAuth();
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
requirePage($user, 'poa');
session_write_close();      // AI requests are slow; don't hold up the person's other requests
$who = $user['name'] ?? '';

/** The brand, or stop: every route works on one brand the user is assigned to. */
function poaBrand(array $user, ?string $id): array {
    $b = $id ? dbGet('SELECT * FROM brands WHERE id=?', [$id]) : null;
    if (!$b || !canAccessBrand($user, $b['slug'])) json_err('Access denied', 403);
    return $b;
}
function poaRow(array $user, ?string $id): array {
    $p = $id ? dbGet('SELECT * FROM poa_generations WHERE id=?', [$id]) : null;
    if (!$p) json_err('POA not found', 404);
    poaBrand($user, $p['brand_id']);
    return $p;
}
function poaMonth(mixed $m): string {
    if (!is_string($m) || !preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $m)) json_err('Choose a month');
    return $m;
}

$DEFAULT_DROPDOWNS = [
    'content_styles' => ['Product Demonstration', 'UGC / Problem–Solution', 'UGC / Product Demo', 'Lifestyle UGC', 'Lifestyle Reel', 'Educational Reel', 'Comparison Reel', 'Before-and-After Demo', 'Transformation Reel', 'Product Tutorial', 'Product Explainer', 'Product Showcase', 'Split-Screen Demo', 'Static Image', 'Carousel'],
    'creative_angles' => ['Problem–Solution', 'Product Demonstration', 'Before-and-After', 'UGC', 'Founder Story', 'Customer Testimonial', 'Ingredient Education', 'Product Education', 'Recipe / Preparation', 'Comparison', 'Lifestyle', 'Convenience', 'Price and Value', 'Offer-Led', 'Social Proof', 'Expert Explanation'],
    'website_areas' => ['Home Page', 'Product Page', 'Collection Page', 'Landing Page', 'Bundle Page', 'Cart', 'Checkout', 'Navigation', 'Website Search', 'Mobile Website'],
    'website_kpis' => ['Conversion Rate', 'Add-to-Cart Rate', 'Cart-to-Checkout Rate', 'Checkout Conversion Rate', 'Average Order Value', 'Bounce Rate', 'Product-Page Click Rate', 'Homepage Click-Through Rate', 'Cart Abandonment Rate', 'Checkout Abandonment Rate', 'Lead Form Completion Rate'],
    'retention_types' => ['Scheduled Campaign', 'Behavioural Automation', 'Transactional Automation', 'Replenishment Automation', 'Post-Purchase Flow', 'Win-Back Flow', 'Community Activity', 'Product Launch', 'Seasonal Campaign'],
    'retention_rfm' => ['Prospects', 'Promising', 'Active', 'Loyal', 'Champions', 'Needs attention', 'Almost lost', 'At risk', 'Previously loyal', 'Dormant'],
    'retention_channels' => ['Email Campaign', 'Email Automation', 'Email Newsletter', 'WhatsApp Business Message', 'WhatsApp Broadcast', 'WhatsApp Channel', 'SMS', 'RCS Business Message', 'Telegram Channel'],
    'team_roles' => ['Media Buyer', 'Account Manager', 'Copywriter', 'Designer', 'Video Editor', 'Creative Team', 'Website Developer', 'Shopify Developer', 'UI/UX Designer', 'Tracking Team', 'Product Team', 'Retention Team', 'Email Marketing Team', 'WhatsApp Marketing Team'],
    'statuses' => ['Planned', 'Draft', 'Brief Ready', 'Assigned', 'In Production', 'Review Pending', 'Revision Required', 'Approved', 'Delivered', 'Live', 'Testing', 'Completed', 'Paused'],
];
function getPoaDropdowns(string $brandId): array {
    global $DEFAULT_DROPDOWNS;
    $out = $DEFAULT_DROPDOWNS;
    foreach (dbAll('SELECT list_category,item_value FROM poa_dropdown_lists WHERE (brand_id IS NULL OR brand_id=?) AND is_active=1 ORDER BY sort_order,item_value', [$brandId]) as $r)
        if (!in_array($r['item_value'], $out[$r['list_category']] ?? [], true)) $out[$r['list_category']][] = $r['item_value'];
    return $out;
}

function poaProfile(string $brandId): array {
    $r = dbGet('SELECT * FROM poa_brand_profiles WHERE brand_id=?', [$brandId]);
    return $r ? [poaCleanProfile(json_decode($r['profile_json'], true) ?: []), $r['status'], $r] : [null, 'none', null];
}
/** id => product with its details */
function poaProducts(string $brandId): array {
    $out = [];
    foreach (dbAll('SELECT * FROM poa_products WHERE brand_id=? ORDER BY name', [$brandId]) as $r)
        $out[$r['id']] = ['id' => $r['id'], 'name' => $r['name'], 'status' => $r['status'], 'details' => poaCleanProduct(json_decode($r['details_json'], true) ?: [])];
    return $out;
}
/** Target and actual sales and spend of one month from the Budget Tracker, or null. */
function poaBudgetMonth(string $brandId, string $month): ?array {
    [$y, $m] = array_map('intval', explode('-', $month));
    $b = dbGet('SELECT * FROM budget_months WHERE brand_id=? AND year=? AND month=? LIMIT 1', [$brandId, $y, $m]);
    if (!$b) return null;
    $cfg = json_decode($b['channels'] ?? '', true) ?: []; $sales = $spend = 0.0;
    foreach (dbAll('SELECT * FROM budget_days WHERE month_id=?', [$b['id']]) as $d) { $t = budgetDayTotals($d, $cfg); $sales += (float)$t['sales']; $spend += (float)$t['spend']; }
    return ['revenue' => (float)$b['revenue_target'], 'roas' => (float)$b['overall_roas'], 'sales' => round($sales), 'spend' => round($spend), 'actual_roas' => $spend > 0 ? round($sales / $spend, 2) : null];
}
function poaPrevMonth(string $m): string { return date('Y-m', strtotime("$m-01 -1 month")); }

/** A saved POA the way the screen reads it. */
function poaOut(array $p): array {
    $extra = json_decode($p['extra_json'] ?? '', true) ?: null;
    $tabs = poaTabs($extra['profile'] ?? null); $rows = [];
    foreach ($tabs as $t => $_) $rows[$t] = json_decode($p[$t . '_json'] ?: '[]', true) ?: [];
    $u = dbGet('SELECT COALESCE(SUM(tokens_in),0) i, COALESCE(SUM(tokens_out),0) o FROM poa_ai_log WHERE poa_id=?', [$p['id']]);
    return ['id' => $p['id'], 'brand_id' => $p['brand_id'], 'month' => $p['poa_month'], 'created_by' => $p['created_by'], 'created_at' => $p['created_at'], 'updated_at' => $p['updated_at'],
        'old' => $extra === null, 'overview' => json_decode($p['overview_json'] ?: '{}', true) ?: [], 'tabs' => $tabs, 'rows' => $rows,
        'inputs' => $extra['inputs'] ?? null, 'chosen' => $extra['chosen'] ?? [], 'done' => $extra['done'] ?? [], 'tokens' => ['in' => (int)$u['i'], 'out' => (int)$u['o']]];
}
function poaFlagAll(array $rows, array $extra, string $brandId, string $brandName): array {
    $products = array_column($extra['chosen'], 'name'); $others = poaOtherLines($brandId);
    foreach ($rows as $t => $r) $rows[$t] = poaFlag($t, $r, array_merge([$brandName], $products), $products, $others);
    return $rows;
}

// ── Everything the screen needs for one brand and month ──────
if ($method === 'GET' && $action === 'context') {
    $brand = poaBrand($user, $_GET['brand_id'] ?? ''); $month = poaMonth($_GET['month'] ?? '');
    [$profile, $status, $pr] = poaProfile($brand['id']);
    $in = dbGet('SELECT * FROM poa_inputs WHERE brand_id=? AND poa_month=?', [$brand['id'], $month]);
    $last = $in ? null : dbGet('SELECT inputs_json FROM poa_inputs WHERE brand_id=? AND poa_month<? ORDER BY poa_month DESC LIMIT 1', [$brand['id'], $month]);
    $poa = dbGet('SELECT * FROM poa_generations WHERE brand_id=? AND poa_month=? ORDER BY created_at DESC LIMIT 1', [$brand['id'], $month]);
    $mem = json_decode($brand['memory_json'] ?? '{}', true) ?: [];
    $u = dbGet('SELECT COALESCE(SUM(tokens_in),0) i, COALESCE(SUM(tokens_out),0) o FROM poa_ai_log WHERE brand_id=? AND created_at>=?', [$brand['id'], date('Y-m-01')]);
    json_out(['ok' => true, 'brand' => ['id' => $brand['id'], 'name' => $brand['name'], 'slug' => $brand['slug']], 'month' => $month,
        'profile' => $profile ?? poaCleanProfile(['website' => $mem['websiteUrl'] ?? '', 'channels' => []]), 'profile_status' => $status, 'profile_by' => $pr['updated_by'] ?? '',
        'profile_fields' => POA_PROFILE, 'products' => array_values(poaProducts($brand['id'])),
        'inputs' => $in ? poaCleanInputs(json_decode($in['inputs_json'], true) ?: []) : null,
        // A new month starts with last month's team only; targets and offers are entered fresh.
        'last_team' => $last ? (json_decode($last['inputs_json'], true)['team'] ?? []) : [],
        'budget' => poaBudgetMonth($brand['id'], $month), 'previous' => poaBudgetMonth($brand['id'], poaPrevMonth($month)),
        'dropdowns' => getPoaDropdowns($brand['id']), 'poa' => $poa ? poaOut($poa) : null, 'tokens_month' => ['in' => (int)$u['i'], 'out' => (int)$u['o']],
        'can_shopify' => $user['role'] === 'superadmin' || in_array('pricing', (array)$user['pages'], true)]);
}

if ($method === 'GET' && $action === 'list') {
    $brand = poaBrand($user, $_GET['brand_id'] ?? '');
    json_out(['ok' => true, 'list' => dbAll('SELECT id,poa_month,created_by,created_at,updated_at,extra_json IS NULL AS old FROM poa_generations WHERE brand_id=? ORDER BY poa_month DESC,created_at DESC', [$brand['id']])]);
}

if ($method === 'GET' && $action === 'load') json_out(['ok' => true, 'poa' => poaOut(poaRow($user, $_GET['id'] ?? ''))]);

// ── Step 1: brand profile ────────────────────────────────────
if ($method === 'POST' && $action === 'save_profile') {
    $brand = poaBrand($user, bodyGet('brand_id')); $p = poaCleanProfile((array)bodyGet('profile', [])); $ok = !empty(body()['approve']);
    if ($ok) {
        $gap = [];
        foreach (POA_PROFILE as $k => [$h, , $need]) if ($need && ($p[$k] === '' || str_contains($p[$k], 'Ask the client:'))) $gap[] = $h;
        if (!$p['channels']) $gap[] = 'Ad channels';
        if ($gap) json_err('Fill these before approving: ' . implode(', ', $gap));
    }
    dbRun('INSERT INTO poa_brand_profiles (brand_id,profile_json,status,updated_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE profile_json=VALUES(profile_json),status=VALUES(status),updated_by=VALUES(updated_by)',
        [$brand['id'], json_encode($p, JSON_UNESCAPED_UNICODE), $ok ? 'approved' : 'draft', $who]);
    auditLog($user['id'], $who, $ok ? 'POA_PROFILE_APPROVED' : 'POA_PROFILE_SAVED', $brand['name']);
    json_out(['ok' => true, 'profile' => $p, 'status' => $ok ? 'approved' : 'draft']);
}

// Returns a draft to check on screen; nothing is saved until the person saves it.
if ($method === 'POST' && $action === 'draft_profile') {
    set_time_limit(240);
    $brand = poaBrand($user, bodyGet('brand_id')); $url = poaStr(bodyGet('website', ''), 300); $notes = poaStr(bodyGet('notes', ''), 4000);
    if ($url !== '' && !preg_match('#^https?://#i', $url)) $url = 'https://' . $url;
    $mem = array_diff_key(json_decode($brand['memory_json'] ?? '{}', true) ?: [], array_flip(['accountManager', 'accountEmail', 'accountPhone', 'founderName']));
    $ci = dbGet('SELECT crawled_json FROM consultant_generations WHERE brand_id=? ORDER BY created_at DESC LIMIT 1', [$brand['id']]);
    $crawl = array_intersect_key(json_decode($ci['crawled_json'] ?? '{}', true) ?: [], array_flip(['brand_overview', 'products', 'brand_identity', 'usps', 'competitors', 'customer_voice']));
    $site = '';
    if ($url !== '' && filter_var($url, FILTER_VALIDATE_URL)) { require_once __DIR__ . '/intelligence.php'; $site = mb_convert_encoding(jinaRead($url, 7000), 'UTF-8', 'UTF-8'); }
    $products = array_map(fn($p) => ['name' => $p['name'], 'price' => $p['details']['price'], 'facts' => $p['details']['facts']], array_values(poaProducts($brand['id'])));
    if ($site === '' && $notes === '' && !$crawl && !$mem) json_err('There is nothing to work from yet. Add the website address or a few notes about the brand.');
    $months = [];
    for ($m = date('Y-m'), $i = 0; $i < 3; $i++, $m = poaPrevMonth($m)) if ($x = poaBudgetMonth($brand['id'], $m)) $months[$m] = ['sales' => $x['sales'], 'ad_spend' => $x['spend'], 'roas' => $x['actual_roas']];
    $facts = array_filter(['brand' => $brand['name'], 'industry' => $brand['industry'], 'team_notes' => $notes, 'website_text' => $site, 'saved_brand_memory' => $mem, 'earlier_research' => $crawl, 'products' => array_slice($products, 0, 40), 'recent_months' => $months]);
    $d = poaAsk('Brand profile', POA_SYSTEM, poaProfilePrompt($facts), 4000, $brand['id'], null, $who);
    json_out(['ok' => true, 'profile' => poaCleanProfile(['website' => $url] + $d), 'site_read' => $site !== '', 'usage' => aiUsage()]);
}

// ── Step 2: products and personas ────────────────────────────
if ($method === 'POST' && $action === 'import_products') {
    $brand = poaBrand($user, bodyGet('brand_id'));
    $have = array_flip(array_map(fn($p) => mb_strtolower($p['name']), poaProducts($brand['id']))); $added = $skipped = 0;
    foreach (dbAll('SELECT * FROM pricing_products WHERE brand_id=?', [$brand['id']]) as $r) {
        $name = trim($r['name']);
        if (!poaRealName($name)) { $skipped++; continue; }
        if (isset($have[mb_strtolower($name)])) continue;
        $prices = array_filter(array_map(fn($v) => (float)($v['selling'] ?? 0), json_decode($r['variants_json'] ?: '[]', true) ?: []));
        dbRun('INSERT INTO poa_products (id,brand_id,name,details_json,updated_by) VALUES (?,?,?,?,?)', [uuid4(), $brand['id'], mb_substr($name, 0, 255),
            json_encode(poaCleanProduct(['price' => $prices ? min($prices) : 0, 'cost' => (float)$r['mfg_per_pc']]), JSON_UNESCAPED_UNICODE), $who]);
        $have[mb_strtolower($name)] = 1; $added++;
    }
    json_out(['ok' => true, 'added' => $added, 'skipped' => $skipped, 'products' => array_values(poaProducts($brand['id']))]);
}

if ($method === 'POST' && $action === 'save_product') {
    $brand = poaBrand($user, bodyGet('brand_id')); $in = (array)bodyGet('product', []); $id = (string)($in['id'] ?? ''); $name = poaStr($in['name'] ?? '', 255); $d = poaCleanProduct((array)($in['details'] ?? [])); $ok = !empty(body()['approve']);
    if (!poaRealName($name)) json_err('Enter the real product name');
    foreach (poaProducts($brand['id']) as $p) if ($p['id'] !== $id && mb_strtolower($p['name']) === mb_strtolower($name)) json_err("$name is already in the list");
    if ($ok) {
        if (!$d['personas']) json_err('Add at least one persona before approving');
        foreach ($d['personas'] as $x) if ($x['pain'] === '' || $x['value'] === '') json_err("Fill the pain point and value proposition for \"{$x['name']}\"");
    }
    if ($id !== '') {
        if (!dbGet('SELECT id FROM poa_products WHERE id=? AND brand_id=?', [$id, $brand['id']])) json_err('Product not found', 404);
        dbRun('UPDATE poa_products SET name=?,details_json=?,status=?,updated_by=? WHERE id=?', [$name, json_encode($d, JSON_UNESCAPED_UNICODE), $ok ? 'approved' : 'draft', $who, $id]);
    } else {
        $id = uuid4();
        dbRun('INSERT INTO poa_products (id,brand_id,name,details_json,status,updated_by) VALUES (?,?,?,?,?,?)', [$id, $brand['id'], $name, json_encode($d, JSON_UNESCAPED_UNICODE), $ok ? 'approved' : 'draft', $who]);
    }
    json_out(['ok' => true, 'id' => $id, 'products' => array_values(poaProducts($brand['id']))]);
}

if ($method === 'POST' && $action === 'delete_product') {
    $brand = poaBrand($user, bodyGet('brand_id'));
    dbRun('DELETE FROM poa_products WHERE id=? AND brand_id=?', [(string)bodyGet('id', ''), $brand['id']]);
    json_out(['ok' => true, 'products' => array_values(poaProducts($brand['id']))]);
}

if ($method === 'POST' && $action === 'draft_personas') {
    set_time_limit(240);
    $brand = poaBrand($user, bodyGet('brand_id')); [$profile, $status] = poaProfile($brand['id']);
    if ($status !== 'approved') json_err('Approve the brand profile first, so the personas follow it');
    $all = poaProducts($brand['id']); $pick = array_slice(array_values(array_intersect_key($all, array_flip(array_filter((array)bodyGet('ids', []), 'is_string')))), 0, 5);
    if (!$pick) json_err('Tick the products to draft');
    $facts = ['brand' => $brand['name'], 'profile' => array_diff_key($profile, array_flip(['tabs', 'extra', 'colour'])),
        'products_to_draft' => array_map(fn($p) => ['name' => $p['name']] + array_filter(array_diff_key($p['details'], ['personas' => 1])), $pick), 'other_products' => array_slice(array_values(array_diff(array_column($all, 'name'), array_column($pick, 'name'))), 0, 40)];
    $d = poaAsk('Personas', POA_SYSTEM, poaPersonaPrompt($facts), 1200 * count($pick) + 800, $brand['id'], null, $who); $n = 0;
    foreach ($pick as $p) foreach ((array)($d['products'] ?? []) as $r) {
        if (!is_array($r) || mb_strtolower(poaStr($r['name'] ?? '')) !== mb_strtolower($p['name'])) continue;
        $new = poaCleanProduct(['personas' => $r['personas'] ?? []] + $p['details']);
        if (!$new['personas']) continue;
        dbRun("UPDATE poa_products SET details_json=?,status='draft',updated_by=? WHERE id=?", [json_encode($new, JSON_UNESCAPED_UNICODE), $who, $p['id']]); $n++;
    }
    if (!$n) json_err('The AI answer did not match the products, so nothing was changed. Try again.', 422);
    json_out(['ok' => true, 'drafted' => $n, 'products' => array_values(poaProducts($brand['id'])), 'usage' => aiUsage()]);
}

// ── Step 3: monthly inputs ───────────────────────────────────
if ($method === 'POST' && $action === 'save_inputs') {
    $brand = poaBrand($user, bodyGet('brand_id')); $month = poaMonth(bodyGet('month')); $in = poaCleanInputs((array)bodyGet('inputs', []));
    dbRun('INSERT INTO poa_inputs (brand_id,poa_month,inputs_json,updated_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE inputs_json=VALUES(inputs_json),updated_by=VALUES(updated_by)', [$brand['id'], $month, json_encode($in, JSON_UNESCAPED_UNICODE), $who]);
    [$profile, $status] = poaProfile($brand['id']);
    json_out(['ok' => true, 'inputs' => $in, 'missing' => poaMissing($profile, $status, $in, poaChosen($in, poaProducts($brand['id'])))]);
}

// ── Step 4: the plan ─────────────────────────────────────────
// start makes an empty plan from the saved inputs; generate then fills it a few tabs at a time, so
// each request stays short and one that fails can be tried again on its own.
if ($method === 'POST' && $action === 'start') {
    $brand = poaBrand($user, bodyGet('brand_id')); $month = poaMonth(bodyGet('month'));
    $row = dbGet('SELECT inputs_json FROM poa_inputs WHERE brand_id=? AND poa_month=?', [$brand['id'], $month]);
    $in = poaCleanInputs(json_decode($row['inputs_json'] ?? '{}', true) ?: []); [$profile, $status] = poaProfile($brand['id']);
    $chosen = poaChosen($in, poaProducts($brand['id']));
    if ($miss = poaMissing($profile, $status, $in, $chosen)) json_err('Before generating: ' . implode('. ', $miss) . '.');
    $id = uuid4(); $t = $in['targets']; $fmt = fn($n) => '₹' . number_format($n);
    $ov = ['executive_summary' => '', 'target_revenue' => $fmt($t['revenue']), 'target_roas' => $t['roas'] . 'x', 'primary_kpi' => $profile['primary_kpi'], 'milestones' => [], 'team' => $in['team']];
    dbRun("INSERT INTO poa_generations (id,brand_id,brand_name,poa_month,overview_json,communication_json,competitors_json,website_json,creative_json,retention_json,created_by,extra_json) VALUES (?,?,?,?,?,'[]','[]','[]','[]','[]',?,?)",
        [$id, $brand['id'], $brand['name'], $month, json_encode($ov, JSON_UNESCAPED_UNICODE), $who ?: 'System', json_encode(['inputs' => $in, 'profile' => $profile, 'chosen' => $chosen, 'done' => []], JSON_UNESCAPED_UNICODE)]);
    auditLog($user['id'], $who, 'POA_CREATED', $brand['name'] . ' ' . $month);
    json_out(['ok' => true, 'poa' => poaOut(dbGet('SELECT * FROM poa_generations WHERE id=?', [$id]))]);
}

if ($method === 'POST' && $action === 'generate') {
    set_time_limit(240);
    $p = poaRow($user, bodyGet('id')); $extra = json_decode($p['extra_json'] ?? '', true);
    if (!$extra) json_err('This plan was made with the old version. Generate a new one.');
    $tabs = poaTabs($extra['profile']); $want = array_values(array_intersect(array_merge(['overview'], array_keys($tabs)), (array)bodyGet('tabs', [])));
    if (!$want) json_err('Nothing to write');
    $in = $extra['inputs']; $prev = poaPrevMonth(substr($p['poa_month'], 0, 7));
    $lastPlan = dbGet('SELECT * FROM poa_generations WHERE brand_id=? AND poa_month<? AND extra_json IS NOT NULL ORDER BY poa_month DESC,created_at DESC LIMIT 1', [$p['brand_id'], $p['poa_month']]);
    $short = fn(?string $j, array $keys) => array_slice(array_map(fn($r) => array_filter(array_intersect_key($r, array_flip($keys)), fn($v) => $v !== '' && $v !== null), json_decode($j ?? '[]', true) ?: []), 0, 15);
    $facts = array_filter([
        'brand' => $p['brand_name'], 'month' => date('F Y', strtotime($p['poa_month'] . '-01')), 'profile' => array_filter(array_diff_key($extra['profile'], array_flip(['tabs', 'extra', 'colour']))),
        'targets' => array_filter($in['targets']), 'budgets_in_rupees' => $in['budgets'], 'products' => array_map(fn($c) => array_filter(array_diff_key($c, ['status' => 1])), $extra['chosen']),
        'month_goal' => $in['goal'], 'offer' => $in['offer'], 'discount_limit' => $in['discount_cap'], 'problems_seen' => $in['problems'], 'fixes_wanted' => $in['fixes'],
        'competitors' => $in['competitors'] ?: $extra['profile']['competitors'], 'notes' => $in['notes'], 'team' => $in['team'],
        'last_month_numbers' => ($b = poaBudgetMonth($p['brand_id'], $prev)) ? ['sales' => $b['sales'], 'ad_spend' => $b['spend'], 'roas' => $b['actual_roas']] : null,
        'last_plan' => $lastPlan ? ['month' => $lastPlan['poa_month'], 'creative' => $short($lastPlan['creative_json'], ['product', 'angle', 'hook_idea', 'result', 'status']), 'retention' => $short($lastPlan['retention_json'], ['campaign', 'result'])] : null,
        'messages_already_planned' => in_array('communication', $want, true) ? null : $short($p['communication_json'], ['product', 'persona', 'pain_point', 'value_prop', 'angle']),
    ]);
    $rewrite = [];
    if (!empty(body()['rewrite'])) foreach ($want as $t) if ($t !== 'overview') $rewrite[$t] = json_decode($p[$t . '_json'], true) ?: [];
    $d = poaAsk(($rewrite ? 'Rewrite: ' : 'Plan: ') . implode(', ', $want), POA_SYSTEM, poaPlanPrompt($facts, $want, $tabs, getPoaDropdowns($p['brand_id']), $in['creative_qty'], $rewrite), 2000 + 700 * max(3, count($extra['chosen'])) * count($want), $p['brand_id'], $p['id'], $who);
    $new = [];
    foreach ($want as $t) {
        if (!array_key_exists($t, $d) || !is_array($d[$t])) json_err("The AI left out the $t part, so nothing was changed. Try again.", 422);
        if ($t !== 'overview') $new[$t] = poaCleanRows($d[$t], $tabs[$t]['cols']);
    }
    $new = poaFlagAll($new, $extra, $p['brand_id'], $p['brand_name']);
    // Other tabs may have been saved while the AI was writing, so read the plan again and change only these.
    db()->beginTransaction();
    $now = dbGet('SELECT overview_json,extra_json FROM poa_generations WHERE id=? FOR UPDATE', [$p['id']]);
    $ex = json_decode($now['extra_json'], true); $ex['done'] = array_values(array_unique(array_merge($ex['done'], $want)));
    foreach ($new as $t => $rows) dbRun("UPDATE poa_generations SET {$t}_json=? WHERE id=?", [json_encode($rows, JSON_UNESCAPED_UNICODE), $p['id']]);
    if (in_array('overview', $want, true)) {
        $ov = json_decode($now['overview_json'], true) ?: [];
        $ov['executive_summary'] = poaStr($d['overview']['executive_summary'] ?? '', 4000);
        $ov['milestones'] = array_values(array_filter(array_map(fn($m) => poaStr($m, 400), array_slice((array)($d['overview']['milestones'] ?? []), 0, 8)), 'strlen'));
        dbRun('UPDATE poa_generations SET overview_json=? WHERE id=?', [json_encode($ov, JSON_UNESCAPED_UNICODE), $p['id']]);
    }
    dbRun('UPDATE poa_generations SET extra_json=? WHERE id=?', [json_encode($ex, JSON_UNESCAPED_UNICODE), $p['id']]);
    db()->commit();
    json_out(['ok' => true, 'poa' => poaOut(dbGet('SELECT * FROM poa_generations WHERE id=?', [$p['id']])), 'usage' => aiUsage()]);
}

if ($method === 'POST' && $action === 'save') {
    $p = poaRow($user, bodyGet('id')); $extra = json_decode($p['extra_json'] ?? '', true) ?: null; $tabs = poaTabs($extra['profile'] ?? null);
    $o = (array)bodyGet('overview', []); $ov = json_decode($p['overview_json'], true) ?: [];
    $ov['executive_summary'] = poaStr($o['executive_summary'] ?? '', 4000);
    $ov['milestones'] = array_values(array_filter(array_map(fn($m) => poaStr($m, 400), array_slice((array)($o['milestones'] ?? []), 0, 20)), 'strlen'));
    $ov['team'] = []; foreach ((array)($o['team'] ?? []) as $k => $v) if (poaStr($v) !== '') $ov['team'][poaStr($k, 60)] = poaStr($v, 100);
    $rows = []; $in = (array)bodyGet('rows', []);
    foreach ($tabs as $t => $def) if (array_key_exists($t, $in)) $rows[$t] = poaCleanRows($in[$t], $def['cols']);
    if ($extra) $rows = poaFlagAll($rows, $extra, $p['brand_id'], $p['brand_name']);
    dbRun('UPDATE poa_generations SET overview_json=? WHERE id=?', [json_encode($ov, JSON_UNESCAPED_UNICODE), $p['id']]);
    foreach ($rows as $t => $r) dbRun("UPDATE poa_generations SET {$t}_json=? WHERE id=?", [json_encode($r, JSON_UNESCAPED_UNICODE), $p['id']]);
    json_out(['ok' => true, 'poa' => poaOut(dbGet('SELECT * FROM poa_generations WHERE id=?', [$p['id']]))]);
}

if ($method === 'POST' && $action === 'save_dropdowns') {
    $brand = poaBrand($user, bodyGet('brand_id')); $cat = poaStr(bodyGet('category', ''), 100); $val = poaStr(bodyGet('value', ''), 255);
    if (!isset($DEFAULT_DROPDOWNS[$cat]) || $val === '') json_err('Choose a list and enter the new option');
    if (!in_array($val, getPoaDropdowns($brand['id'])[$cat], true)) dbRun('INSERT INTO poa_dropdown_lists (id,brand_id,list_category,item_value,is_active) VALUES (?,?,?,?,1)', [uuid4(), $brand['id'], $cat, $val]);
    json_out(['ok' => true, 'dropdowns' => getPoaDropdowns($brand['id'])]);
}

if ($method === 'GET' && $action === 'export_xlsx') {
    require_once __DIR__ . '/poa_xlsx.php';
    $p = poaRow($user, $_GET['id'] ?? ''); $brand = poaBrand($user, $p['brand_id']); $o = poaOut($p); $extra = json_decode($p['extra_json'] ?? '', true) ?: [];
    $bin = poaWorkbook($brand, $p['poa_month'], $o['overview'], $o['tabs'], $o['rows'], $extra, getPoaDropdowns($brand['id']));
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="POA_' . (preg_replace('/[^A-Za-z0-9]+/', '_', $brand['name']) ?: 'brand') . '_' . substr($p['poa_month'], 0, 7) . '.xlsx"');
    header('Content-Length: ' . strlen($bin)); header('Cache-Control: no-store');
    echo $bin; exit;
}

json_err('Action not found', 404);
