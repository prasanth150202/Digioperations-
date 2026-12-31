<?php
// Monthly plan of action. Order of work: brand profile → products and personas → monthly inputs → approvals → plan.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/poa_lib.php';
require_once __DIR__ . '/poa_data.php';
require_once __DIR__ . '/poa_review.php';
require_once __DIR__ . '/poa_channels.php';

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
/** Saved inputs, this month's products and what was approved: all a plan is built from. */
function poaBasis(string $brandId, string $month): array {
    $row = dbGet('SELECT inputs_json FROM poa_inputs WHERE brand_id=? AND poa_month=?', [$brandId, $month]);
    $in = poaCleanInputs(json_decode($row['inputs_json'] ?? '{}', true) ?: []);
    return [$in, poaChosen($in, poaProducts($brandId)), poaReviewLoad($brandId, $month)];
}
function poaPrevMonth(string $m): string { return date('Y-m', strtotime("$m-01 -1 month")); }

/** A saved POA the way the screen reads it. */
function poaOut(array $p): array {
    $extra = json_decode($p['extra_json'] ?? '', true) ?: null;
    $tabs = poaTabs($extra['profile'] ?? null, $extra['v'] ?? 1, $extra['review'] ?? null); $rows = [];
    foreach ($tabs as $t => $_) $rows[$t] = poaTabRows($p, $extra, $t);
    $u = dbGet('SELECT COALESCE(SUM(tokens_in),0) i, COALESCE(SUM(tokens_out),0) o FROM poa_ai_log WHERE poa_id=?', [$p['id']]);
    return ['id' => $p['id'], 'brand_id' => $p['brand_id'], 'month' => $p['poa_month'], 'created_by' => $p['created_by'], 'created_at' => $p['created_at'], 'updated_at' => $p['updated_at'],
        'old' => $extra === null, 'v' => $extra['v'] ?? 1, 'reality' => $extra['reality'] ?? null, 'overview' => json_decode($p['overview_json'] ?: '{}', true) ?: [], 'tabs' => $tabs, 'rows' => $rows,
        'inputs' => $extra['inputs'] ?? null, 'chosen' => $extra['chosen'] ?? [], 'done' => $extra['done'] ?? [], 'tokens' => ['in' => (int)$u['i'], 'out' => (int)$u['o']]];
}
/** Everything a "number now" may quote, or null for plans made before the data was kept. */
function poaKnown(array $extra): ?string {
    return ($extra['v'] ?? 1) < 2 ? null : json_encode([$extra['data'] ?? [], $extra['reality'] ?? [], $extra['inputs']['problems'] ?? '', $extra['inputs']['notes'] ?? ''], JSON_UNESCAPED_UNICODE);
}
/** The saved data for the screen, with the brand's competitors. */
function poaDataOut(array $brand, ?array $in): array {
    $c = dbGet("SELECT data_json FROM poa_data WHERE brand_id=? AND part='competitors'", [$brand['id']]);
    return pdOut($brand, (float)($in['targets']['revenue'] ?? 0), array_sum($in['budgets']['ads'] ?? [])) + ['competitors' => json_decode($c['data_json'] ?? '', true) ?: ['list' => [], 'at' => 0]];
}
function poaFlagAll(array $rows, array $extra, string $brandId, string $brandName): array {
    $products = array_column($extra['chosen'], 'name'); $others = poaOtherLines($brandId); $ch = poaChannelTabs($extra['review'] ?? null);
    foreach ($rows as $t => $r) $rows[$t] = poaFlag($t, $r, array_merge([$brandName], $products), $products, $others, ($k = poaKnown($extra)) !== null && $t === 'creative' ? $k . json_encode([$extra['chosen'], $extra['inputs']['offer'] ?? ''], JSON_UNESCAPED_UNICODE) : $k);
    foreach (array_intersect_key($rows, $ch) as $t => $r) if ($r && abs(($sum = array_sum(array_map(fn($x) => (float)$x['budget'], $r))) - $ch[$t]['total']) >= 1) $rows[$t][0]['_flag'] = trim(($r[0]['_flag'] ?? '') . ' These budgets add up to ' . pdRs($sum) . ', but ' . pdRs($ch[$t]['total']) . ' is approved.');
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
        'review' => (function () use ($brand, $month) { [$i, $ch, $r] = poaBasis($brand['id'], $month); $s = pdLoad($brand['id']); return poaReviewOut($r, $i, $month, $ch, $s, poaMoney($brand['id'], $month, $s, $i, $ch)); })(),
        'data' => poaDataOut($brand, $in ? json_decode($in['inputs_json'], true) : null), 'languages' => POA_LANGS, 'dropdowns' => getPoaDropdowns($brand['id']), 'poa' => $poa ? poaOut($poa) : null, 'tokens_month' => ['in' => (int)$u['i'], 'out' => (int)$u['o']],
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

// ── Step 3: what the data says ───────────────────────────────
// One part per request and one request at a time for everybody, so the server never works on more than one.
if ($method === 'POST' && $action === 'data_pull') {
    ini_set('memory_limit', '20M'); set_time_limit(100);
    $brand = poaBrand($user, bodyGet('brand_id')); $b = pdBrand($brand); $force = !empty(body()['refresh']);
    if (!(int)(dbGet("SELECT GET_LOCK('poa_data',0) AS ok")['ok'] ?? 0)) json_out(['ok' => true, 'busy' => true]);
    $due = pdDue($b, pdLoad($brand['id']), $force); $part = $due[0] ?? null;
    if ($part) pdPull($b, $part);
    dbGet("SELECT RELEASE_LOCK('poa_data') AS ok");
    $left = array_slice($due, 1); $out = ['ok' => true, 'left' => count($left), 'next' => $left ? PD_NAMES[$left[0]] : '', 'mb' => round(memory_get_peak_usage(true) / 1048576, 1)];
    if (!$left) { $in = dbGet('SELECT inputs_json FROM poa_inputs WHERE brand_id=? AND poa_month=?', [$brand['id'], poaMonth(bodyGet('month'))]); $out['data'] = poaDataOut($brand, $in ? json_decode($in['inputs_json'], true) : null); }
    json_out($out);
}

if ($method === 'POST' && in_array($action, ['find_competitors', 'check_competitors', 'save_competitors'], true)) {
    set_time_limit(200);
    $brand = poaBrand($user, bodyGet('brand_id')); $list = poaCleanCompetitors(bodyGet('list', []));
    if ($action === 'find_competitors') {
        [$profile] = poaProfile($brand['id']);
        $new = poaFindCompetitors(array_filter(['brand' => $brand['name'], 'website' => $profile['website'] ?? '', 'sells' => $profile['category'] ?? $brand['industry'], 'our_products' => array_map(fn($p) => array_filter(['name' => $p['name'], 'lowest_price' => $p['details']['price'], 'facts' => mb_substr($p['details']['facts'], 0, 300)]), array_slice(array_values(poaProducts($brand['id'])), 0, 6)), 'most_orders_come_from' => array_slice(array_keys(pdLoad($brand['id'])['places']['data']['states'] ?? []), 0, 4), 'names_the_team_gave' => $profile['competitors'] ?? '']), $brand['id'], $who);
        // Rows a person has already confirmed stay as they are.
        $keep = array_values(array_filter($list, fn($c) => $c['ok'])); $have = array_map(fn($c) => mb_strtolower($c['name']), $keep);
        $list = array_slice(array_merge($keep, array_values(array_filter($new, fn($c) => !in_array(mb_strtolower($c['name']), $have, true)))), 0, 8);
    }
    if ($action === 'check_competitors') foreach ($list as $i => &$c) if ($i < 8) $c['seen'] = siteCheckPrice($c['link'], $c['price']);
    unset($c);
    $d = ['list' => $list, 'at' => time(), 'by' => $who];
    dbRun("INSERT INTO poa_data (brand_id,part,data_json,pulled_at,tried_at) VALUES (?,'competitors',?,?,?) ON DUPLICATE KEY UPDATE data_json=VALUES(data_json),pulled_at=VALUES(pulled_at)", [$brand['id'], json_encode($d, JSON_UNESCAPED_UNICODE), time(), time()]);
    json_out(['ok' => true, 'competitors' => $d]);
}

// ── Step 4: monthly inputs ───────────────────────────────────
if ($method === 'POST' && $action === 'save_inputs') {
    $brand = poaBrand($user, bodyGet('brand_id')); $month = poaMonth(bodyGet('month')); $in = poaCleanInputs((array)bodyGet('inputs', []));
    dbRun('INSERT INTO poa_inputs (brand_id,poa_month,inputs_json,updated_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE inputs_json=VALUES(inputs_json),updated_by=VALUES(updated_by)', [$brand['id'], $month, json_encode($in, JSON_UNESCAPED_UNICODE), $who]);
    [$profile, $status] = poaProfile($brand['id']);
    [$in, $chosen, $r] = poaBasis($brand['id'], $month);
    json_out(['ok' => true, 'inputs' => $in, 'missing' => poaMissing($profile, $status, $in, $chosen), 'review' => poaReviewOut($r, $in, $month, $chosen, $s = pdLoad($brand['id']), poaMoney($brand['id'], $month, $s, $in, $chosen))]);
}

// ── Step 5: approvals ────────────────────────────────────────
// AI suggests, a person corrects and approves. Suggesting a part again takes its approval away.
if ($method === 'POST' && $action === 'draft_review') {
    set_time_limit(240);
    $brand = poaBrand($user, bodyGet('brand_id')); $month = poaMonth(bodyGet('month')); [$in, $chosen, $r] = poaBasis($brand['id'], $month); [$profile, $status] = poaProfile($brand['id']);
    if ($miss = poaMissing($profile, $status, $in, $chosen)) json_err('Before suggesting: ' . implode('. ', $miss) . '.');
    $want = array_values(array_diff(array_intersect(array_keys(POA_REVIEW), (array)bodyGet('parts', [])), ['languages']));
    if (!$want) json_err('Nothing to suggest');
    $made = in_array('creatives', $want, true);
    if ($made) { $want = ['creatives']; $gap = array_diff_key(poaReviewGaps($r, $in, $month, $chosen), ['creatives' => 1, 'problems' => 1, 'channels' => 1]); if ($gap) json_err('Before the creatives: ' . implode('. ', $gap) . '.'); }
    $saved = pdLoad($brand['id']); $money = poaMoney($brand['id'], $month, $saved, $in, $chosen); $data = array_diff_key(pdFacts($saved), ['website_pages' => 1] + (in_array('channels', $want, true) ? [] : ['google_searches' => 1])); $keep = [];
    foreach (array_diff_key(POA_REVIEW, array_flip($want), ['creatives' => 1]) as $p => $_) if (isset($r['ok'][$p])) $keep[$p] = $r[$p];
    $facts = array_filter(['brand' => $brand['name'], 'month' => date('F Y', strtotime("$month-01")), 'profile' => array_filter(array_diff_key($profile, array_flip(['tabs', 'extra', 'colour']))), 'products' => array_map(fn($c) => array_filter(array_diff_key($c, ['status' => 1])), $chosen),
        'targets' => array_filter($in['targets']), 'budgets_in_rupees' => $in['budgets'], 'month_goal' => $in['goal'], 'offer' => $in['offer'], 'discount_limit' => $in['discount_cap'], 'problems_the_team_noted' => $in['problems'], 'fixes_wanted' => $in['fixes'], 'notes' => $in['notes'],
        'limits' => $money, 'calendar' => poaCalendar($month), 'orders_by_language' => array_map(fn($x) => "$x%", pdLanguages($saved)), 'already_approved' => $keep, 'angles' => $made ? $r['angles'] : null, 'languages' => $made ? $r['languages'] : null, 'data' => $data, 'what_the_target_needs' => pdReality($saved, $in['targets']['revenue'], array_sum($in['budgets']['ads']))]);
    $d = poaAsk('Suggest: ' . implode(', ', $want), POA_SYSTEM, poaReviewPrompt($facts, $want, $in['angles']), $made ? 1000 + 700 * count($r['angles']) : 3500, $brand['id'], null, $who);
    // Another part may have been approved while the AI was working, so read again and change only these.
    $r = poaReviewLoad($brand['id'], $month);
    foreach ($want as $p) {
        if (!array_key_exists($p, $d) || !is_array($d[$p])) json_err('The AI left out the ' . POA_REVIEW[$p] . ', so nothing was changed. Try again.', 422);
        $r[$p] = poaReviewClean($p, $d[$p], $r, $month); unset($r['ok'][$p]);
        if ($p === 'channels') $r[$p] = poaCapBudget(poaFitBudget($r[$p], $money['ad_spend']), $money);
    }
    poaReviewStore($brand['id'], $month, $r);
    json_out(['ok' => true, 'review' => poaReviewOut($r, $in, $month, $chosen, $saved, $money), 'usage' => aiUsage()]);
}

if ($method === 'POST' && $action === 'approve_review') {
    $brand = poaBrand($user, bodyGet('brand_id')); $month = poaMonth(bodyGet('month')); $p = (string)bodyGet('part', ''); [$in, $chosen, $r] = poaBasis($brand['id'], $month);
    if (!isset(POA_REVIEW[$p])) json_err('Nothing to approve');
    if ($p === 'creatives' && ($gap = array_diff_key(poaReviewGaps($r, $in, $month, $chosen), ['creatives' => 1, 'problems' => 1, 'channels' => 1]))) json_err('Before the creatives: ' . implode('. ', $gap) . '.');
    $r[$p] = poaReviewClean($p, bodyGet('value', []), $r, $month);
    if (($bad = poaReviewFault($p, $r, $month, $chosen, $in)) !== '') json_err($bad);
    $r['ok'][$p] = ['by' => $who, 'at' => time(), 'basis' => poaReviewBasis($p, $r, $in)];
    poaReviewStore($brand['id'], $month, $r);
    auditLog($user['id'], $who, 'POA_APPROVED', "{$brand['name']} $month: " . POA_REVIEW[$p]);
    json_out(['ok' => true, 'review' => poaReviewOut($r, $in, $month, $chosen, $s = pdLoad($brand['id']), poaMoney($brand['id'], $month, $s, $in, $chosen))]);
}

// ── Step 6: the plan ─────────────────────────────────────────
// start makes an empty plan from the saved inputs; generate then fills it a few tabs at a time, so
// each request stays short and one that fails can be tried again on its own.
if ($method === 'POST' && $action === 'start') {
    $brand = poaBrand($user, bodyGet('brand_id')); $month = poaMonth(bodyGet('month'));
    [$in, $chosen, $review] = poaBasis($brand['id'], $month); [$profile, $status] = poaProfile($brand['id']);
    if ($miss = array_merge(poaMissing($profile, $status, $in, $chosen), array_values(poaReviewGaps($review, $in, $month, $chosen)))) json_err('Before generating: ' . implode('. ', $miss) . '.');
    // The plan is written from what was approved, not from the notes.
    $in['languages'] = $review['languages']; $in['angles'] = count($review['angles']); $in['problems'] = poaReviewProblems($review);
    $in['budgets']['ads'] = array_column($review['channels'], 'budget', 'name');
    // The plan keeps the numbers it was built from, so it can be checked later.
    $saved = pdLoad($brand['id']); $ads = array_sum($in['budgets']['ads']); $real = pdReality($saved, $in['targets']['revenue'], $ads);
    $id = uuid4();
    $ov = ['sheet' => poaSheet($brand['name'], $month, $in, $chosen, $profile, $saved, $real), 'languages' => $in['languages']];
    $money = poaMoney($brand['id'], $month, $saved, $in, $chosen); $mon = []; for ($t = strtotime("$month-01"); date('Y-m', $t) === $month; $t = strtotime('+1 day', $t)) if (date('N', $t) === '1') $mon[] = date('j', $t);
    if (empty($real['likely'])) array_splice($ov['sheet'], array_search('Total budget', array_column($ov['sheet'], 'k'), true), 0, [['k' => 'Realistic sales', 'v' => isset($money['tracker_return']) ? pdRs(min(round($ads * $money['tracker_return'], -3), $in['targets']['revenue'])) . " at the last two months' {$money['tracker_return']}x"
        : 'No past sales to judge from. Spend ' . pdRs($money['first_test']) . ' in the first 10 days, then set this from the real cost per order.']]);
    $at = array_search('Total budget', array_column($ov['sheet'], 'k'), true);
    array_splice($ov['sheet'], $at, 0, [['k' => 'Break-even return', 'v' => isset($money['break_even_return']) ? "{$money['break_even_return']}x, after product, packing, delivery, returns, tax and fees" : (isset($money['left_for_ads']) ? 'One order loses money before any ads. Check the price and costs.' : 'Add the cost of these products in the Pricing Calculator: ' . implode(', ', $money['cost_missing'] ?? []))],
        ['k' => 'Most an order may cost', 'v' => isset($money['order_limit']) ? pdRs($money['order_limit']) . ", from {$money['order_limit_from']}" : 'Set it after the first 10 days'],
        ['k' => 'Weekly check', 'v' => 'Mondays: ' . implode(', ', $mon) . ' ' . date('M', strtotime("$month-01")) . '. Compare spend and cost per order with each channel tab, then move money by its rule.']]);
    array_splice($ov['sheet'], 2, 0, array_merge([['k' => 'Monthly theme', 'v' => $review['theme']['name']]], $review['days'] ? [['k' => 'Special days', 'v' => implode("\n", array_map(fn($d) => date('j M', strtotime($d['date'])) . ": {$d['name']}", $review['days']))]] : []));
    dbRun("INSERT INTO poa_generations (id,brand_id,brand_name,poa_month,overview_json,communication_json,competitors_json,website_json,creative_json,retention_json,created_by,extra_json) VALUES (?,?,?,?,?,'[]','[]','[]','[]','[]',?,?)",
        [$id, $brand['id'], $brand['name'], $month, json_encode($ov, JSON_UNESCAPED_UNICODE), $who ?: 'System', json_encode(['v' => POA_V, 'data' => pdFacts($saved), 'reality' => $real, 'competitors' => array_values(array_filter($saved['competitors']['data']['list'] ?? [], fn($c) => $c['ok'])), 'inputs' => $in, 'profile' => $profile, 'chosen' => $chosen, 'review' => $review, 'limits' => $money, 'ch' => [], 'done' => []], JSON_UNESCAPED_UNICODE)]);
    auditLog($user['id'], $who, 'POA_CREATED', $brand['name'] . ' ' . $month);
    json_out(['ok' => true, 'poa' => poaOut(dbGet('SELECT * FROM poa_generations WHERE id=?', [$id]))]);
}

if ($method === 'POST' && $action === 'generate') {
    set_time_limit(240);
    $p = poaRow($user, bodyGet('id')); $extra = json_decode($p['extra_json'] ?? '', true);
    if (!$extra || ($extra['v'] ?? 1) < POA_V) json_err('This plan has the old layout. Generate a new one.');
    $tabs = poaTabs($extra['profile'], POA_V, $extra['review'] ?? null); $want = array_values(array_intersect(array_merge(['overview'], array_keys($tabs)), (array)bodyGet('tabs', [])));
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
        'last_plan' => $lastPlan ? ['month' => $lastPlan['poa_month'], 'creative' => $short($lastPlan['creative_json'], ['product', 'angle', 'type', 'hook_idea', 'hook', 'result', 'status']), 'retention' => $short($lastPlan['retention_json'], ['campaign', 'result'])] : null,
        'messages_already_planned' => in_array('communication', $want, true) ? null : $short($p['communication_json'], ['item', 'who', 'problem', 'message', 'donts']),
        'languages' => $in['languages'], 'data' => in_array('website', $want, true) ? $extra['data'] : array_diff_key($extra['data'], ['website_pages' => 1, 'website_faults' => 1]), 'what_the_target_needs' => $extra['reality'], 'competitors_checked' => array_map(fn($c) => array_filter(array_diff_key($c, ['ok' => 1])), $extra['competitors']),
    ]);
    if ($rev = $extra['review'] ?? null) {
        $facts['current_problems'] = $rev['problems']; $facts['monthly_theme'] = $rev['theme']; if ($rev['days']) $facts['special_days'] = $rev['days'];
        unset($facts['data']['findings'], $facts['problems_seen']);
        if (!empty($rev['channels'])) { $facts['channel_budgets'] = $rev['channels']; $facts['limits'] = $extra['limits'] ?? []; if (isset($facts['limits']['most_an_order_may_cost'])) $facts['limits'] += ['order_limit' => $facts['limits']['most_an_order_may_cost']]; $facts['approved_angles'] = $rev['angles']; }
    }
    $rewrite = [];
    if (!empty(body()['rewrite'])) foreach ($want as $t) if ($t !== 'overview') $rewrite[$t] = poaTabRows($p, $extra, $t);
    // Creative is written one angle at a time, so every script gets the AI's full attention and no answer is cut short.
    $at = 0;
    if ($want === ['creative']) {
        $sets = []; foreach (json_decode($p['creative_json'], true) ?: [] as $r) $sets[$r['product'] . '|' . $r['angle']][] = $r;
        $sets = array_values($sets); $at = max(1, min((int)bodyGet('angle', 1), $in['angles'], count($sets) + 1));
        if ($rewrite) $rewrite = isset($sets[$at - 1]) ? ['creative' => $sets[$at - 1]] : [];
        $facts['product_for_this_angle'] = $sets[$at - 1][0]['product'] ?? $extra['chosen'][($at - 1) % count($extra['chosen'])]['name'];
        $facts['angles_already_written'] = array_map(fn($x) => ['product' => $x[0]['product'], 'angle' => $x[0]['angle'], 'hooks' => array_column($x, 'hook')], array_values(array_diff_key($sets, [$at - 1 => 1])));
        if ($rev) {   // the approved angle; one already in the plan keeps the name the team gave it there
            $key = fn($x) => $x['product'] . '|' . $x['angle']; $have = isset($sets[$at - 1]) ? $key($sets[$at - 1][0]) : null; $done = array_map(fn($x) => $key($x[0]), $sets); $n = null;
            foreach ($rev['angles'] as $i => $a) if ($have !== null ? $key($a) === $have : !in_array($key($a), $done, true)) { $n = $i; break; }
            $n ??= min($at, count($rev['angles'])) - 1; $a = $rev['angles'][$n];
            if ($have !== null) $a = ['product' => $sets[$at - 1][0]['product'], 'angle' => $sets[$at - 1][0]['angle']] + $a;
            $facts['product_for_this_angle'] = $a['product']; $facts['approved_angle'] = array_filter($a);
            $facts['approved_pieces'] = array_map(fn($c) => array_diff_key($c, ['n' => 1]), array_values(array_filter($rev['creatives'], fn($c) => $c['n'] === $n + 1)));
        }
    } elseif (in_array('creative', $want, true)) json_err('Creative is written on its own');
    $d = poaAsk(($rewrite ? 'Rewrite: ' : 'Plan: ') . implode(', ', $want), POA_SYSTEM, poaPlanPrompt($facts, $want, $tabs, getPoaDropdowns($p['brand_id']), $at, $in['budgets'], $rewrite), $at ? 7000 : 2000 + 700 * max(3, count($extra['chosen'])) * count($want), $p['brand_id'], $p['id'], $who);
    $new = [];
    foreach ($want as $t) {
        if (!array_key_exists($t, $d) || !is_array($d[$t])) json_err("The AI left out the $t part, so nothing was changed. Try again.", 422);
        if ($t !== 'overview') $new[$t] = poaCleanRows($d[$t], $tabs[$t]['cols']);
        if (isset($tabs[$t]['total'])) $new[$t] = poaFitBudget($new[$t], $tabs[$t]['total']);
    }
    if ($at) {
        if (count($new['creative']) < 6) json_err('The AI left out some of the scripts, so nothing was changed. Try again.', 422);
        $new['creative'] = array_map(fn($r) => ['product' => $new['creative'][0]['product'], 'angle' => $new['creative'][0]['angle']] + $r, array_slice($new['creative'], 0, 6));
        $frames = array_merge(array_keys(POA_VIDEO_FRAMES), array_keys(POA_IMAGE_FRAMES));
        foreach ($new['creative'] as $i => &$r) {
            $r['type'] = POA_PIECES[$i]; $r['product'] = $facts['product_for_this_angle'];
            if ($rev) { $r['angle'] = $facts['approved_angle']['angle']; $r['language'] = $facts['approved_pieces'][$i]['language'] ?? $r['language']; }
            $r['hook'] = preg_replace('/^\s*\d+\s*(?:-|–|to)\s*\d+\s*s\s*:\s*/i', '', $r['hook']);
            foreach ($frames as $f) if (strcasecmp($f, trim($r['framework'])) === 0) $r['framework'] = $f;
        }
        unset($r);
        $sets[$at - 1] = $new['creative']; $new['creative'] = array_merge(...$sets);
    }
    $new = poaFlagAll($new, $extra, $p['brand_id'], $p['brand_name']);
    // The screen sends an angle back once when an editor would.
    $weak = $at ? count(array_filter(array_slice($new['creative'], array_sum(array_map('count', array_slice($sets, 0, $at - 1))), 6), fn($r) => !empty($r['_flag']))) : 0;
    // Other tabs may have been saved while the AI was writing, so read the plan again and change only these.
    db()->beginTransaction();
    $now = dbGet('SELECT overview_json,extra_json FROM poa_generations WHERE id=? FOR UPDATE', [$p['id']]);
    $ex = json_decode($now['extra_json'], true); $ex['done'] = array_values(array_unique(array_merge($ex['done'], $at && $at < $in['angles'] ? [] : $want)));
    foreach ($new as $t => $rows) if (str_starts_with($t, 'ch_')) $ex['ch'][$t] = $rows; else dbRun("UPDATE poa_generations SET {$t}_json=? WHERE id=?", [json_encode($rows, JSON_UNESCAPED_UNICODE), $p['id']]);
    if (in_array('overview', $want, true)) {
        $ov = json_decode($now['overview_json'], true) ?: [];
        $a = $d['overview'];
        foreach ($ov['sheet'] as &$r) if (($k = array_search($r['k'], POA_OV_AI, true)) !== false && poaStr($a[$k] ?? '') !== '') $r['v'] = poaStr($a[$k], 800);
        unset($r); $ov['sheet'] = poaCleanSheet($ov['sheet'], poaKnown($extra));
        dbRun('UPDATE poa_generations SET overview_json=? WHERE id=?', [json_encode($ov, JSON_UNESCAPED_UNICODE), $p['id']]);
    }
    dbRun('UPDATE poa_generations SET extra_json=? WHERE id=?', [json_encode($ex, JSON_UNESCAPED_UNICODE), $p['id']]);
    db()->commit();
    json_out(['ok' => true, 'poa' => poaOut(dbGet('SELECT * FROM poa_generations WHERE id=?', [$p['id']])), 'usage' => aiUsage(), 'weak' => $weak]);
}

