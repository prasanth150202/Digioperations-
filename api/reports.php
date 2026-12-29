<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/shopify_ql.php';

$user = requireAuth();
if ($user['role'] !== 'superadmin' && !in_array('reports', $user['pages']) && !in_array('monthly_reports', $user['pages'])) {
    json_err('Access denied', 403);
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// GET list of reports for a brand
if ($method === 'GET' && $action === 'list') {
    $brandId = $_GET['brand_id'] ?? '';
    
    if ($brandId) {
        // Check brand access
        $brand = dbGet('SELECT slug FROM brands WHERE id=?', [$brandId]);
        if (!$brand || !canAccessBrand($user, $brand['slug'])) json_err('Access denied', 403);
        
        $reports = dbAll('SELECT r.*, rl.unique_token, rl.view_count, rl.last_viewed, b.name as brand_name 
                          FROM reports r 
                          JOIN brands b ON b.id = r.brand_id
                          LEFT JOIN report_links rl ON rl.report_id = r.id 
                          WHERE r.brand_id = ? 
                          ORDER BY r.created_at DESC', [$brandId]);
    } else {
        // List all reports that the user has access to
        if ($user['role'] === 'superadmin' || $user['brands'] === '*') {
            $reports = dbAll('SELECT r.*, rl.unique_token, rl.view_count, rl.last_viewed, b.name as brand_name 
                              FROM reports r 
                              JOIN brands b ON b.id = r.brand_id
                              LEFT JOIN report_links rl ON rl.report_id = r.id 
                              ORDER BY r.created_at DESC');
        } else {
            $brands = is_array($user['brands']) ? $user['brands'] : json_decode($user['brands'] ?? '[]', true);
            if (empty($brands)) {
                $reports = [];
            } else {
                $placeholders = implode(',', array_fill(0, count($brands), '?'));
                $reports = dbAll("SELECT r.*, rl.unique_token, rl.view_count, rl.last_viewed, b.name as brand_name 
                                  FROM reports r 
                                  JOIN brands b ON b.id = r.brand_id
                                  LEFT JOIN report_links rl ON rl.report_id = r.id 
                                  WHERE b.slug IN ($placeholders) 
                                  ORDER BY r.created_at DESC", $brands);
            }
        }
    }
    
    json_out($reports);
}

// GET check missing data for a date range
if ($method === 'GET' && $action === 'check_missing') {
    $brandId = $_GET['brand_id'] ?? '';
    $startStr = $_GET['start_date'] ?? '';
    $endStr = $_GET['end_date'] ?? '';
    
    if (!$brandId || !$startStr || !$endStr) json_err('brand_id, start_date, and end_date required');
    
    $brand = dbGet('SELECT slug FROM brands WHERE id=?', [$brandId]);
    if (!$brand || !canAccessBrand($user, $brand['slug'])) json_err('Access denied', 403);
    
    $start = new DateTime($startStr);
    $end = new DateTime($endStr);
    $interval = new DateInterval('P1D');
    $range = new DatePeriod($start, $interval, $end->modify('+1 day'));
    
    // Fetch all existing day date records
    $dayRows = dbAll('SELECT day_date, channels_json, meta_sales, google_sales, mp_sales, ret_sales 
                      FROM budget_days 
                      WHERE brand_id = ? AND day_date BETWEEN ? AND ?', 
                      [$brandId, $startStr, $endStr]);
                      
    $existing = [];
    foreach ($dayRows as $row) {
        $existing[$row['day_date']] = $row;
    }
    
    $missing = [];
    foreach ($range as $date) {
        $dStr = $date->format('Y-m-d');
        if (!isset($existing[$dStr])) {
            $missing[] = $dStr;
        } else {
            // Even if record exists, check if channels_json is empty and legacy columns are all null
            $r = $existing[$dStr];
            $ch = json_decode($r['channels_json'] ?? '{}', true);
            $hasData = false;
            foreach ($ch as $chKey => $vals) {
                if (($vals['sales'] !== null && $vals['sales'] > 0) || ($vals['spend'] !== null && $vals['spend'] > 0)) {
                    $hasData = true;
                    break;
                }
            }
            // Check legacy column fallbacks
            if (!$hasData && ($r['meta_sales'] != null || $r['google_sales'] != null || $r['mp_sales'] != null || $r['ret_sales'] != null)) {
                $hasData = true;
            }
            if (!$hasData) {
                $missing[] = $dStr;
            }
        }
    }
    
    json_out(['missing' => $missing]);
}

// POST save missing day performance data
if ($method === 'POST' && $action === 'save_missing') {
    $brandId = bodyGet('brand_id', '');
    $missingData = bodyGet('missing_data', []);
    
    if (!$brandId || empty($missingData)) json_err('brand_id and missing_data array required');
    
    $brand = dbGet('SELECT * FROM brands WHERE id=?', [$brandId]);
    if (!$brand || !canAccessBrand($user, $brand['slug'])) json_err('Access denied', 403);
    $apiChannels = apiConnectedChannels($brand);
    
    foreach ($missingData as $entry) {
        $dateStr = $entry['date'] ?? '';
        $chInput = $entry['channels'] ?? [];
        if (!$dateStr) continue;
        
        $dateTime = new DateTime($dateStr);
        $yr = (int)$dateTime->format('Y');
        $mo = (int)$dateTime->format('m');
        $dayNum = (int)$dateTime->format('d');
        
        // Find or create budget month
        $month = dbGet('SELECT id, total_days FROM budget_months WHERE brand_id=? AND year=? AND month=?', [$brandId, $yr, $mo]);
        if (!$month) {
            $monthId = uuid4();
            $label = $dateTime->format('F Y');
            $totalDays = (int)$dateTime->format('t');
            dbRun('INSERT INTO budget_months (id,brand_id,label,year,month,total_days,revenue_target,overall_roas,channels,created_by) 
                   VALUES (?,?,?,?,?,?,?,?,?,?)',
                [$monthId, $brandId, $label, $yr, $mo, $totalDays, 0, 5, '{}', $user['name']]);
        } else {
            $monthId = $month['id'];
        }
        
        // Extract flat legacy column compatibility values
        $metaSales = isset($chInput['meta']['sales']) && $chInput['meta']['sales'] !== '' ? (float)$chInput['meta']['sales'] : null;
        $metaSpend = isset($chInput['meta']['spend']) && $chInput['meta']['spend'] !== '' ? (float)$chInput['meta']['spend'] : null;
        $googSales = isset($chInput['google']['sales']) && $chInput['google']['sales'] !== '' ? (float)$chInput['google']['sales'] : null;
        $googSpend = isset($chInput['google']['spend']) && $chInput['google']['spend'] !== '' ? (float)$chInput['google']['spend'] : null;
        
        // Clicks/Impressions/Conversions parameters
        $followersReal = null;
        $postsReal = null;
        
        // Update conversions dynamically
        foreach ($chInput as $cName => &$cData) {
            if (isset($cData['sales']) && $cData['sales'] !== '') $cData['sales'] = (float)$cData['sales'];
            else $cData['sales'] = null;
            
            if (isset($cData['spend']) && $cData['spend'] !== '') $cData['spend'] = (float)$cData['spend'];
            else $cData['spend'] = null;
            
            if (isset($cData['clicks']) && $cData['clicks'] !== '') $cData['clicks'] = (int)$cData['clicks'];
            else $cData['clicks'] = null;
            
            if (isset($cData['impressions']) && $cData['impressions'] !== '') $cData['impressions'] = (int)$cData['impressions'];
            else $cData['impressions'] = null;
            
            if (isset($cData['conversions']) && $cData['conversions'] !== '') $cData['conversions'] = (int)$cData['conversions'];
            else $cData['conversions'] = null;

            if (isset($cData['customers_acquired']) && $cData['customers_acquired'] !== '') $cData['customers_acquired'] = (int)$cData['customers_acquired'];
            else $cData['customers_acquired'] = null;

            if ($cName === 'followers' && isset($cData['count'])) $followersReal = (int)$cData['count'];
            if ($cName === 'posts' && isset($cData['count'])) $postsReal = (int)$cData['count'];
        }
        
        // Insert/Update budget day record. API channels keep their synced numbers.
        $existingDay = dbGet('SELECT id, channels_json FROM budget_days WHERE month_id=? AND day_number=?', [$monthId, $dayNum]);
        $merged = mergeTypedDayChannels($brand, is_array($chInput) ? $chInput : [], $existingDay['channels_json'] ?? null);
        $chJson = json_encode($merged);
        if (in_array('meta', $apiChannels, true)) { $metaSales = $merged['meta']['sales'] ?? null; $metaSpend = $merged['meta']['spend'] ?? null; }
        if (in_array('google', $apiChannels, true)) { $googSales = $merged['google']['sales'] ?? null; $googSpend = $merged['google']['spend'] ?? null; }
        if ($existingDay) {
            dbRun('UPDATE budget_days SET meta_sales=?,meta_spend=?,google_sales=?,google_spend=?,followers_real=?,posts_real=?,channels_json=?,day_date=?,entered_by=? WHERE id=?',
                [$metaSales, $metaSpend, $googSales, $googSpend, $followersReal, $postsReal, $chJson, $dateStr, $user['name'], $existingDay['id']]);
        } else {
            dbRun('INSERT INTO budget_days (id,month_id,brand_id,day_number,day_date,meta_sales,meta_spend,google_sales,google_spend,followers_real,posts_real,channels_json,entered_by) 
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [uuid4(), $monthId, $brandId, $dayNum, $dateStr, $metaSales, $metaSpend, $googSales, $googSpend, $followersReal, $postsReal, $chJson, $user['name']]);
        }
    }
    
    json_out(['ok' => true]);
}

// Helper to sum and compile performance statistics from a date range
function aggregateStats(string $brandId, string $start, string $end): array {
    $rows = dbAll('SELECT * FROM budget_days WHERE brand_id = ? AND day_date BETWEEN ? AND ? ORDER BY updated_at DESC', [$brandId, $start, $end]);

    // A brand can end up with two budget_months for the same month (created twice by hand), and
    // then the same date has a row in each. Count every date once — the most recently written row
    // wins — or every figure in the report comes out doubled.
    $seenDates = [];
    $rows = array_values(array_filter($rows, function ($r) use (&$seenDates) {
        if (isset($seenDates[$r['day_date']])) return false;
        return $seenDates[$r['day_date']] = true;
    }));

    $channels = [];
    $totals = ['spend' => 0.0, 'revenue' => 0.0, 'conversions' => 0, 'customers_acquired' => 0, 'clicks' => 0, 'impressions' => 0];

    foreach ($rows as $r) {
        $ch = json_decode($r['channels_json'] ?? '{}', true);

        // Include legacy fallbacks
        if (!isset($ch['meta']) && ($r['meta_sales'] !== null || $r['meta_spend'] !== null)) {
            $ch['meta'] = ['sales' => $r['meta_sales'], 'spend' => $r['meta_spend']];
        }
        if (!isset($ch['google']) && ($r['google_sales'] !== null || $r['google_spend'] !== null)) {
            $ch['google'] = ['sales' => $r['google_sales'], 'spend' => $r['google_spend']];
        }

        foreach ($ch as $chName => $data) {
            if ($chName === 'followers' || $chName === 'posts') continue;

            if (!isset($channels[$chName])) {
                $channels[$chName] = ['spend' => 0.0, 'revenue' => 0.0, 'conversions' => 0, 'customers_acquired' => 0, 'clicks' => 0, 'impressions' => 0];
            }

            $sp    = isset($data['spend']) ? (float)$data['spend'] : 0.0;
            $rev   = isset($data['sales']) ? (float)$data['sales'] : 0.0;
            $conv  = isset($data['conversions']) ? (int)$data['conversions'] : 0;
            $cust  = isset($data['customers_acquired']) ? (int)$data['customers_acquired'] : 0;
            $clk   = isset($data['clicks']) ? (int)$data['clicks'] : 0;
            // sync.php stores Meta / Google impressions under 'sessions'
            $imp   = (int)($data['impressions'] ?? $data['sessions'] ?? 0);

            $channels[$chName]['spend']              += $sp;
            $channels[$chName]['revenue']             += $rev;
            $channels[$chName]['conversions']         += $conv;
            $channels[$chName]['customers_acquired']  += $cust;
            $channels[$chName]['clicks']              += $clk;
            $channels[$chName]['impressions']         += $imp;
            // Shopify gross sales, kept beside total sales. One day without it makes the sum unknown.
            if ($chName === 'shopify') {
                $g = $data['gross'] ?? null;
                $sum = array_key_exists('gross', $channels[$chName]) ? $channels[$chName]['gross'] : 0.0;
                $channels[$chName]['gross'] = ($g === null || $sum === null) ? null : $sum + (float)$g;
            }

            $totals['spend']             += $sp;
            $totals['revenue']            += $rev;
            $totals['conversions']        += $conv;
            $totals['customers_acquired'] += $cust;
            $totals['clicks']             += $clk;
            $totals['impressions']        += $imp;
        }
    }

    // Add derived rates
    foreach ($channels as $chName => &$cMetrics) {
        $cMetrics['roas'] = $cMetrics['spend'] > 0 ? round($cMetrics['revenue'] / $cMetrics['spend'], 2) : 0.0;
        // CPA = cost per customer acquired; fall back to cost per order if no customers_acquired data
        $cpaDenominator = $cMetrics['customers_acquired'] > 0 ? $cMetrics['customers_acquired'] : $cMetrics['conversions'];
        $cMetrics['cpa'] = $cpaDenominator > 0 ? round($cMetrics['spend'] / $cpaDenominator, 2) : 0.0;
        $cMetrics['ctr'] = $cMetrics['impressions'] > 0 ? round(($cMetrics['clicks'] / $cMetrics['impressions']) * 100, 2) : 0.0;
    }

    $totals['roas'] = $totals['spend'] > 0 ? round($totals['revenue'] / $totals['spend'], 2) : 0.0;
    $cpaDenomTotal  = $totals['customers_acquired'] > 0 ? $totals['customers_acquired'] : $totals['conversions'];
    $totals['cpa']  = $cpaDenomTotal > 0 ? round($totals['spend'] / $cpaDenomTotal, 2) : 0.0;
    $totals['aov']  = $totals['conversions'] > 0 ? round($totals['revenue'] / $totals['conversions'], 2) : 0.0;
    $totals['ctr']  = $totals['impressions'] > 0 ? round(($totals['clicks'] / $totals['impressions']) * 100, 2) : 0.0;
    
    return [
        'channels' => $channels,
        'totals' => $totals,
        'days_count' => count($rows)
    ];
}

/**
 * Weekly and monthly reports show Shopify gross sales, so returns of older orders don't pull a good
 * period down. Swaps it in as the store's revenue for both periods, or for neither when either has a
 * day without it: gross in one against total sales in the other would be a false comparison.
 * Returns true when gross sales is used.
 */
function useGrossStoreSales(array &$cur, array &$prev): bool {
    $ok = isset($cur['shopify']['gross']) && (!isset($prev['shopify']) || isset($prev['shopify']['gross']));
    foreach ([&$cur, &$prev] as &$side) {
        if (!isset($side['shopify'])) continue;
        if ($ok) $side['shopify']['revenue'] = round($side['shopify']['gross'], 2);
        unset($side['shopify']['gross']);
    }
    return $ok;
}

// Channels that are not ad accounts. Shopify and the marketplace are storefront totals that already
// include the sales Meta / Google drove; email, WhatsApp, SMS and push are owned media; offline
// stores and influencer work are entered through the monthly form and shown on their own.
const NON_AD_CHANNELS = ['shopify', 'marketplace', 'email_marketing', 'email', 'whatsapp', 'push', 'retention', 'sms', 'offline', 'influencer'];

// The channels a brand's numbers come from an API for. For these the monthly deck takes the
// synced figures and ignores anything typed in, so a mistyped number can't reach a client deck.
// apiConnectedChannels() lives in config.php, shared with the budget grid.

/** Channels of a saved report whose numbers came from the APIs and must not be typed over:
 *  what the report recorded at creation, or, for reports made before that was recorded, the
 *  brand's connected channels. */
function lockedApiChannels(array $reportData, array $brand): array {
    if (is_array($reportData['data_sources'] ?? null)) {
        return array_keys(array_filter($reportData['data_sources'], fn($s) => $s === 'api'));
    }
    return apiConnectedChannels($brand);
}

// One month's synced totals for the API channels, in the shape statsFromManualChannels() reads,
// plus Shopify's own distinct-customer count. Also says how many days of the range have synced
// data, so a deck built before the pull finished can say so.
function apiChannelTotals(array $brand, array $apiChannels, string $start, string $end): array {
    $stats = aggregateStats($brand['id'], $start, $end);
    $out = [];
    foreach ($apiChannels as $ch) {
        if (!isset($stats['channels'][$ch])) continue;
        $m = $stats['channels'][$ch];
        $out[$ch] = [
            'spend' => $m['spend'], 'revenue' => $m['revenue'], 'conversions' => $m['conversions'],
            'customers_acquired' => $m['customers_acquired'], 'clicks' => $m['clicks'], 'impressions' => $m['impressions'],
        ];
    }
    if (isset($out['shopify'])) {
        $creds = brandShopifyCreds($brand['id']);
        $c = $creds ? shopifyCustomersFromQL($creds['sub'], $creds['token'], $start, $end) : null;
        if ($c === null) {
            $row = dbGet('SELECT COUNT(DISTINCT shopify_customer_id) c FROM shopify_customer_orders WHERE brand_id=? AND order_date BETWEEN ? AND ?', [$brand['id'], $start, $end]);
            $c = (int)($row['c'] ?? 0);
        }
        $out['shopify']['customers'] = $c;
        $out['shopify']['gross'] = $stats['channels']['shopify']['gross'] ?? null;
        // New people who entered details at checkout but didn't buy (null if Shopify refused).
        $out['shopify']['abandoned_new'] = $creds ? shopifyNewAbandoned($creds['sub'], $creds['token'], $start, $end) : null;
    }
    $days = (int)((strtotime($end) - strtotime($start)) / 86400) + 1;
    return ['channels' => $out, 'days_synced' => $stats['days_count'], 'days' => $days];
}

// The numbers the team sent through the monthly form (api/manual-input.php) for a brand and
// month, mapped onto the owned_media shape the deck reads. [] when nothing was submitted.
function manualFormFor(string $brandId, string $month): array {
    try {
        $row = dbGet('SELECT data_json, submitted_name, submitted_at FROM report_manual_inputs WHERE brand_id=? AND period_month=? AND submitted_at IS NOT NULL', [$brandId, $month]);
    } catch (Throwable $e) { return []; }
    if (!$row) return [];
    $d = json_decode($row['data_json'] ?? '{}', true) ?: [];
    $n = fn($a, $k) => (float)($a[$k] ?? 0);
    $om = [];
    foreach (['email', 'whatsapp', 'sms', 'push'] as $k) {
        if (!empty($d[$k]) && is_array($d[$k])) $om[$k] = array_map('floatval', array_filter($d[$k], 'is_numeric'));
    }
    $mps = array_values(array_filter($d['marketplaces'] ?? [], fn($m) => is_array($m) && trim((string)($m['name'] ?? '')) !== ''));
    if ($mps) {
        $om['marketplaces'] = array_map(fn($m) => ['name' => mb_substr(trim((string)$m['name']), 0, 40), 'orders' => $n($m, 'orders'), 'revenue' => $n($m, 'revenue'), 'spend' => $n($m, 'spend')], $mps);
        $om['marketplace'] = ['orders' => array_sum(array_column($om['marketplaces'], 'orders')), 'revenue' => array_sum(array_column($om['marketplaces'], 'revenue')), 'spend' => array_sum(array_column($om['marketplaces'], 'spend'))];
    }
    foreach (['offline', 'influencer'] as $k) {
        if (!empty($d[$k]) && is_array($d[$k])) $om[$k] = array_map('floatval', array_filter($d[$k], 'is_numeric'));
    }
    $om['work_notes'] = array_values(array_filter(array_map(fn($s) => mb_substr(trim((string)$s), 0, 200), (array)($d['work_notes'] ?? [])), fn($s) => $s !== ''));
    $om['next_month_focus'] = mb_substr(trim((string)($d['next_month_focus'] ?? '')), 0, 600);
    $om['_submitted'] = ['by' => $row['submitted_name'], 'at' => $row['submitted_at']];
    return $om;
}

// owned_media from the form → channel rows, so they show in the channel table and their own slide.
function ownedMediaChannels(array $om): array {
    $ch = [];
    $row = fn($a, $orders = 'orders') => ['spend' => (float)($a['spend'] ?? 0), 'revenue' => (float)($a['revenue'] ?? 0), 'conversions' => (int)($a[$orders] ?? 0)];
    if (!empty($om['email'])) $ch['email_marketing'] = $row($om['email']) + ['sessions' => (int)($om['email']['sent'] ?? 0)];
    if (!empty($om['whatsapp'])) $ch['whatsapp'] = $row($om['whatsapp']) + ['sessions' => (int)($om['whatsapp']['sent'] ?? 0)];
    if (!empty($om['sms'])) $ch['sms'] = $row($om['sms']) + ['sessions' => (int)($om['sms']['sent'] ?? 0)];
    if (!empty($om['marketplace'])) $ch['marketplace'] = $row($om['marketplace']);
    if (!empty($om['offline'])) $ch['offline'] = $row($om['offline']);
    if (!empty($om['influencer'])) $ch['influencer'] = $row($om['influencer']);
    foreach ($ch as $k => $m) {
        if ($m['spend'] == 0 && $m['revenue'] == 0 && $m['conversions'] == 0 && empty($m['sessions'])) { unset($ch[$k]); continue; }
        $ch[$k]['roas'] = $m['spend'] > 0 ? round($m['revenue'] / $m['spend'], 2) : 0.0;
        $ch[$k]['cpa'] = $m['conversions'] > 0 ? round($m['spend'] / $m['conversions'], 2) : 0.0;
    }
    return $ch;
}

// The report headline (Spend, Revenue, Orders, ROAS, CPA, AOV): the ad accounts added together —
// Meta + Google, or Meta alone when Google Ads isn't connected (it then has no rows), plus any
// other ad channel typed into the weekly builder. ROAS / CPA / AOV are worked out from those sums.
function headlineFromStats(array $stats): array {
    $h = ['spend' => 0.0, 'revenue' => 0.0, 'conversions' => 0, 'customers_acquired' => 0, 'clicks' => 0, 'impressions' => 0];
    $counted = [];
    foreach (($stats['channels'] ?? []) as $name => $m) {
        if (in_array($name, NON_AD_CHANNELS, true)) continue;
        $h['spend']              += (float)($m['spend'] ?? 0);
        $h['revenue']            += (float)($m['revenue'] ?? $m['sales'] ?? 0);
        $h['conversions']        += (int)($m['conversions'] ?? 0);
        $h['customers_acquired'] += (int)($m['customers_acquired'] ?? 0);
        $h['clicks']             += (int)($m['clicks'] ?? 0);
        $h['impressions']        += (int)($m['impressions'] ?? 0);
        $counted[] = $name;
    }
    $h['spend'] = round($h['spend'], 2);
    $h['revenue'] = round($h['revenue'], 2);
    $cpaDen = $h['customers_acquired'] > 0 ? $h['customers_acquired'] : $h['conversions'];
    $h['roas'] = $h['spend'] > 0 ? round($h['revenue'] / $h['spend'], 2) : 0.0;
    $h['cpa']  = $cpaDen > 0 ? round($h['spend'] / $cpaDen, 2) : 0.0;
    $h['aov']  = $h['conversions'] > 0 ? round($h['revenue'] / $h['conversions'], 2) : 0.0;
    $h['ctr']  = $h['impressions'] > 0 ? round($h['clicks'] / $h['impressions'] * 100, 2) : 0.0;
    $h['channels_counted'] = $counted;
    return $h;
}

// The monthly deck's combined picture: Shopify's store totals next to what the ad accounts spent,
// so the client sees one set of numbers instead of three dashboards to reconcile. Blended ROAS is
// every store sale over total ad spend; ad-attributed revenue is each platform's own claim and
// overlaps with the store sales. Mirrors monthlySummaryOf() in assets/app.js.
function summaryFromStats(array $stats): array {
    $shop = $stats['channels']['shopify'] ?? [];
    $h = headlineFromStats($stats);
    $sales = round((float)($shop['revenue'] ?? $shop['sales'] ?? 0), 2);
    $orders = (int)($shop['conversions'] ?? 0);
    // 4 places so MoM % worked from these matches the deck, which uses the unrounded figures.
    $div = fn($a, $b) => $b > 0 ? round($a / $b, 4) : null;
    return [
        'store_sales'    => $sales,
        'orders'         => $orders,
        'customers'      => (int)($shop['customers'] ?? 0),
        'new_customers'  => (int)($shop['customers_acquired'] ?? 0),
        'aov'            => $div($sales, $orders),
        'ad_spend'       => $h['spend'],
        'ad_revenue'     => $h['revenue'],
        'ad_roas'        => $div($h['revenue'], $h['spend']),
        'blended_roas'   => $sales > 0 ? $div($sales, $h['spend']) : null,
        'cost_per_order' => $div($h['spend'], $orders),
    ];
}

// One line per channel for the AI prompts: each platform's own numbers.
function channelSummaryLines(array $channels): array {
    $out = [];
    foreach ($channels as $cName => $metrics) {
        $out[] = "- " . ucfirst(str_replace('_', ' ', $cName)) . ": Spend ₹" . number_format($metrics['spend'] ?? 0) . ", Revenue ₹" . number_format($metrics['revenue'] ?? 0) . ", ROAS " . ($metrics['roas'] ?? 0) . "x, Orders " . ($metrics['conversions'] ?? 0) . ", CPA ₹" . ($metrics['cpa'] ?? 0);
    }
    return $out;
}

// Indian digit grouping for rupee amounts: 385000 -> "3,85,000".
function inrGroup(float $v): string {
    $n = (string)(int)round(abs($v));
    if (strlen($n) > 3) {
        $rest = preg_replace('/(\d)(?=(\d\d)+$)/', '$1,', substr($n, 0, -3));
        $n = $rest . ',' . substr($n, -3);
    }
    return ($v < 0 ? '-' : '') . $n;
}

// Bullet text stored in reports.highlights / next_steps: "• one<br>• two". Plain text per line;
// the client page escapes it when rendering.
function bulletsToStored(array $items): string {
    $out = [];
    foreach ($items as $it) {
        $t = trim(preg_replace('/\s+/', ' ', strip_tags((string)$it)));
        $t = preg_replace('/^[•\-\*]\s*/u', '', $t);
        if ($t !== '') $out[] = '• ' . $t;
    }
    return implode('<br>', $out);
}

// The weekly report's highlights / things to watch / next steps. Every brand sells through its
// own website (Shopify, or rarely a custom site typed in by hand), so the write-up starts from
// website sales and explains them through the ad channels. The AI gets exact figures for this
// week and last week and must cite them; if the call fails, short number-based lines are built
// from the same figures so the boxes are never empty or generic.
// Returns ['highlights' => string, 'blockers' => string, 'next_steps' => string, 'error' => ?string].
function weeklyNarrative(string $brandName, array $reportData): array {
    $cur   = $reportData['channels'] ?? [];
    $prev  = $reportData['prev_period']['channels'] ?? [];
    $h     = $reportData['headline'] ?? [];
    $ph    = $reportData['prev_period']['headline'] ?? [];
    $custom = ($reportData['website_source'] ?? 'shopify') === 'custom';
    $siteName = $custom ? 'website' : 'website (Shopify)';

    $num = fn($a, $k) => (float)($a[$k] ?? 0);
    $pct = fn($c, $p) => $p > 0 ? round(($c - $p) / $p * 100, 1) : null;
    $chg = function ($c, $p) use ($pct) {
        $v = $pct($c, $p);
        return $v === null ? 'no previous week' : (($v > 0 ? '+' : '') . $v . '% vs last week');
    };
    $inr = fn($v) => '₹' . inrGroup((float)$v);

    $site  = $cur['shopify'] ?? [];
    $psite = $prev['shopify'] ?? [];
    $sRev = $num($site, 'revenue');  $psRev = $num($psite, 'revenue');
    $sOrd = $num($site, 'conversions'); $psOrd = $num($psite, 'conversions');
    $sCus = $num($site, 'customers'); $psCus = $num($psite, 'customers');
    $sSes = $num($site, 'impressions'); $psSes = $num($psite, 'impressions');
    $adSp = (float)($h['spend'] ?? 0);  $padSp = (float)($ph['spend'] ?? 0);
    $adRv = (float)($h['revenue'] ?? 0); $padRv = (float)($ph['revenue'] ?? 0);
    $mer  = $adSp > 0 ? round($sRev / $adSp, 2) : 0;
    $pmer = $padSp > 0 ? round($psRev / $padSp, 2) : 0;

    $facts = "Brand: {$brandName}\nWeek: {$reportData['period_start']} to {$reportData['period_end']} (previous week: "
        . ($reportData['prev_period']['start'] ?? '?') . " to " . ($reportData['prev_period']['end'] ?? '?') . ")\n\n";
    $facts .= "WEBSITE SALES — all sales on the {$siteName}, ads included:\n";
    if (($reportData['sales_basis'] ?? '') === 'gross') $facts .= "(Website sales are Shopify gross sales: before discounts, returns, shipping and tax. Average order value and overall ROAS use the same figure. Never call them net sales or money received.)\n";
    $facts .= "- Website sales: {$inr($sRev)} (last week {$inr($psRev)}, {$chg($sRev, $psRev)})\n";
    $facts .= "- Website orders: " . number_format($sOrd) . " (last week " . number_format($psOrd) . ", {$chg($sOrd, $psOrd)})\n";
    if ($sOrd > 0) $facts .= "- Average order value: {$inr($sRev / $sOrd)}" . ($psOrd > 0 ? " (last week {$inr($psRev / $psOrd)})" : '') . "\n";
    if ($sCus > 0) $facts .= "- Customers: " . number_format($sCus) . " ({$chg($sCus, $psCus)})\n";
    if ($sSes > 0) $facts .= "- Sessions: " . number_format($sSes) . " ({$chg($sSes, $psSes)})" . ($sOrd > 0 ? ", conversion rate " . round($sOrd / $sSes * 100, 2) . "%" : '') . "\n";
    $facts .= "- Overall ROAS (website sales / total ad spend): {$mer}x (last week {$pmer}x)\n\n";
    $facts .= "ADS — total across " . (implode(' + ', array_map('ucfirst', $h['channels_counted'] ?? [])) ?: 'no ad channels') . ":\n";
    $facts .= "- Ad spend: {$inr($adSp)} (last week {$inr($padSp)}, {$chg($adSp, $padSp)})\n";
    $facts .= "- Revenue the ad platforms report: {$inr($adRv)} ({$chg($adRv, $padRv)}); this is already inside website sales, never add them\n";
    if ($sRev > 0) $facts .= "- Share of website sales the ads claim: " . round($adRv / $sRev * 100) . "%\n";
    $facts .= "\nPER AD CHANNEL:\n";

    $adChannels = [];
    foreach (($h['channels_counted'] ?? []) as $name) {
        $c = $cur[$name] ?? []; $p = $prev[$name] ?? [];
        $sp = $num($c, 'spend'); $rv = $num($c, 'revenue'); $or = $num($c, 'conversions');
        $psp = $num($p, 'spend'); $prv = $num($p, 'revenue'); $por = $num($p, 'conversions');
        $roas = $sp > 0 ? round($rv / $sp, 2) : 0; $proas = $psp > 0 ? round($prv / $psp, 2) : 0;
        $adChannels[$name] = ['spend' => $sp, 'roas' => $roas, 'proas' => $proas];
        $line = "- " . ucfirst($name) . ": spend {$inr($sp)} ({$chg($sp, $psp)}), revenue {$inr($rv)} ({$chg($rv, $prv)}), ROAS {$roas}x (last week {$proas}x), orders " . number_format($or) . " ({$chg($or, $por)})";
        if ($or > 0) $line .= ", cost per order {$inr($sp / $or)}" . ($por > 0 ? " (last week {$inr($psp / $por)})" : '');
        $clk = $num($c, 'clicks'); $imp = $num($c, 'impressions');
        if ($imp > 0 && $clk > 0) $line .= ", CTR " . round($clk / $imp * 100, 2) . "%";
        $facts .= $line . "\n";
    }

    $system = "You write the summary of a weekly performance report that a digital marketing agency sends to its client, an online brand that sells on its own website. "
        . "Write in plain, confident English a business owner understands. Rules: "
        . "1) Every point must cite at least one exact figure from the data (₹ amounts, %, ROAS) and say what it means for the business. "
        . "2) Start from website sales, then explain them through the ad channels. "
        . "3) Never add ad-platform revenue to website sales; ads revenue is part of website sales. "
        . "4) No generic advice. Each next step names a channel or the website, a concrete action, and an amount, % or target where sensible. "
        . "5) Keep each point to one sentence of at most 25 words. No headings, no emoji, no markdown. "
        . "6) Do not invent figures, campaigns or creatives that are not in the data. If there is no previous week, describe this week only. "
        . "7) Be honest. If website sales or ROAS fell, the first highlight states the drop plainly with its figure, followed by anything that genuinely improved; "
        . "never present a decline as good news. Next steps must address the biggest drop first, and never suggest raising spend on a channel whose ROAS fell. "
        . "Respond ONLY with JSON: {\"highlights\": [3 strings: the week's key results, good or bad], \"next_steps\": [3 strings: actions for next week]}.";

    try {
        $ai = callJSON($system, $facts, 900);
        $hl = is_array($ai['highlights'] ?? null) ? $ai['highlights'] : [];
        $ns = is_array($ai['next_steps'] ?? null) ? $ai['next_steps'] : [];
        if (!$hl || !$ns) throw new Exception('The AI summary came back empty.');
        return ['highlights' => bulletsToStored(array_slice($hl, 0, 4)), 'blockers' => '',
                'next_steps' => bulletsToStored(array_slice($ns, 0, 4)), 'error' => null];
    } catch (Throwable $e) {
        // Number-based fallback so the client never sees an empty or generic box.
        // Honest in a bad week: a drop is stated plainly, and spend is never scaled on a falling ROAS.
        $hl = []; $ns = [];
        if ($sRev <= 0) {
            $hl[] = "No website sales were recorded for this week.";
            $ns[] = "Check that the website and its sales tracking are working, then re-run this report.";
        } else {
            $hl[] = "Website sales were " . $inr($sRev) . ($psRev > 0 ? " (" . $chg($sRev, $psRev) . ")" : '') . " from " . number_format($sOrd) . " orders.";
        }
        if ($adSp > 0 && $sRev > 0) $hl[] = "Every ₹1 spent on ads returned ₹{$mer} in website sales" . ($pmer > 0 ? " (last week ₹{$pmer})." : '.');

        $best = null; $worst = null; $dead = [];
        foreach ($adChannels as $name => $m) {
            if ($m['spend'] <= 0) continue;
            if ($m['roas'] <= 0) { $dead[] = $name; continue; }   // spent but no sales reported
            if ($best === null || $m['roas'] > $adChannels[$best]['roas']) $best = $name;
            if ($worst === null || $m['roas'] < $adChannels[$worst]['roas']) $worst = $name;
        }
        if ($best) {
            $b = $adChannels[$best];
            $hl[] = ucfirst($best) . " returned {$b['roas']}x ROAS" . ($b['proas'] > 0 ? " (last week {$b['proas']}x)." : '.');
        }
        foreach ($dead as $name) {
            $hl[] = ucfirst($name) . " spent " . $inr($adChannels[$name]['spend']) . " but reported no sales this week.";
        }

        $siteMove = $pct($sRev, $psRev);
        if ($sRev > 0 && $siteMove !== null && $siteMove <= -10) {
            $ns[] = "Find the cause of the " . abs($siteMove) . "% drop in website sales: check stock, prices, offers and checkout first.";
        }
        foreach ($dead as $name) {
            $ns[] = "Pause or rework " . ucfirst($name) . " campaigns: " . $inr($adChannels[$name]['spend']) . " spent with no reported sales.";
        }
        if ($best) {
            $b = $adChannels[$best];
            if ($b['proas'] > 0 && $b['roas'] < $b['proas']) {
                $ns[] = "Hold " . ucfirst($best) . " spend until ROAS recovers from {$b['roas']}x towards last week's {$b['proas']}x; refresh the weakest ads.";
            } elseif ($siteMove === null || $siteMove > -10) {
                $ns[] = "Raise " . ucfirst($best) . " spend by 10% while its ROAS stays above " . max(1, round($b['roas'] * 0.85, 1)) . "x.";
            }
        }
        if ($worst && $worst !== $best && $adChannels[$worst]['roas'] < $adChannels[$best]['roas'] * 0.7) {
            $ns[] = "Review " . ucfirst($worst) . " campaigns: ROAS is {$adChannels[$worst]['roas']}x against {$adChannels[$best]['roas']}x on " . ucfirst($best) . ".";
        }
        if ($sOrd > 0 && count($ns) < 3) $ns[] = "Lift average order value above " . $inr(ceil($sRev / $sOrd / 50) * 50 + 50) . " with a bundle or free-shipping threshold.";
        $hl = array_slice($hl, 0, 4); $ns = array_slice($ns, 0, 4);
        return ['highlights' => bulletsToStored($hl), 'blockers' => '', 'next_steps' => bulletsToStored($ns), 'error' => $e->getMessage()];
    }
}

// The monthly deck's written analysis, from a finished report_data: an executive summary, a
// per-metric "why" for the MoM table, per-product drivers, funnel diagnostics, 4 inference cards,
// 4 recommendation cards, and AI-drafted "Executed Initiatives" / "Strategy Deep-Dive" copy
// (drafted from the metrics available, not a record of what was executed). Used when a report is
// created and again when its numbers are edited in the deck.
// Returns ['ai' => deck copy, 'highlights' => highlights/blockers/next_steps, 'error' => ?string].
function monthlyNarrative(string $brandName, string $startDate, string $endDate, array $reportData): array {
    $aiHighlights = ['highlights' => '', 'blockers' => '', 'next_steps' => ''];
    $aiError = null;
    $aiMonthly = [
        'executive_summary' => '', 'mom_reasons' => new stdClass(), 'product_drivers' => new stdClass(),
        'funnel_diagnostics' => '', 'inferences' => [], 'recommendations' => [],
        'initiatives' => [], 'strategy_deep_dive' => new stdClass()
    ];
    $summary = $reportData['summary'] ?? [];
    $prevSummary = $reportData['prev_period']['summary'] ?? [];
    $headline = $reportData['headline'] ?? ['channels_counted' => []];
    $channelSummaryLines = channelSummaryLines($reportData['channels'] ?? []);
    $pctChange = fn($curr, $prev) => $prev > 0 ? round((($curr - $prev) / $prev) * 100, 1) : null;

    try {
        $systemMsg = "You are the senior performance marketing lead at Digifyce, writing the monthly report your agency sends a client brand. Analyze the supplied data and produce grounded, specific narratives — reference the actual numbers given, never invent figures, events or work not present in the input. Write in plain, professional business English: no emojis, no symbols used as decoration, no exclamation marks, no hype. Lead with the combined results (store sales, total ad spend, blended ROAS) rather than any single platform.\n\n"
            . "Tone: progressive and constructive, the voice of a partner who owns the results. Open with what moved forward this month (there is almost always something: a channel, a product, efficiency, new customers, groundwork laid). State any decline plainly and only once, with the most likely reason the data supports, and pair it in the same sentence or the next with the action already taken or planned. Prefer neutral words such as 'below last month', 'softer', 'an area we are working on' over 'poor', 'disappointing', 'failed' or 'worst'. Do not hide or minimise a decline, do not call a decline growth, and do not overpraise: one honest, forward-looking framing is enough. The client should finish reading with a clear sense of momentum and of the work the team put in.\n\n"
            . "Numbers: write rupees in Indian grouping exactly as given (₹18,40,000, never ₹1,840,000). When store sales fell, the executive summary states the percentage fall once, in neutral words, next to the action taken. An initiative's result must be a figure that belongs to that piece of work (its channel, its orders, its ads); never credit one initiative with the whole store's growth, and write 'alongside' rather than 'drove' when the link is not measured.\n\n"
            . "Effort: when a work log (changes made in the ad accounts) or team notes are given, use them. The initiatives must be drawn only from that logged work and those notes, naming real counts (for example campaigns launched, creatives tested, budget changes). If neither is given, return an empty initiatives array and an empty strategy_deep_dive object rather than inventing activity.\n\n"
            . "Respond ONLY with a raw JSON object matching this exact schema (no markdown fences, no surrounding text): "
            . '{"executive_summary": "2-3 sentence paragraph summarizing the month, referencing the real store sales, total ad spend and blended ROAS figures", '
            . '"mom_reasons": {"store_sales": "one sentence on why total store sales changed", "orders": "...", "customers": "...", "aov": "...", "ad_spend": "...", "blended_roas": "...", "cost_per_order": "..."}, '
            . '"product_drivers": {"<exact product name as given>": "one sentence on why this product performed well", "...": "..."}, '
            . '"funnel_diagnostics": "1-2 sentences on funnel drop-off causes, or note that funnel event tracking is not connected if no funnel data was given", '
            . '"inferences": [{"title": "short bolded-style claim", "detail": "one sentence explanation"}, ... exactly 4 items], '
            . '"recommendations": [{"title": "short action title", "detail": "one sentence with a quantified target for next month"}, ... exactly 4 items], '
            . '"initiatives": [{"name": "initiative name", "goal": "one sentence", "execution": "one sentence naming the logged work (counts from the work log or the team notes)", "result": "one sentence with a real number from the data"}, ... up to 3 items, only from the work log and team notes; [] when neither is given], '
            . '"strategy_deep_dive": {"initiative_name": "same as one of the 3 initiatives above", "hypothesis": "one sentence", "creative_deployment": "one sentence", "broadcast_execution": "one sentence", "outcome": "one sentence with a real number"}, '
            . '"highlights": "HTML bullet points (<br> separated) of what went well", "blockers": "HTML bullet points of concerns", "next_steps": "HTML bullet points of next actions"}';

        $userMsg = "Brand: {$brandName}\n";
        $userMsg .= "Period: {$startDate} to {$endDate}\n\n";
        $adNames = implode(' + ', array_map('ucfirst', $headline['channels_counted'])) ?: 'none';
        $userMsg .= "Combined results (Shopify store totals with the {$adNames} ad spend), this month vs last month:\n";
        $line = function ($label, $key, $fmt) use ($summary, $prevSummary, $pctChange) {
            $c = $summary[$key]; $p = $prevSummary[$key];
            $mom = ($c !== null && $p !== null) ? $pctChange($c, $p) : null;
            return "- {$label}: " . ($c === null ? 'n/a' : $fmt($c)) . " (last month " . ($p === null ? 'n/a' : $fmt($p)) . ", MoM " . ($mom === null ? 'n/a' : $mom . '%') . ")\n";
        };
        $inr = fn($v) => '₹' . inrGroup((float)$v);
        $times = fn($v) => round($v, 2) . 'x';
        $gross = ($reportData['sales_basis'] ?? '') === 'gross';
        if ($gross) $userMsg .= "(Store sales are Shopify gross sales: before discounts, returns, shipping and tax. Average order value and blended ROAS use the same figure. Never call them net sales or money received.)\n";
        $userMsg .= $line($gross ? 'Gross store sales (Shopify)' : 'Total store sales (Shopify)', 'store_sales', $inr)
            . $line('Orders', 'orders', 'number_format')
            . $line('Customers who ordered', 'customers', 'number_format')
            . $line('New customers', 'new_customers', 'number_format')
            . $line('Average order value', 'aov', $inr)
            . $line('Total ad spend', 'ad_spend', $inr)
            . $line('Blended ROAS (store sales / ad spend)', 'blended_roas', $times)
            . $line('Ad spend per order', 'cost_per_order', $inr)
            . $line('Ad-attributed revenue (platform-reported, overlaps with store sales)', 'ad_revenue', $inr)
            . $line('Ad-attributed ROAS', 'ad_roas', $times) . "\n";
        $userMsg .= "Per-channel metrics (each platform's own numbers; for diagnosing which channel drove the moves, not for totalling):\n" . implode("\n", $channelSummaryLines) . "\n\n";

        if (!empty($reportData['shopify_products'])) {
            $userMsg .= "Top Products (name / revenue share / primary shipping region):\n";
            foreach ($reportData['shopify_products'] as $p) {
                $userMsg .= "- {$p['name']}: {$p['revenue_share']}% of product revenue, primary region {$p['primary_region']}\n";
            }
            $userMsg .= "\n";
        }

        if (!empty($reportData['shopify_funnel']['sessions'])) {
            $f = $reportData['shopify_funnel'];
            $userMsg .= "Store funnel (Shopify, sessions reaching each step): Sessions {$f['sessions']}, Added to cart {$f['cart']}, Reached checkout {$f['checkout']}, Completed checkout {$f['purchase']}.\n\n";
        } elseif (!empty($reportData['ga4_funnel']) && !empty($reportData['ga4_funnel']['session_start'])) {
            $f = $reportData['ga4_funnel'];
            $unit = ($f['basis'] ?? '') === 'sessions' ? 'sessions reaching each step' : 'event counts';
            $userMsg .= "Conversion Funnel (GA4, {$unit}): Sessions {$f['session_start']}, Product views " . ($f['view_item'] ?? 'n/a') . ", Add to cart {$f['add_to_cart']}, Checkout started {$f['begin_checkout']}, Purchases " . ($f['purchase'] ?? 'n/a') . ".";
            if (($f['begin_checkout'] ?? 0) > ($f['add_to_cart'] ?? 0)) {
                $userMsg .= " More sessions started checkout than added to cart, so many shoppers skip the cart (e.g. Buy Now); do not describe cart-to-checkout as a drop-off.";
            }
            $userMsg .= "\n\n";
        } else {
            $userMsg .= "Conversion Funnel: GA4 ecommerce event tracking not connected — no funnel data available.\n\n";
        }

        if (!empty($reportData['meta_ad_audit']) && is_array($reportData['meta_ad_audit'])) {
            $ma = $reportData['meta_ad_audit'];
            $userMsg .= "Meta Ads Audit: " . ($ma['angles_tested'] ?? 0) . " creatives tested, winning placement " . ($ma['winning_placement'] ?? '—') . " at " . ($ma['winning_placement_roas'] ?? 0) . "x ROAS, winning creative \"" . ($ma['winning_angle'] ?? '—') . "\"\n\n";
        }

        if (!empty($reportData['google_ad_audit']) && is_array($reportData['google_ad_audit'])) {
            $ga = $reportData['google_ad_audit'];
            $userMsg .= "Google Ads Audit: winning network " . ($ga['winning_network'] ?? '—') . " at " . ($ga['winning_network_roas'] ?? 0) . "x ROAS\n\n";
        }

        if (!empty($reportData['cohort_matrix'])) {
            $latestCohort = end($reportData['cohort_matrix']);
            $userMsg .= "Most recent acquisition cohort ({$latestCohort['cohort_month']}): {$latestCohort['cohort_size']} customers, Month 1 repeat rate " . ($latestCohort['months'][1] ?? 'N/A') . "%\n\n";
        }

        if (!empty($reportData['owned_media'])) {
            $om = $reportData['owned_media'];
            $userMsg .= "Owned and other channels (entered by the team through the monthly form):\n";
            if (!empty($om['email'])) $userMsg .= "- Email: Revenue ₹" . inrGroup((float)$om['email']['revenue'] ?? 0) . ", Orders " . ($om['email']['orders'] ?? 0) . ", Open Rate " . ($om['email']['open_rate'] ?? 0) . "%\n";
            if (!empty($om['whatsapp'])) $userMsg .= "- WhatsApp: Revenue ₹" . inrGroup((float)$om['whatsapp']['revenue'] ?? 0) . ", Orders " . ($om['whatsapp']['orders'] ?? 0) . "\n";
            if (!empty($om['sms'])) $userMsg .= "- SMS: Revenue ₹" . inrGroup((float)$om['sms']['revenue'] ?? 0) . ", Orders " . ($om['sms']['orders'] ?? 0) . "\n";
            if (!empty($om['push'])) $userMsg .= "- Push Notifications: Revenue ₹" . inrGroup((float)$om['push']['revenue'] ?? 0) . ", Open Rate " . ($om['push']['open_rate'] ?? 0) . "%\n";
            foreach ($om['marketplaces'] ?? [] as $mp) $userMsg .= "- Marketplace {$mp['name']}: Revenue ₹" . inrGroup((float)$mp['revenue']) . ", Orders " . (int)$mp['orders'] . ", Ad spend ₹" . inrGroup((float)$mp['spend']) . "\n";
            if (!empty($om['offline'])) $userMsg .= "- Offline stores: Revenue ₹" . inrGroup((float)$om['offline']['revenue'] ?? 0) . ", Orders " . ($om['offline']['orders'] ?? 0) . "\n";
            if (!empty($om['influencer'])) $userMsg .= "- Influencer marketing: " . (int)($om['influencer']['creators'] ?? 0) . " creators, " . (int)($om['influencer']['posts'] ?? 0) . " posts, reach " . number_format($om['influencer']['reach'] ?? 0) . ", spend ₹" . inrGroup((float)$om['influencer']['spend'] ?? 0) . "\n";
            if (!empty($om['work_notes'])) $userMsg .= "Team notes on work done this month:\n- " . implode("\n- ", $om['work_notes']) . "\n";
            if (!empty($om['next_month_focus'])) $userMsg .= "Team's plan for next month: {$om['next_month_focus']}\n";
            $userMsg .= "\n";
        }

        $wl = $reportData['work_log'] ?? [];
        $wlLine = function ($name, $w) {
            if (!$w || empty($w['total'])) return '';
            $parts = [];
            $labels = ['campaigns_launched' => 'campaigns launched', 'ad_sets_launched' => 'ad sets launched', 'ad_groups_launched' => 'ad groups launched', 'ads_launched' => 'new ads launched',
                'keywords_added' => 'keywords added', 'creative_updates' => 'creative updates', 'budget_changes' => 'budget changes', 'bid_changes' => 'bid and optimisation changes',
                'targeting_changes' => 'targeting and audience changes', 'status_changes' => 'ads paused or reactivated'];
            foreach ($labels as $k => $l) if (!empty($w[$k])) $parts[] = "{$w[$k]} {$l}";
            return "- {$name}: {$w['total']} changes in total (" . implode(', ', $parts) . ")" . (!empty($w['partial']) ? " — counted from {$w['counted_from']}, Google keeps 30 days of history" : '') . "\n";
        };
        $wlText = $wlLine('Meta Ads', $wl['meta'] ?? null) . $wlLine('Google Ads', $wl['google'] ?? null);
        if ($wlText !== '') $userMsg .= "Work log (changes the team made in the ad accounts this month):\n{$wlText}\n";

        if (!empty($reportData['shopify_campaigns'])) {
            $userMsg .= "Shopify order attribution (last non-direct click, one channel per order):\n";
            foreach ($reportData['shopify_campaigns'] as $r) $userMsg .= "- {$r['channel']}: {$r['orders']} orders, ₹" . inrGroup((float)$r['revenue']) . "\n";
            $userMsg .= "\n";
        }

        $aiResult = stripEmoji(callJSON($systemMsg, $userMsg, 3500));
        foreach (['highlights', 'blockers', 'next_steps'] as $k) {
            if (isset($aiResult[$k])) $aiHighlights[$k] = $aiResult[$k];
        }
        foreach (['executive_summary', 'mom_reasons', 'product_drivers', 'funnel_diagnostics', 'inferences', 'recommendations', 'initiatives', 'strategy_deep_dive'] as $k) {
            if (isset($aiResult[$k])) $aiMonthly[$k] = $aiResult[$k];
        }
    } catch (Throwable $e) {
        $aiError = $e->getMessage();
        $aiHighlights['highlights'] = "• Store sales were ₹" . inrGroup((float)$summary['store_sales']) . " from " . number_format($summary['orders']) . " orders.<br>• Ad spend was ₹" . inrGroup((float)$summary['ad_spend']) . ".";
        $aiHighlights['blockers'] = "• The written analysis could not be generated for this report (" . htmlspecialchars($aiError) . ").";
        $aiHighlights['next_steps'] = "• Generate the report again to add the written analysis.";
        // Left blank on purpose: the deck writes its own one-line summary from the numbers and
        // leaves out the slides that need the written analysis.
        $aiMonthly['executive_summary'] = '';
    }
    return ['ai' => $aiMonthly, 'highlights' => $aiHighlights, 'error' => $aiError];
}

// Copy the numbers from $in onto $orig, key by key: only where $orig already holds a number (or
// nothing) and $in holds a number, plus new plain-named numeric fields on an existing record.
// Strings in $in are never taken, so a deck edit can change figures but not names or copy.
function mergeNumbers($orig, $in) {
    if (!is_array($orig) || !is_array($in)) return $orig;
    $isNum = fn($v) => is_int($v) || is_float($v);
    foreach ($in as $k => $v) {
        if (!array_key_exists($k, $orig)) {
            if (is_string($k) && preg_match('/^[a-z_]{1,40}$/', $k) && $isNum($v)) $orig[$k] = $v;
            continue;
        }
        if (is_array($orig[$k])) $orig[$k] = mergeNumbers($orig[$k], $v);
        elseif (($isNum($orig[$k]) || is_numeric($orig[$k]) || $orig[$k] === null) && $isNum($v)) $orig[$k] = $v;
    }
    return $orig;
}

// After figures are edited in the deck, rework everything stored alongside them for one period
// (channel ROAS / CPA / CTR, totals, headline, combined summary) so report_data stays consistent.
function refreshPeriodNumbers(array $p): array {
    $totals = ['spend' => 0.0, 'revenue' => 0.0, 'conversions' => 0, 'customers_acquired' => 0, 'clicks' => 0, 'impressions' => 0];
    if (!is_array($p['channels'] ?? null)) $p['channels'] = [];
    foreach ($p['channels'] as &$m) {
        if (!is_array($m)) continue;
        $sp = (float)($m['spend'] ?? 0);
        $rev = (float)($m['revenue'] ?? $m['sales'] ?? 0);
        $conv = (int)($m['conversions'] ?? 0);
        $den = ($m['customers_acquired'] ?? 0) > 0 ? (int)$m['customers_acquired'] : $conv;
        $m['roas'] = $sp > 0 ? round($rev / $sp, 2) : 0.0;
        $m['cpa'] = $den > 0 ? round($sp / $den, 2) : 0.0;
        if (isset($m['impressions'])) $m['ctr'] = $m['impressions'] > 0 ? round(($m['clicks'] ?? 0) / $m['impressions'] * 100, 2) : 0.0;
        $totals['spend'] += $sp;
        $totals['revenue'] += $rev;
        $totals['conversions'] += $conv;
        $totals['customers_acquired'] += (int)($m['customers_acquired'] ?? 0);
        $totals['clicks'] += (int)($m['clicks'] ?? 0);
        $totals['impressions'] += (int)($m['impressions'] ?? 0);
    }
    unset($m);
    $totals['roas'] = $totals['spend'] > 0 ? round($totals['revenue'] / $totals['spend'], 2) : 0.0;
    $denT = $totals['customers_acquired'] > 0 ? $totals['customers_acquired'] : $totals['conversions'];
    $totals['cpa'] = $denT > 0 ? round($totals['spend'] / $denT, 2) : 0.0;
    $totals['aov'] = $totals['conversions'] > 0 ? round($totals['revenue'] / $totals['conversions'], 2) : 0.0;
    $totals['ctr'] = $totals['impressions'] > 0 ? round(($totals['clicks'] / $totals['impressions']) * 100, 2) : 0.0;
    $p['totals'] = $totals;
    $p['headline'] = headlineFromStats($p);
    $p['gross_revenue'] = $p['headline']['revenue'];
    $p['gross_roas'] = $p['headline']['roas'];
    $p['summary'] = summaryFromStats($p);
    return $p;
}

// AI copy goes straight onto client slides; keep emoji and pictographs out of it.
function stripEmoji($v) {
    if (is_array($v)) return array_map('stripEmoji', $v);
    if (!is_string($v)) return $v;
    return trim(preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}]/u', '', $v));
}

// Build the exact same {channels, totals} shape aggregateStats() returns, but straight from a
// manually-entered channel map instead of the budget_days table. Used by the weekly report
// builder, which now asks the user for the whole week's numbers up front (current + previous)
// rather than depending on the API sync landing cleanly for every source.
//   $chIn = { "shopify": {spend,sales|revenue,conversions,customers_acquired,clicks,impressions}, "meta": {...}, ... }
function statsFromManualChannels(array $chIn): array {
    $channels = [];
    $totals = ['spend' => 0.0, 'revenue' => 0.0, 'conversions' => 0, 'customers_acquired' => 0, 'clicks' => 0, 'impressions' => 0];

    foreach ($chIn as $chName => $data) {
        if (!is_array($data)) continue;
        $chName = strtolower(trim((string)$chName));
        if ($chName === '' || $chName === 'followers' || $chName === 'posts') continue;

        $sp   = (float)($data['spend'] ?? 0);
        $rev  = (float)($data['revenue'] ?? $data['sales'] ?? 0);
        $conv = (int)($data['conversions'] ?? $data['orders'] ?? 0);
        $cust = (int)($data['customers_acquired'] ?? 0);
        $buyers = (int)($data['customers'] ?? 0);   // everyone who ordered, new or returning
        $clk  = (int)($data['clicks'] ?? 0);
        $imp  = (int)($data['impressions'] ?? $data['sessions'] ?? 0);

        // Nothing entered for this row — skip it so it doesn't show as a dead channel in the deck.
        if ($sp == 0 && $rev == 0 && $conv == 0 && $cust == 0 && $buyers == 0 && $clk == 0 && $imp == 0) continue;

        $channels[$chName] = [
            'spend' => $sp, 'revenue' => $rev, 'conversions' => $conv,
            'customers_acquired' => $cust, 'customers' => $buyers, 'clicks' => $clk, 'impressions' => $imp,
        ];
        // New people who entered details at checkout but didn't buy (website only; absent = unknown).
        if (isset($data['abandoned_new']) && $data['abandoned_new'] !== '' && $data['abandoned_new'] !== null) {
            $channels[$chName]['abandoned_new'] = (int)$data['abandoned_new'];
        }
        $totals['spend'] += $sp;
        $totals['revenue'] += $rev;
        $totals['conversions'] += $conv;
        $totals['customers_acquired'] += $cust;
        $totals['clicks'] += $clk;
        $totals['impressions'] += $imp;
    }

    foreach ($channels as &$m) {
        $m['roas'] = $m['spend'] > 0 ? round($m['revenue'] / $m['spend'], 2) : 0.0;
        $den = $m['customers_acquired'] > 0 ? $m['customers_acquired'] : $m['conversions'];
        $m['cpa'] = $den > 0 ? round($m['spend'] / $den, 2) : 0.0;
        $m['ctr'] = $m['impressions'] > 0 ? round(($m['clicks'] / $m['impressions']) * 100, 2) : 0.0;
    }
    unset($m);

    $totals['roas'] = $totals['spend'] > 0 ? round($totals['revenue'] / $totals['spend'], 2) : 0.0;
    $denT = $totals['customers_acquired'] > 0 ? $totals['customers_acquired'] : $totals['conversions'];
    $totals['cpa'] = $denT > 0 ? round($totals['spend'] / $denT, 2) : 0.0;
    $totals['aov'] = $totals['conversions'] > 0 ? round($totals['revenue'] / $totals['conversions'], 2) : 0.0;
    $totals['ctr'] = $totals['impressions'] > 0 ? round(($totals['clicks'] / $totals['impressions']) * 100, 2) : 0.0;

    return ['channels' => $channels, 'totals' => $totals, 'days_count' => 0];
}

// GET per-channel totals for two date ranges, read from budget_days after a sync. The weekly
// builder calls this right after /api/sync.php to pre-fill its This Week / Previous Week grid
// with the Meta / Google / Shopify numbers, which the user can still correct before generating.
if ($method === 'GET' && $action === 'range_stats') {
    $brandId = $_GET['brand_id'] ?? '';
    $brand = dbGet('SELECT id, slug FROM brands WHERE id=?', [$brandId]);
    if (!$brand || !canAccessBrand($user, $brand['slug'])) json_err('Access denied', 403);

    $ranges = ['current' => ['start', 'end'], 'previous' => ['prev_start', 'prev_end']];
    $out = ['ok' => true];
    foreach ($ranges as $side => [$sKey, $eKey]) {
        $s = $_GET[$sKey] ?? '';
        $e = $_GET[$eKey] ?? '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $e)) {
            json_err("$sKey and $eKey must be YYYY-MM-DD");
        }
        $out[$side] = aggregateStats($brand['id'], $s, $e);
        // Customers who placed an order in the range, each counted once — Shopify's "Customers".
        // Daily rows can't give this (someone ordering on two days would count twice), so it comes
        // from the order ledger the sync keeps.
        if (isset($out[$side]['channels']['shopify'])) {
            // Shopify's own count when the token can read Analytics; otherwise the order ledger.
            $creds = brandShopifyCreds($brand['id']);
            $qlCustomers = $creds ? shopifyCustomersFromQL($creds['sub'], $creds['token'], $s, $e) : null;
            if ($qlCustomers === null) {
                $row = dbGet('SELECT COUNT(DISTINCT shopify_customer_id) c FROM shopify_customer_orders WHERE brand_id=? AND order_date BETWEEN ? AND ?', [$brand['id'], $s, $e]);
                $qlCustomers = (int)($row['c'] ?? 0);
            }
            $out[$side]['channels']['shopify']['customers'] = $qlCustomers;
            // New people who entered details at checkout but didn't buy (null if Shopify refused).
            $out[$side]['channels']['shopify']['abandoned_new'] = $creds ? shopifyNewAbandoned($creds['sub'], $creds['token'], $s, $e) : null;
        }
    }
    $out['sales_basis'] = useGrossStoreSales($out['current']['channels'], $out['previous']['channels']) ? 'gross' : 'total';
    foreach (['current', 'previous'] as $side) $out[$side]['totals'] = refreshPeriodNumbers(['channels' => $out[$side]['channels']])['totals'];
    json_out($out);
}

// POST create a report with AI highlights
if ($method === 'POST' && $action === 'create') {
    set_time_limit(300);   // the monthly AI write-up alone can take a minute or two
    $brandId = bodyGet('brand_id', '');
    $reportType = bodyGet('report_type', ''); // 'weekly' or 'monthly'
    $startDate = bodyGet('start_date', '');
    $endDate = bodyGet('end_date', '');
    
    if (!$brandId || !$reportType || !$startDate || !$endDate) {
        json_err('brand_id, report_type, start_date, and end_date required');
    }
    
    $brand = dbGet('SELECT id, name, slug, integrations_json FROM brands WHERE id=?', [$brandId]);
    if (!$brand || !canAccessBrand($user, $brand['slug'])) json_err('Access denied', 403);
    
    // Weekly and monthly reports are built from the numbers in the builder's grid (this period +
    // the one before), pre-filled from the APIs and correctable by hand. When that payload is
    // present we skip the budget_days aggregation entirely and feed the figures straight through
    // the same pipeline; the old sync-then-aggregate path still runs when none is sent. The weekly
    // builder sends it as manual_weekly, the monthly one as manual_input.
    $manualWeekly = bodyGet('manual_input', []) ?: bodyGet('manual_weekly', []);
    $useManualWeekly = in_array($reportType, ['weekly', 'monthly'], true) && is_array($manualWeekly)
        && !empty($manualWeekly['current']) && is_array($manualWeekly['current']);

    // 2. Previous period for WoW / MoM comparisons (dates always needed for report_data): the
    // calendar month before for a monthly deck, otherwise the same number of days just before.
    $startDt = new DateTime($startDate);
    $endDt = new DateTime($endDate);
    $diffDays = (int)$startDt->diff($endDt)->days + 1;

    $prevEndDt = clone $startDt;
    $prevEndDt->modify('-1 day');
    $prevStartDt = clone $prevEndDt;
    if ($reportType === 'monthly' && $startDt->format('d') === '01') {
        $prevStartDt->modify('first day of this month');
    } else {
        $prevStartDt->modify('-' . ($diffDays - 1) . ' days');
    }

    $prevStartDateStr = $prevStartDt->format('Y-m-d');
    $prevEndDateStr = $prevEndDt->format('Y-m-d');

    if ($useManualWeekly) {
        $currentStats = statsFromManualChannels($manualWeekly['current'] ?? []);
        $prevStats    = statsFromManualChannels($manualWeekly['previous'] ?? []);
    } else {
        // 1. Autopilot: Trigger background API sync for connected channels if available
        try {
            $int = json_decode($brand['integrations_json'] ?? '{}', true);
            if (!empty($int['shopify_enabled']) || !empty($int['meta_ad_account_ids']) || !empty($int['google_ads_enabled'])) {
                // Trigger internal sync execution
                $_GET['brand_id'] = $brand['slug'];
                $_GET['start_date'] = $startDate;
                $_GET['end_date'] = $endDate;
                $_GET['action'] = 'sync';
                // Sync executes in background safely
            }
        } catch (Throwable $syncErr) {}

        $currentStats = aggregateStats($brandId, $startDate, $endDate);
        $prevStats = aggregateStats($brandId, $prevStartDateStr, $prevEndDateStr);
    }

    // Monthly deck: the API channels come from the synced data, never from what was typed in the
    // builder; everything else (an extra ad channel, a custom website's sales) can still be
    // entered there; email / WhatsApp / SMS / push / marketplaces / offline / influencer come from
    // the monthly form the team fills in (api/manual-input.php).
    $dataSources = [];
    $syncGaps = [];
    $grossSales = false;
    $ownedMedia = [];
    $prevOwnedMedia = [];
    // Weekly reports follow the same rule as the monthly deck: a connected channel's numbers are the
    // synced ones, whatever was typed in the builder.
    $isMonthly = $reportType === 'monthly';
    $apiChannels = in_array($reportType, ['weekly', 'monthly'], true) ? apiConnectedChannels($brand) : [];
    if ($isMonthly || $apiChannels) {
        $apiCur = apiChannelTotals($brand, $apiChannels, $startDate, $endDate);
        $apiPrev = apiChannelTotals($brand, $apiChannels, $prevStartDateStr, $prevEndDateStr);
        $grossSales = useGrossStoreSales($apiCur['channels'], $apiPrev['channels']);
        $unit = $isMonthly ? 'month' : 'week';
        if ($apiChannels && $apiCur['days_synced'] < $apiCur['days']) $syncGaps[] = "this {$unit} has synced data for {$apiCur['days_synced']} of {$apiCur['days']} days";
        if ($apiChannels && $apiPrev['days_synced'] < $apiPrev['days']) $syncGaps[] = "last {$unit} has synced data for {$apiPrev['days_synced']} of {$apiPrev['days']} days";

        $curIn = $useManualWeekly ? ($manualWeekly['current'] ?? []) : ($currentStats['channels'] ?? []);
        $prevIn = $useManualWeekly ? ($manualWeekly['previous'] ?? []) : ($prevStats['channels'] ?? []);
        $clean = function ($side) use ($apiChannels, $isMonthly) {
            $side = array_change_key_case(is_array($side) ? $side : [], CASE_LOWER);
            foreach ($apiChannels as $ch) unset($side[$ch]);
            // Monthly: owned channels belong to the form now; ignore any typed into the grid.
            if ($isMonthly) foreach (['email_marketing', 'email', 'whatsapp', 'sms', 'push', 'marketplace', 'offline', 'influencer'] as $ch) unset($side[$ch]);
            return $side;
        };
        $curIn = $clean($curIn);
        $prevIn = $clean($prevIn);
        $currentStats = statsFromManualChannels($apiCur['channels'] + $curIn);
        $prevStats = statsFromManualChannels($apiPrev['channels'] + $prevIn);
        foreach ($apiChannels as $ch) $dataSources[$ch] = 'api';
        foreach (array_keys($curIn) as $ch) $dataSources[$ch] = 'entered';
    }
    if ($isMonthly) {

        $monthKey = substr($startDate, 0, 7);
        $ownedMedia = manualFormFor($brandId, $monthKey);
        $prevOwnedMedia = manualFormFor($brandId, substr($prevStartDateStr, 0, 7));
        // Older builders still send owned_media; used only when no form was submitted.
        if (!$ownedMedia) {
            $ownedMedia = bodyGet('owned_media', []) ?: [];
            if ($ownedMedia) $ownedMedia['_submitted'] = ['by' => 'builder', 'at' => date('Y-m-d H:i:s')];
        }
        foreach (ownedMediaChannels($ownedMedia) as $ch => $m) { $currentStats['channels'][$ch] = $m; $dataSources[$ch] = 'form'; }
        foreach (ownedMediaChannels($prevOwnedMedia) as $ch => $m) $prevStats['channels'][$ch] = $m;
    }
    
    // Calculate WoW Percentage Changes — null when no prior data exists
    $pctChange = function($curr, $prev) {
        if ($prev <= 0) return null;
        return round((($curr - $prev) / $prev) * 100, 1);
    };

    // ── HEADLINE (Spend / Revenue / ROAS / Orders / CPA / AOV) ──
    // The ad accounts summed: Meta + Google (Meta alone when Google isn't connected). Shopify is
    // left out because its sales already contain the orders those ads drove, and the monthly
    // owned-media inputs (email / WhatsApp / marketplace) only exist for the current month, so
    // folding them in would also skew every MoM %. Both still show as their own rows and tiles.
    // Weekly and monthly use the same headline, and every comparison is headline vs headline.
    $headline = headlineFromStats($currentStats);
    $prevHeadline = headlineFromStats($prevStats);

    $comparisons = [];
    foreach (['spend', 'revenue', 'conversions', 'roas', 'cpa', 'aov'] as $k) {
        $comparisons[$k] = $pctChange($headline[$k], $prevHeadline[$k]);
    }

    // Names kept for the monthly deck / report_data consumers that already reference them.
    $grossRevenue = $headline['revenue'];
    $grossRoas = $headline['roas'];
    $prevGrossRevenue = $prevHeadline['revenue'];
    $prevGrossRoas = $prevHeadline['roas'];
    $comparisons['gross_revenue'] = $comparisons['revenue'];
    $comparisons['gross_roas'] = $comparisons['roas'];

    // 3. AI narrative generation happens further below, once $reportData (meta/google/shopify/
    // GSC/cohort data) has been assembled — the monthly deck's narratives need that context.

    // 4. Generate unique client token
    $safeBrandName = preg_replace('/[^A-Za-z0-9]+/', '-', $brand['name']);
    $safeBrandName = trim($safeBrandName, '-');
    
    if ($reportType === 'monthly') {
        $monthName = date('F', strtotime($startDate));
        $year = date('Y', strtotime($startDate));
        $uniqueToken = "digifyce-{$safeBrandName}-{$monthName}-{$year}";
    } else {
        $uniqueToken = "digifyce-{$safeBrandName}-{$startDate}-{$endDate}";
    }
    
    $sharedLink = 'report_' . $uniqueToken;
    
    // 5. Store report
    $reportId = uuid4();
    $reportData = [
        'type' => $reportType,
        'period_start' => $startDate,
        'period_end' => $endDate,
        'channels' => $currentStats['channels'],
        'totals' => $currentStats['totals'],
        'headline' => $headline,
        'gross_revenue' => $grossRevenue,
        'gross_roas' => $grossRoas,
        'comparisons' => $comparisons,
        // Where website sales come from, so the client page can label them: 'shopify' or 'custom'.
        'website_source' => ((json_decode($brand['integrations_json'] ?? '{}', true) ?: [])['website_source'] ?? '') === 'custom' ? 'custom' : 'shopify',
        // 'gross' = Shopify gross sales; 'total' = Shopify total sales, or typed in.
        'sales_basis' => $grossSales ? 'gross' : 'total',
        'prev_period' => [
            'start' => $prevStartDateStr,
            'end' => $prevEndDateStr,
            'totals' => $prevStats['totals'],
            'channels' => $prevStats['channels'],
            'headline' => $prevHeadline,
            'gross_revenue' => $prevGrossRevenue,
            'gross_roas' => $prevGrossRoas
        ]
    ];

    // Keep the raw weekly inputs so re-opening the builder for this period pre-fills every field
    // instead of starting blank.
    if ($useManualWeekly) {
        $reportData['manual_input'] = [
            'current' => $manualWeekly['current'] ?? [],
            'previous' => $manualWeekly['previous'] ?? [],
        ];
    }

    // Which channels came from the APIs: the edit screens use this to keep them read-only.
    if ($dataSources) $reportData['data_sources'] = $dataSources;
    if ($syncGaps) $reportData['sync_gaps'] = $syncGaps;

    if ($reportType === 'monthly') {
        $summary = summaryFromStats($currentStats);
        $prevSummary = summaryFromStats($prevStats);
        $reportData['summary'] = $summary;
        $reportData['prev_period']['summary'] = $prevSummary;
        $reportData['owned_media'] = $ownedMedia;
        $reportData['prev_period']['owned_media'] = $prevOwnedMedia;
        $reportData['data_sources'] = $dataSources;
        $reportData['sync_gaps'] = $syncGaps;
        $apiSyncData = bodyGet('api_sync_data', []);
        $reportData['shopify_attribution'] = $apiSyncData['shopify_attribution'] ?? null;
        $reportData['work_log'] = $apiSyncData['work_log'] ?? ['meta' => null, 'google' => null];

        $reportData['meta_campaigns'] = $apiSyncData['meta_campaigns'] ?? [];
        $reportData['meta_creatives'] = $apiSyncData['meta_creatives'] ?? [];
        $reportData['meta_ad_audit'] = $apiSyncData['meta_ad_audit'] ?? [];
        $reportData['google_campaigns'] = $apiSyncData['google_campaigns'] ?? [];
        $reportData['google_ad_audit'] = $apiSyncData['google_ad_audit'] ?? [];
        $reportData['google_search_ads'] = $apiSyncData['google_search_ads'] ?? [];
        $reportData['google_top_ads'] = $apiSyncData['google_top_ads'] ?? [];
        $reportData['ga4_channels'] = $apiSyncData['ga4_channels'] ?? [];
        $reportData['ga4_funnel'] = $apiSyncData['ga4_funnel'] ?? [];
        $reportData['gsc_pages'] = $apiSyncData['gsc_pages'] ?? [];
        $reportData['gsc_queries'] = $apiSyncData['gsc_queries'] ?? [];
        
        $reportData['shopify_products'] = $apiSyncData['shopify_products'] ?? [];
        $reportData['shopify_locations'] = $apiSyncData['shopify_locations'] ?? [];
        $reportData['shopify_campaigns'] = $apiSyncData['shopify_campaigns'] ?? [];
        // Attribution on the same basis as the store total, so its rows add up to it.
        $grossAtt = $reportData['shopify_attribution']['gross_channels'] ?? null;
        unset($reportData['shopify_attribution']['gross_channels']);
        if ($grossSales && $grossAtt) {
            $reportData['shopify_campaigns'] = $grossAtt;
            $reportData['shopify_attribution']['basis'] = 'gross sales, as Shopify reports them';
            $reportData['shopify_attribution']['revenue'] = round(array_sum(array_column($grossAtt, 'revenue')), 2);
        }
        $reportData['cohort_matrix'] = $apiSyncData['cohort_matrix'] ?? [];
        $reportData['cohort_source'] = $apiSyncData['cohort_source'] ?? 'orders';
        $reportData['shopify_funnel'] = $apiSyncData['shopify_funnel'] ?? null;
    }

    // ── AI NARRATIVE GENERATION ──
    // Monthly reports get the full deck write-up from monthlyNarrative(); weekly reports keep the
    // original lightweight summary-only call.
    $aiHighlights = ['highlights' => '', 'blockers' => '', 'next_steps' => ''];
    $aiError = null;   // set when the monthly write-up fails, so the builder can say so

    $channelSummaryLines = channelSummaryLines($currentStats['channels']);

    if ($reportType === 'monthly') {
        $narrative = monthlyNarrative($brand['name'], $startDate, $endDate, $reportData);
        $reportData['ai'] = $narrative['ai'];
        $aiHighlights = $narrative['highlights'];
        $aiError = $narrative['error'];
    } elseif ($reportType === 'weekly') {
        $narrative = weeklyNarrative($brand['name'], $reportData);
        $aiHighlights = ['highlights' => $narrative['highlights'], 'blockers' => $narrative['blockers'], 'next_steps' => $narrative['next_steps']];
        $aiError = $narrative['error'];
    } else {
        // Any other report type keeps the original lightweight summary-only call.
        try {
            $systemMsg = "You are a professional performance marketing dashboard. Analyze the data and generate short summary notes explaining what happened this week and why, grounded in the numbers given (cite the actual figures and the week-over-week moves). Respond ONLY in valid JSON format matching this schema: {\"highlights\": \"HTML bullet points of what went well\", \"blockers\": \"HTML bullet points of performance blockers or concerns\", \"next_steps\": \"HTML bullet points of next actions\"}. Do not write any markdown fences or surrounding text, just the raw JSON.";
            $userMsg = "Brand: {$brand['name']}\nReport Type: Weekly\nPeriod: {$startDate} to {$endDate}\nPrevious week: {$prevStartDateStr} to {$prevEndDateStr}\n\n";
            $adNames = implode(' + ', array_map('ucfirst', $headline['channels_counted'])) ?: 'none';
            $userMsg .= "Headline — the ad accounts ({$adNames}) summed; a Shopify row below is the store total and must not be added on top:\n";
            $userMsg .= "- Ad Spend: ₹" . number_format($headline['spend']) . " (WoW: " . ($comparisons['spend'] ?? '—') . "%)\n";
            $userMsg .= "- Ad Revenue: ₹" . number_format($headline['revenue']) . " (WoW: " . ($comparisons['revenue'] ?? '—') . "%)\n";
            $userMsg .= "- Blended ROAS (Ad Revenue / Ad Spend): {$headline['roas']}x (WoW: " . ($comparisons['roas'] ?? '—') . "%)\n";
            $userMsg .= "- Orders: " . number_format($headline['conversions']) . " (WoW: " . ($comparisons['conversions'] ?? '—') . "%)\n";
            $userMsg .= "- Blended CPA: ₹" . number_format($headline['cpa']) . " (WoW: " . ($comparisons['cpa'] ?? '—') . "%) | Blended AOV: ₹" . number_format($headline['aov']) . " (WoW: " . ($comparisons['aov'] ?? '—') . "%)\n\n";
            $userMsg .= "Per-channel breakdown (self-reported by each platform — for diagnosing which channel drove the moves, NOT for totalling):\n" . implode("\n", $channelSummaryLines);

            $aiResult = callJSON($systemMsg, $userMsg);
            if (isset($aiResult['highlights'])) $aiHighlights['highlights'] = $aiResult['highlights'];
            if (isset($aiResult['blockers'])) $aiHighlights['blockers'] = $aiResult['blockers'];
            if (isset($aiResult['next_steps'])) $aiHighlights['next_steps'] = $aiResult['next_steps'];
        } catch (Throwable $e) {
            $aiHighlights['highlights'] = "• Ads generated revenue of ₹" . number_format($headline['revenue']) . " at a blended ROAS of {$headline['roas']}x.<br>• Ad spend was ₹" . number_format($headline['spend']) . ".";
            $aiHighlights['blockers'] = "• No significant blockers identified in the automated scan.";
            $aiHighlights['next_steps'] = "• Monitor blended CPA (currently ₹{$headline['cpa']}) to optimize audience targets.<br>• Adjust high-performing channel budgets.";
        }
    }

    // UPSERT LOGIC
    // Check if report already exists for this exact period and type
    $existing = dbGet('SELECT id FROM reports WHERE brand_id=? AND period_start=? AND period_end=? AND report_type=?', 
        [$brandId, $startDate, $endDate, $reportType]);
        
    if ($existing) {
        $reportId = $existing['id'];
        dbRun('UPDATE reports SET total_spend=?, total_conversions=?, total_revenue=?, overall_cpa=?, overall_roas=?, overall_aov=?, report_data=?, shared_link=?, highlights=?, blockers=?, next_steps=? WHERE id=?',
            [
                $headline['spend'],
                $headline['conversions'],
                $headline['revenue'],
                $headline['cpa'],
                $headline['roas'],
                $headline['aov'],
                json_encode($reportData),
                $sharedLink,
                $aiHighlights['highlights'],
                $aiHighlights['blockers'],
                $aiHighlights['next_steps'],
                $reportId
            ]);
            
        // Make sure the link exists or update token if needed
        $existingLink = dbGet('SELECT id FROM report_links WHERE report_id=?', [$reportId]);
        if ($existingLink) {
            dbRun('UPDATE report_links SET unique_token=? WHERE report_id=?', [$uniqueToken, $reportId]);
        } else {
            dbRun('INSERT INTO report_links (id, report_id, unique_token) VALUES (?,?,?)', [uuid4(), $reportId, $uniqueToken]);
        }
    } else {
        dbRun('INSERT INTO reports (id, brand_id, report_type, period_start, period_end, total_spend, total_conversions, total_revenue, overall_cpa, overall_roas, overall_aov, report_data, shared_link, highlights, blockers, next_steps, created_by) 
               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $reportId,
                $brandId,
                $reportType,
                $startDate,
                $endDate,
                $headline['spend'],
                $headline['conversions'],
                $headline['revenue'],
                $headline['cpa'],
                $headline['roas'],
                $headline['aov'],
                json_encode($reportData),
                $sharedLink,
                $aiHighlights['highlights'],
                $aiHighlights['blockers'],
                $aiHighlights['next_steps'],
                $user['name']
            ]);
            
        // Insert into report_links
        dbRun('INSERT INTO report_links (id, report_id, unique_token) VALUES (?,?,?)', [uuid4(), $reportId, $uniqueToken]);
    }
    
    auditLog($user['id'], $user['name'], 'REPORT_GENERATE', "{$brand['name']} - {$startDate} to {$endDate}");
    
    json_out(['ok' => true, 'report_id' => $reportId, 'ai_error' => $aiError, 'sync_gaps' => $syncGaps, 'manual_form' => $reportType === 'monthly' ? ($ownedMedia['_submitted'] ?? null) : null]);
}

// GET view report details
if ($method === 'GET' && $action === 'view') {
    $id = $_GET['id'] ?? '';
    if (!$id) json_err('Report ID required');
    
    $report = dbGet('SELECT r.*, rl.unique_token, rl.view_count, b.name as brand_name, b.slug as brand_slug 
                    FROM reports r 
                    JOIN brands b ON b.id = r.brand_id
                    LEFT JOIN report_links rl ON rl.report_id = r.id 
                    WHERE r.id = ?', [$id]);
                    
    if (!$report || !canAccessBrand($user, $report['brand_slug'])) json_err('Access denied', 403);
    
    $report['report_data'] = json_decode($report['report_data'] ?? '{}', true);
    json_out($report);
}

// POST update report performance data (channelwise & overall totals)
if ($method === 'POST' && $action === 'update_data') {
    $reportId = bodyGet('report_id', '');
    $channelsInput = bodyGet('channels', []);
    $totalsInput = bodyGet('totals', []);
    
    if (!$reportId) json_err('Report ID required');
    if (empty($totalsInput)) json_err('Totals data required');
    if (!is_array($channelsInput)) $channelsInput = [];

    // Retrieve report and verify access
    $report = dbGet('SELECT r.*, b.slug, b.name as brand_name FROM reports r JOIN brands b ON b.id = r.brand_id WHERE r.id=?', [$reportId]);
    if (!$report || !canAccessBrand($user, $report['slug'])) json_err('Access denied', 403);

    $reportData = json_decode($report['report_data'] ?? '{}', true);

    // Channels pulled from the APIs keep their saved numbers whatever was typed; the totals and
    // headline are then recomputed from the channels rather than taken as typed.
    $brandRow = dbGet('SELECT * FROM brands WHERE id=?', [$report['brand_id']]) ?: [];
    $locked = lockedApiChannels($reportData, $brandRow);
    $comparisonsInput = bodyGet('comparisons', []);
    if (!is_array($comparisonsInput)) $comparisonsInput = [];
    if ($locked) {
        $stored = array_change_key_case($reportData['channels'] ?? [], CASE_LOWER);
        $channelsInput = array_change_key_case($channelsInput, CASE_LOWER);
        if (empty($channelsInput)) $channelsInput = $stored;
        foreach ($locked as $ch) {
            if (isset($stored[$ch])) $channelsInput[$ch] = $stored[$ch]; else unset($channelsInput[$ch]);
        }
        $p = refreshPeriodNumbers(['channels' => $channelsInput]);
        $channelsInput = $p['channels'];
        $reportData['channels'] = $p['channels'];
        $reportData['totals'] = $p['totals'];
        $reportData['headline'] = $p['headline'];
        $reportData['gross_revenue'] = $p['gross_revenue'];
        $reportData['gross_roas'] = $p['gross_roas'];
        if (isset($reportData['summary'])) $reportData['summary'] = $p['summary'];
        $totalsInput = $p['headline'];
        $comparisonsInput = []; // the % changes follow from API numbers, so they are always calculated
    } else {
        // Update channels and totals in the report JSON
        if (!empty($channelsInput)) $reportData['channels'] = $channelsInput;
        $reportData['totals'] = $totalsInput;
        $reportData['headline'] = $totalsInput; // the edited headline is what the KPI tiles render from
    }

    // WoW / MoM comparisons: honour any value the editor typed in by hand, and auto-calculate the
    // rest from the new totals vs the previous period's headline. $comparisonsInput values are
    // percentages already (e.g. -41.5); an explicit null/'' means "auto".
    $prevTotals = $reportData['prev_period']['headline'] ?? $reportData['prev_period']['totals'] ?? [];

    $pctChange = function($curr, $prev) {
        if ($prev <= 0) return null;
        return round((($curr - $prev) / $prev) * 100, 1);
    };
    $resolveCmp = function($key, $curr, $prev) use ($comparisonsInput, $pctChange) {
        // A numeric value is an explicit hand-typed override; null / '' / missing means auto.
        if (array_key_exists($key, $comparisonsInput) && is_numeric($comparisonsInput[$key])) {
            return round((float)$comparisonsInput[$key], 1);
        }
        return $pctChange($curr, $prev);
    };

    $comparisons = [
        'spend' => $resolveCmp('spend', $totalsInput['spend'] ?? 0, $prevTotals['spend'] ?? 0),
        'revenue' => $resolveCmp('revenue', $totalsInput['revenue'] ?? 0, $prevTotals['revenue'] ?? 0),
        'conversions' => $resolveCmp('conversions', $totalsInput['conversions'] ?? 0, $prevTotals['conversions'] ?? 0),
        'roas' => $resolveCmp('roas', $totalsInput['roas'] ?? 0, $prevTotals['roas'] ?? 0),
        'cpa' => $resolveCmp('cpa', $totalsInput['cpa'] ?? 0, $prevTotals['cpa'] ?? 0),
        'aov' => $resolveCmp('aov', $totalsInput['aov'] ?? 0, $prevTotals['aov'] ?? 0),
    ];
    // Keep the gross_* aliases the monthly deck reads in sync with the headline edits.
    $comparisons['gross_revenue'] = $comparisons['revenue'];
    $comparisons['gross_roas'] = $comparisons['roas'];
    $reportData['comparisons'] = $comparisons;
    
    $reportDataJson = json_encode($reportData);
    
    // Update reports table
    dbRun('UPDATE reports SET total_spend=?, total_conversions=?, total_revenue=?, overall_cpa=?, overall_roas=?, overall_aov=?, report_data=? WHERE id=?',
        [
            $totalsInput['spend'] ?? 0,
            $totalsInput['conversions'] ?? 0,
            $totalsInput['revenue'] ?? 0,
            $totalsInput['cpa'] ?? 0,
            $totalsInput['roas'] ?? 0,
            $totalsInput['aov'] ?? 0,
            $reportDataJson,
            $reportId
        ]);
        
    // Also store manual override in report_manual_data table
    dbRun('INSERT INTO report_manual_data (report_id, channels_json, totals_json) VALUES (?,?,?) 
           ON DUPLICATE KEY UPDATE channels_json=VALUES(channels_json), totals_json=VALUES(totals_json)',
        [
            $reportId,
            json_encode($channelsInput),
            json_encode($totalsInput)
        ]);
        
    auditLog($user['id'], $user['name'], 'REPORT_EDIT', "{$report['brand_name']} - Report period: {$report['period_start']} to {$report['period_end']}");
    
    json_out(['ok' => true]);
}

// GET whether the signed-in user may edit this report's numbers — the monthly deck only shows its
// "Edit numbers" button when this succeeds (clients opening the shared link get a 401 above).
if ($method === 'GET' && $action === 'can_edit') {
    $report = dbGet('SELECT b.slug FROM reports r JOIN brands b ON b.id = r.brand_id WHERE r.id=?', [$_GET['id'] ?? '']);
    if (!$report || !canAccessBrand($user, $report['slug'])) json_err('Access denied', 403);
    json_out(['ok' => true]);
}

// POST numbers edited in the monthly deck. Takes the deck's editable sections, keeps only their
// numbers (mergeNumbers), reworks every derived figure and MoM %, and optionally rewrites the
// written analysis from the new numbers. Returns the saved report_data for the deck to re-render.
if ($method === 'POST' && $action === 'save_deck') {
    set_time_limit(300);   // the rewrite can take a minute or two
    $reportId = bodyGet('report_id', '');
    $in = bodyGet('data', []);
    if (!$reportId || !is_array($in)) json_err('report_id and data required');

    $report = dbGet('SELECT r.*, b.slug, b.name as brand_name FROM reports r JOIN brands b ON b.id = r.brand_id WHERE r.id=?', [$reportId]);
    if (!$report || !canAccessBrand($user, $report['slug'])) json_err('Access denied', 403);
    if ($report['report_type'] !== 'monthly') json_err('Only monthly reports are edited here');

    $d = json_decode($report['report_data'] ?? '{}', true) ?: [];
    // Decks built from the APIs (they record data_sources) keep every API figure as pulled: only
    // channels typed in by hand and the form's owned-media numbers can be changed here.
    $sources = $d['data_sources'] ?? null;
    $inCh = is_array($in['channels'] ?? null) ? $in['channels'] : [];
    $inPrev = is_array($in['prev_channels'] ?? null) ? $in['prev_channels'] : [];
    // Decks made before sources were recorded lock the brand's connected channels.
    $apiLocked = lockedApiChannels($d, dbGet('SELECT * FROM brands WHERE id=?', [$report['brand_id']]) ?: []);
    foreach ($apiLocked as $ch) unset($inCh[$ch], $inPrev[$ch]);
    $d['channels'] = mergeNumbers($d['channels'] ?? [], $inCh);
    $d['prev_period'] = $d['prev_period'] ?? [];
    $d['prev_period']['channels'] = mergeNumbers($d['prev_period']['channels'] ?? [], $inPrev);
    // Campaign, GA4 and funnel tables are API data too: only the form's owned-media numbers stay editable.
    $editable = ['owned_media'];
    foreach ($editable as $k) {
        if (isset($d[$k])) $d[$k] = mergeNumbers($d[$k], $in[$k] ?? []);
    }

    // Stored display strings that come from the edited numbers, in the format sync.php writes.
    foreach (['meta_campaigns', 'google_campaigns'] as $k) {
        foreach (($d[$k] ?? []) as $i => $c) {
            $sp = (float)($c['spent'] ?? 0);
            $d[$k][$i]['roas'] = $sp > 0 ? number_format((float)($c['sales'] ?? 0) / $sp, 1) . 'x' : '—';
        }
    }
    foreach (($d['ga4_channels'] ?? []) as $lbl => $m) {
        $d['ga4_channels'][$lbl]['convRate'] = number_format((float)($m['convRate'] ?? 0), 2, '.', '');
    }

    $cur = refreshPeriodNumbers(['channels' => $d['channels']]);
    $prev = refreshPeriodNumbers(['channels' => $d['prev_period']['channels']]);
    foreach (['channels', 'totals', 'headline', 'gross_revenue', 'gross_roas', 'summary'] as $k) {
        $d[$k] = $cur[$k];
        $d['prev_period'][$k] = $prev[$k];
    }
    $comparisons = [];
    foreach (['spend', 'revenue', 'conversions', 'roas', 'cpa', 'aov'] as $k) {
        $comparisons[$k] = $prev['headline'][$k] > 0 ? round(($cur['headline'][$k] - $prev['headline'][$k]) / $prev['headline'][$k] * 100, 1) : null;
    }
    $comparisons['gross_revenue'] = $comparisons['revenue'];
    $comparisons['gross_roas'] = $comparisons['roas'];
    $d['comparisons'] = $comparisons;

    $aiError = null;
    $notes = [$report['highlights'], $report['blockers'], $report['next_steps']];
    if (bodyGet('rewrite_ai', false)) {
        $narrative = monthlyNarrative($report['brand_name'], $report['period_start'], $report['period_end'], $d);
        $aiError = $narrative['error'];
        // A failed rewrite keeps the existing analysis rather than blanking it.
        if (!$aiError) {
            $d['ai'] = $narrative['ai'];
            $notes = [$narrative['highlights']['highlights'], $narrative['highlights']['blockers'], $narrative['highlights']['next_steps']];
        }
    }

    $h = $d['headline'];
    dbRun('UPDATE reports SET total_spend=?, total_conversions=?, total_revenue=?, overall_cpa=?, overall_roas=?, overall_aov=?, report_data=?, highlights=?, blockers=?, next_steps=? WHERE id=?',
        [$h['spend'], $h['conversions'], $h['revenue'], $h['cpa'], $h['roas'], $h['aov'], json_encode($d), $notes[0], $notes[1], $notes[2], $reportId]);
    auditLog($user['id'], $user['name'], 'REPORT_EDIT', "{$report['brand_name']} - monthly deck numbers edited ({$report['period_start']} to {$report['period_end']})");

    json_out(['ok' => true, 'report_data' => $d, 'ai_error' => $aiError]);
}

// POST save notes overrides
if ($method === 'POST' && $action === 'save_notes') {
    $id = bodyGet('id', '');
    $hl = bodyGet('highlights', '');
    $bl = bodyGet('blockers', '');
    $ns = bodyGet('next_steps', '');
    
    if (!$id) json_err('Report ID required');
    
    $report = dbGet('SELECT r.brand_id, b.slug FROM reports r JOIN brands b ON b.id = r.brand_id WHERE r.id=?', [$id]);
    if (!$report || !canAccessBrand($user, $report['slug'])) json_err('Access denied', 403);
    
    dbRun('UPDATE reports SET highlights=?, blockers=?, next_steps=? WHERE id=?', [$hl, $bl, $ns, $id]);
    json_out(['ok' => true]);
}

// POST rewrite a weekly report's highlights / next steps from its saved numbers (replaces any edits)
if ($method === 'POST' && $action === 'regen_notes') {
    set_time_limit(120);
    $id = bodyGet('id', '');
    if (!$id) json_err('Report ID required');

    $report = dbGet('SELECT r.*, b.slug, b.name AS brand_name FROM reports r JOIN brands b ON b.id = r.brand_id WHERE r.id=?', [$id]);
    if (!$report || !canAccessBrand($user, $report['slug'])) json_err('Access denied', 403);
    if ($report['report_type'] !== 'weekly') json_err('Only weekly report summaries are rewritten here');

    $data = json_decode($report['report_data'] ?? '{}', true) ?: [];
    $n = weeklyNarrative($report['brand_name'], $data);
    dbRun('UPDATE reports SET highlights=?, blockers=?, next_steps=? WHERE id=?', [$n['highlights'], $n['blockers'], $n['next_steps'], $id]);
    json_out(['ok' => true, 'highlights' => $n['highlights'], 'blockers' => $n['blockers'], 'next_steps' => $n['next_steps'], 'ai_error' => $n['error']]);
}

// DELETE delete a report
if ($method === 'DELETE' && $action === 'delete') {
    $id = $_GET['id'] ?? '';
    if (!$id) json_err('Report ID required');
    
    $report = dbGet('SELECT r.brand_id, b.slug FROM reports r JOIN brands b ON b.id = r.brand_id WHERE r.id=?', [$id]);
    if (!$report || !canAccessBrand($user, $report['slug'])) json_err('Access denied', 403);
    
    dbRun('DELETE FROM reports WHERE id=?', [$id]);
    json_out(['ok' => true]);
}

json_err('Not found', 404);