if ($method === 'POST' && $action === 'save') {
    $p = poaRow($user, bodyGet('id')); $extra = json_decode($p['extra_json'] ?? '', true) ?: null; $tabs = poaTabs($extra['profile'] ?? null, $extra['v'] ?? 1, $extra['review'] ?? null);
    $o = (array)bodyGet('overview', []); $ov = json_decode($p['overview_json'], true) ?: [];
    if (($extra['v'] ?? 1) >= 2) $ov['sheet'] = poaCleanSheet($o['sheet'] ?? [], poaKnown($extra));
    else {
        $ov['executive_summary'] = poaStr($o['executive_summary'] ?? '', 4000);
        $ov['milestones'] = array_values(array_filter(array_map(fn($m) => poaStr($m, 400), array_slice((array)($o['milestones'] ?? []), 0, 20)), 'strlen'));
        $ov['team'] = []; foreach ((array)($o['team'] ?? []) as $k => $v) if (poaStr($v) !== '') $ov['team'][poaStr($k, 60)] = poaStr($v, 100);
    }
    $rows = []; $in = (array)bodyGet('rows', []);
    foreach ($tabs as $t => $def) if (array_key_exists($t, $in)) $rows[$t] = poaCleanRows($in[$t], $def['cols']);
    if ($extra) $rows = poaFlagAll($rows, $extra, $p['brand_id'], $p['brand_name']);
    dbRun('UPDATE poa_generations SET overview_json=? WHERE id=?', [json_encode($ov, JSON_UNESCAPED_UNICODE), $p['id']]);
    foreach ($rows as $t => $r) if (!str_starts_with($t, 'ch_')) dbRun("UPDATE poa_generations SET {$t}_json=? WHERE id=?", [json_encode($r, JSON_UNESCAPED_UNICODE), $p['id']]);
    if ($ch = array_filter($rows, fn($t) => str_starts_with($t, 'ch_'), ARRAY_FILTER_USE_KEY)) {
        db()->beginTransaction(); $ex = json_decode(dbGet('SELECT extra_json FROM poa_generations WHERE id=? FOR UPDATE', [$p['id']])['extra_json'], true);
        $ex['ch'] = $ch + ($ex['ch'] ?? []); dbRun('UPDATE poa_generations SET extra_json=? WHERE id=?', [json_encode($ex, JSON_UNESCAPED_UNICODE), $p['id']]); db()->commit();
    }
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
