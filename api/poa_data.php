<?php
// What the POA knows about a store: totals from Shopify, Meta, GA4, Search Console and Clarity, kept in
// poa_data so that looking at a plan never asks those services for anything.
//   - A brand is pulled at most once a day, when someone opens it or presses Refresh.
//   - Work is split into parts of one to three short requests. The browser asks for one part at a time.
//   - One part runs at a time in the whole tool (a MySQL lock), under a 20 MB memory limit.
//   - Only totals are saved: no orders, names, emails or phone numbers.
require_once __DIR__ . '/shopify_ql.php';
require_once __DIR__ . '/poa_site.php';

const PD_HOUR = 3600;
// part => [needs, days between pulls]
const PD_PARTS = [
    'visits' => ['shopify', 1], 'pages' => ['shopify', 1], 'months' => ['shopify', 1], 'products' => ['shopify', 1], 'days' => ['shopify', 1],
    'carts' => ['shopify', 1], 'places' => ['shopify', 7], 'repeat' => ['shopify', 7], 'stock' => ['shopify', 7],
    'meta' => ['meta', 1], 'ga4' => ['ga4', 1], 'gsc' => ['gsc', 7], 'google' => ['gads', 1], 'clarity' => ['clarity', 1], 'site' => ['site', 7],
];
const PD_NAMES = ['visits' => 'visits and checkout', 'pages' => 'pages and traffic', 'months' => 'monthly sales', 'products' => 'products and discounts', 'days' => 'daily sales', 'carts' => 'abandoned carts',
    'places' => 'cities and states', 'repeat' => 'repeat customers', 'stock' => 'stock, returns and store search', 'meta' => 'Meta Ads', 'ga4' => 'Google Analytics', 'gsc' => 'Search Console', 'google' => 'Google Ads', 'clarity' => 'Clarity', 'site' => 'the website'];

/** One short request. Stops reading at 1 MB so that a huge answer can never fill the memory. */
function pdHttp(string $url, ?array $post = null, array $headers = [], int $wait = 25): array {
    if ($test = getenv('DATA_TEST_BASE')) $url = $test . '/' . preg_replace('#^https://#', '', $url);
    $body = ''; $link = '';
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_TIMEOUT => $wait, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_ENCODING => '', CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $post === null ? [] : ['Content-Type: application/json'], $headers),
        CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$body) { $body .= $d; return strlen($body) > 1048576 ? 0 : strlen($d); },
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$link) { if (stripos($h, 'link:') === 0) $link = $h; return strlen($h); }]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post));
    $ok = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if (!$ok) throw new RuntimeException(strlen($body) > 1048576 ? 'the answer was too large' : 'no answer');
    $j = json_decode($body, true);
    if ($code === 429) throw new RuntimeException('too many requests, it will try again later', 429);
    if ($code !== 200) { $m = $j['error']['message'] ?? $j['errors'] ?? ''; throw new RuntimeException("HTTP $code" . (is_string($m) && $m !== '' ? ': ' . mb_substr($m, 0, 160) : '')); }
    return [is_array($j) ? $j : [], preg_match('/<([^>]+)>;\s*rel="next"/', $link, $m) ? $m[1] : null];
}

/** Everything one pull needs: dates in India time and the brand's keys. */
function pdBrand(array $brand): array {
    $int = json_decode($brand['integrations_json'] ?? '{}', true) ?: []; $tz = new DateTimeZone('Asia/Kolkata');
    $d = fn(string $s) => (new DateTimeImmutable($s, $tz))->format('Y-m-d');
    $w = trim((string)(json_decode(dbGet('SELECT profile_json FROM poa_brand_profiles WHERE brand_id=?', [$brand['id']])['profile_json'] ?? '{}', true)['website'] ?? ''));
    return ['id' => $brand['id'], 'int' => $int, 'site' => $w === '' || preg_match('#^https?://#i', $w) ? $w : "https://$w", 'sub' => shopifyCleanSubdomain((string)($int['shopify_subdomain'] ?? '')),
        'to' => $d('-1 day'), 'from' => $d('-28 days'), 'pto' => $d('-29 days'), 'pfrom' => $d('-56 days'), 'from60' => $d('-60 days'), 'month6' => $d('first day of -5 months')];
}
function pdHas(array $b, string $need): bool {
    $i = $b['int'];
    return match ($need) {
        'shopify' => !empty($i['shopify_enabled']) && $b['sub'] !== '',
        'meta' => trim((string)($i['meta_ad_account_ids'] ?? '')) !== '' && trim((string)($i['meta_access_token'] ?? '')) !== '',
        'gads' => !empty($i['google_ads_enabled']) && trim((string)($i['google_ads_customer_id'] ?? '')) !== '',
        'ga4' => !empty($i['ga4_property_id']), 'gsc' => !empty($i['gsc_site_url']), 'clarity' => !empty($i['clarity_token']), 'site' => $b['site'] !== '', default => false };
}

/** Saved parts: part => ['data', 'at', 'tried', 'error'] */
function pdLoad(string $brandId): array {
    $out = [];
    foreach (dbAll('SELECT part,data_json,pulled_at,tried_at,error FROM poa_data WHERE brand_id=?', [$brandId]) as $r)
        $out[$r['part']] = ['data' => json_decode($r['data_json'] ?? '', true), 'at' => (int)$r['pulled_at'], 'tried' => (int)$r['tried_at'], 'error' => $r['error']];
    return $out;
}
/** Parts to pull now. A new day starts at midnight in India; a failed part waits 3 hours. Refresh waits 30 minutes. */
function pdDue(array $b, array $saved, bool $force = false): array {
    $day = fn(int $t) => intdiv($t + 19800, 86400); $now = time(); $due = [];
    foreach (PD_PARTS as $p => [$need, $days]) {
        if (!pdHas($b, $need)) continue;
        $s = $saved[$p] ?? null;
        if (!$s) { $due[] = $p; continue; }
        if ($s['tried'] > $now - ($s['error'] !== '' && !$force ? 3 * PD_HOUR : PD_HOUR / 2)) continue;
        if ($p === 'clarity' && $s['at'] && $day($now) === $day($s['at'])) continue;      // Clarity allows 10 requests a day
        if ($force || $s['error'] !== '' || $day($now) - $day($s['at']) >= $days) $due[] = $p;
    }
    return $due;
}

/** Pull one part and save it. A failure keeps the last good data and is noted beside it. */
function pdPull(array $b, string $part): void {
    $t = time(); $err = ''; $data = null;
    dbRun("INSERT INTO poa_data (brand_id,part,tried_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE tried_at=VALUES(tried_at)", [$b['id'], $part, $t]);
    try { $data = $part === 'google' ? pdGoogleAds($b) : ('pd' . ucfirst($part))($b); if (!$data) $err = 'nothing came back'; }
    catch (Throwable $e) { $err = mb_substr($e->getMessage(), 0, 300) ?: 'failed'; }
    if ($data && ($miss = pdMissed()) !== '') $data['missed'] = $miss;
    if ($data) dbRun('UPDATE poa_data SET data_json=?,pulled_at=?,error=? WHERE brand_id=? AND part=?', [json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), $t, '', $b['id'], $part]);
    else dbRun('UPDATE poa_data SET error=? WHERE brand_id=? AND part=?', [$err, $b['id'], $part]);
}

// ── Shopify ──────────────────────────────────────────────────
function pdToken(array $b): string {
    static $t = []; $x = $t[$b['id']] ??= shopifyAccessToken($b['id']);
    if (!empty($x['error'])) throw new RuntimeException('Shopify: ' . $x['error']);
    return $x['token'];
}
function pdQL(array $b, string $ql): array {
    [$j] = pdHttp("https://{$b['sub']}.myshopify.com/admin/api/" . SHOPIFYQL_API_VERSION . '/graphql.json',
        ['query' => 'query($q:String!){ shopifyqlQuery(query:$q){ tableData{ columns{ name } rows } parseErrors } }', 'variables' => ['q' => $ql]], ['X-Shopify-Access-Token: ' . pdToken($b)]);
    $r = parseShopifyQLResponse(200, json_encode($j));
    if (isset($r['error'])) throw new RuntimeException('Shopify: ' . $r['error']);
    return $r['rows'];
}
/** The same, when the part is still useful without it. What was missed is saved with the part and shown. */
function pdTry(array $b, string $ql): array { try { return pdQL($b, $ql); } catch (Throwable $e) { if ($e->getCode() === 429) throw $e; pdMissed($e->getMessage()); return []; } }
function pdMissed(?string $m = null): string { static $l = []; if ($m === null) { $o = implode('; ', array_unique($l)); $l = []; return mb_substr($o, 0, 300); } $l[] = $m; return ''; }
const PD_FUNNEL = 'sessions, sessions_with_cart_additions, sessions_that_reached_checkout, sessions_that_completed_checkout';
function pdFunnel(array $r): array { return ['visits' => (int)($r['sessions'] ?? 0), 'cart' => (int)($r['sessions_with_cart_additions'] ?? 0), 'checkout' => (int)($r['sessions_that_reached_checkout'] ?? 0), 'bought' => (int)($r['sessions_that_completed_checkout'] ?? 0)]; }
/** rows => label => funnel, leaving out rows too small to say anything */
function pdBy(array $rows, string $key, int $min = 10): array {
    $o = [];
    foreach ($rows as $r) { $k = mb_substr(trim((string)($r[$key] ?? '')), 0, 120) ?: 'Unknown'; $f = pdFunnel($r); if ($f['visits'] >= $min) $o[$k] = $f; }
    return $o;
}

function pdVisits(array $b): array {
    $now = pdQL($b, 'FROM sessions SHOW ' . PD_FUNNEL . " SINCE {$b['from']} UNTIL {$b['to']}");
    $was = pdTry($b, 'FROM sessions SHOW ' . PD_FUNNEL . " SINCE {$b['pfrom']} UNTIL {$b['pto']}");
    $dev = pdTry($b, 'FROM sessions SHOW ' . PD_FUNNEL . " GROUP BY session_device_type SINCE {$b['from']} UNTIL {$b['to']} ORDER BY sessions DESC LIMIT 10");
    return ['from' => $b['from'], 'to' => $b['to'], 'now' => pdFunnel($now[0] ?? []), 'before' => pdFunnel($was[0] ?? []), 'device' => pdBy($dev, 'session_device_type')];
}
function pdPages(array $b): array {
    $p = pdQL($b, 'FROM sessions SHOW ' . PD_FUNNEL . " GROUP BY landing_page_path SINCE {$b['from']} UNTIL {$b['to']} ORDER BY sessions DESC LIMIT 25");
    $s = pdTry($b, 'FROM sessions SHOW ' . PD_FUNNEL . " GROUP BY referrer_source, referrer_name SINCE {$b['from']} UNTIL {$b['to']} ORDER BY sessions DESC LIMIT 20");
    foreach ($s as &$r) $r['k'] = trim(implode(': ', array_unique(array_filter([(string)($r['referrer_source'] ?? ''), (string)($r['referrer_name'] ?? '')]))));
    return ['pages' => pdBy($p, 'landing_page_path'), 'sources' => pdBy($s, 'k')];
}
function pdSales(array $r): array {
    $o = (int)($r['orders'] ?? 0); $s = round((float)($r['total_sales'] ?? 0));
    return ['orders' => $o, 'sales' => $s, 'aov' => round((float)($r['average_order_value'] ?? 0)) ?: ($o ? round($s / $o) : 0)];
}
function pdMonths(array $b): array {
    $m = pdQL($b, "FROM sales SHOW orders, total_sales, average_order_value, gross_sales, discounts, customers, returning_customers GROUP BY month SINCE {$b['month6']} UNTIL {$b['to']} ORDER BY month ASC LIMIT 12");
    $w = pdTry($b, "FROM sales SHOW orders, total_sales, average_order_value, customers GROUP BY new_or_returning_customer SINCE {$b['from']} UNTIL {$b['to']} LIMIT 5");
    $o = ['months' => [], 'who' => []];
    foreach ($m as $r) $o['months'][substr((string)$r['month'], 0, 7)] = pdSales($r) + ['gross' => round((float)$r['gross_sales']), 'discounts' => round(abs((float)$r['discounts'])), 'customers' => (int)$r['customers'], 'returning' => (int)$r['returning_customers']];
    foreach ($w as $r) $o['who'][strtolower((string)($r['new_or_returning_customer'] ?? ''))] = pdSales($r) + ['customers' => (int)($r['customers'] ?? 0)];
    return $o;
}
function pdProducts(array $b): array {
    $o = ['products' => [], 'codes' => []];
    foreach (pdQL($b, "FROM sales SHOW orders, total_sales, gross_sales, total_sales_reversals GROUP BY product_title SINCE {$b['from']} UNTIL {$b['to']} ORDER BY total_sales DESC LIMIT 15") as $r)
        if (($n = trim((string)($r['product_title'] ?? ''))) !== '') $o['products'][mb_substr($n, 0, 150)] = ['orders' => (int)$r['orders'], 'sales' => round((float)$r['total_sales']), 'gross' => round((float)$r['gross_sales']), 'returned' => round(abs((float)$r['total_sales_reversals']))];
    foreach (pdTry($b, "FROM sales SHOW orders, discounts, total_sales GROUP BY discount_code SINCE {$b['from']} UNTIL {$b['to']} ORDER BY orders DESC LIMIT 10") as $r)
        if (($n = trim((string)($r['discount_code'] ?? ''))) !== '') $o['codes'][mb_substr($n, 0, 60)] = ['orders' => (int)$r['orders'], 'discount' => round(abs((float)$r['discounts'])), 'sales' => round((float)$r['total_sales'])];
    return $o;
}
function pdDays(array $b): array {
    $o = [];
    foreach (pdQL($b, "FROM sales SHOW orders, total_sales GROUP BY day SINCE {$b['from60']} UNTIL {$b['to']} ORDER BY day ASC LIMIT 100") as $r) $o[substr((string)$r['day'], 0, 10)] = [(int)$r['orders'], round((float)$r['total_sales']), 0];
    foreach (pdTry($b, "FROM sessions SHOW sessions GROUP BY day SINCE {$b['from60']} UNTIL {$b['to']} ORDER BY day ASC LIMIT 100") as $r) { $d = substr((string)$r['day'], 0, 10); $o[$d] = [$o[$d][0] ?? 0, $o[$d][1] ?? 0, (int)$r['sessions']]; }
    return ['days' => $o];
}
/** Checkouts that were started and not finished. Contact details are only counted, never kept. */
function pdCarts(array $b): array {
    $o = ['from' => $b['from'], 'to' => $b['to'], 'left' => 0, 'value' => 0.0, 'reach' => 0, 'products' => [], 'partial' => false];
    $url = "https://{$b['sub']}.myshopify.com/admin/api/2025-01/checkouts.json?limit=30&created_at_min={$b['from']}T00:00:00%2B05:30&created_at_max={$b['to']}T23:59:59%2B05:30&fields=id,completed_at,total_price,email,phone,line_items";
    for ($i = 0; $url && $i < 15; $i++) {
        [$j, $url] = pdHttp($url, null, ['X-Shopify-Access-Token: ' . pdToken($b)]);
        foreach ($j['checkouts'] ?? [] as $c) {
            if (!empty($c['completed_at'])) continue;
            $o['left']++; $o['value'] += (float)($c['total_price'] ?? 0); if (!empty($c['email']) || !empty($c['phone'])) $o['reach']++;
            foreach ($c['line_items'] ?? [] as $l) { $n = mb_substr((string)($l['title'] ?? ''), 0, 150); $o['products'][$n] = ($o['products'][$n] ?? 0) + 1; }
        }
        unset($j); if ($url) usleep(500000);
    }
    $o['partial'] = (bool)$url; $o['value'] = round($o['value']); arsort($o['products']); $o['products'] = array_slice($o['products'], 0, 10, true);
    return $o;
}
function pdPlaces(array $b): array {
    $o = ['states' => [], 'cities' => []];
    foreach (['states' => 'shipping_region', 'cities' => 'shipping_city'] as $k => $d)
        foreach (($k === 'states' ? 'pdQL' : 'pdTry')($b, "FROM sales SHOW orders, total_sales GROUP BY $d SINCE {$b['pfrom']} UNTIL {$b['to']} ORDER BY orders DESC LIMIT 12") as $r)
            if (($n = trim((string)($r[$d] ?? ''))) !== '') $o[$k][mb_substr($n, 0, 80)] = [(int)$r['orders'], round((float)$r['total_sales'])];
    return $o;
}
function pdRepeat(array $b): array {
    $r = shopifyQlCohorts($b['sub'], '', $b['to'], 6, fn($q) => ['rows' => pdQL($b, $q)]);
    if (isset($r['error'])) throw new RuntimeException('Shopify: ' . $r['error']);
    return ['groups' => $r['rows']];
}
function pdStock(array $b): array {
    $o = ['pulled' => $b['to'], 'stock' => [], 'returns' => [], 'searches' => []];
    foreach (pdTry($b, "FROM inventory SHOW ending_inventory_units, inventory_units_sold, days_of_inventory_remaining GROUP BY product_title SINCE {$b['from']} UNTIL {$b['to']} ORDER BY inventory_units_sold DESC LIMIT 15") as $r)
        if (($n = trim((string)($r['product_title'] ?? ''))) !== '') $o['stock'][mb_substr($n, 0, 150)] = ['units' => (int)$r['ending_inventory_units'], 'sold' => (int)$r['inventory_units_sold'], 'days' => is_numeric($r['days_of_inventory_remaining'] ?? null) ? round((float)$r['days_of_inventory_remaining']) : null];
    foreach (pdTry($b, "FROM returns SHOW returned_quantity GROUP BY return_line_item_reason SINCE {$b['pfrom']} UNTIL {$b['to']} ORDER BY returned_quantity DESC LIMIT 8") as $r)
        if (($n = trim((string)($r['return_line_item_reason'] ?? ''))) !== '') $o['returns'][mb_substr($n, 0, 80)] = (int)$r['returned_quantity'];
    foreach (pdTry($b, "FROM searches SHOW searches GROUP BY search_query SINCE {$b['from']} UNTIL {$b['to']} ORDER BY searches DESC LIMIT 15") as $r)
        if (($n = trim((string)($r['search_query'] ?? ''))) !== '') $o['searches'][mb_substr($n, 0, 80)] = (int)$r['searches'];
    return $o;
}

// ── Meta ─────────────────────────────────────────────────────
/** The same purchases come back under several overlapping names, so one is chosen, never added up. */
function pdBought(array $list): float {
    $by = []; foreach ($list as $a) $by[$a['action_type'] ?? ''] = (float)($a['value'] ?? 0);
    foreach (['omni_purchase', 'purchase', 'offsite_conversion.fb_pixel_purchase'] as $t) if (isset($by[$t])) return $by[$t];
    return 0.0;
}
function pdMeta(array $b): array {
    $o = ['from' => $b['from'], 'to' => $b['to'], 'campaigns' => [], 'people' => [], 'states' => []]; $range = urlencode(json_encode(['since' => $b['from'], 'until' => $b['to']]));
    foreach (array_slice(array_filter(array_map('trim', explode(',', $b['int']['meta_ad_account_ids']))), 0, 3) as $a) {
        $a = str_starts_with($a, 'act_') ? $a : "act_$a";
        foreach (['campaigns' => ['campaign', ''], 'people' => ['account', 'age,gender'], 'states' => ['account', 'region']] as $k => [$level, $by]) {
            [$j] = pdHttp("https://graph.facebook.com/v21.0/$a/insights?level=$level&fields=" . ($k === 'campaigns' ? 'campaign_name,' : '') . "spend,impressions,clicks,actions,action_values&time_range=$range&limit=60&use_unified_attribution_setting=true" . ($by ? "&breakdowns=$by" : ''),
                null, ['Authorization: Bearer ' . trim($b['int']['meta_access_token'])]);
            foreach ($j['data'] ?? [] as $r) {
                $n = mb_substr($k === 'campaigns' ? ($r['campaign_name'] ?? '') : ($k === 'people' ? trim(($r['gender'] ?? '') . ' ' . ($r['age'] ?? '')) : ($r['region'] ?? '')), 0, 120); $x = $o[$k][$n] ?? [0, 0, 0, 0];
                $o[$k][$n] = [round($x[0] + (float)($r['spend'] ?? 0)), round($x[1] + pdBought($r['action_values'] ?? [])), (int)($x[2] + pdBought($r['actions'] ?? [])), $x[3] + (int)($r['clicks'] ?? 0)];
            }
        }
    }
    foreach (['campaigns' => 25, 'people' => 14, 'states' => 10] as $k => $n) { uasort($o[$k], fn($x, $y) => $y[0] <=> $x[0]); $o[$k] = array_slice($o[$k], 0, $n, true); }
    return $o;
}

// ── Google and Clarity ───────────────────────────────────────
function pdGoogle(): string {
    static $t = null; if ($t) return $t;
    [$id, $s, $r] = [getSetting('google_client_id'), getSetting('google_client_secret'), getSetting('google_refresh_token')];
    if (!$id || !$s || !$r) throw new RuntimeException('the shared Google account is not connected');
    [$j] = pdHttp('https://oauth2.googleapis.com/token', ['client_id' => $id, 'client_secret' => $s, 'refresh_token' => $r, 'grant_type' => 'refresh_token']);
    return $t = $j['access_token'] ?? throw new RuntimeException('the shared Google account is not connected');
}
/** Google Ads: the campaigns of the last 90 days, the money by kind of campaign, and every kind that ever ran. */
function pdGoogleAds(array $b): array {
    $id = preg_replace('/\D/', '', (string)$b['int']['google_ads_customer_id']); $mcc = preg_replace('/\D/', '', (string)($b['int']['google_ads_mcc_id'] ?? '')) ?: $id; $from = date('Y-m-d', strtotime($b['to'] . ' -89 days'));
    $ask = fn(string $q) => pdHttp("https://googleads.googleapis.com/v25/customers/$id/googleAds:search", ['query' => $q], ['Authorization: Bearer ' . pdGoogle(), 'developer-token: ' . getSetting('google_developer_token'), "login-customer-id: $mcc"])[0]['results'] ?? [];
    $kind = fn($r) => ucwords(strtolower(str_replace('_', ' ', $r['campaign']['advertisingChannelType'] ?? 'Unknown'))); $o = ['from' => $from, 'to' => $b['to'], 'campaigns' => [], 'types' => [], 'ever' => []];
    foreach ($ask("SELECT campaign.name, campaign.status, campaign.advertising_channel_type, metrics.cost_micros, metrics.conversions, metrics.conversions_value FROM campaign WHERE segments.date BETWEEN '$from' AND '{$b['to']}' AND metrics.cost_micros > 0 ORDER BY metrics.cost_micros DESC LIMIT 25") as $r) {
        $m = $r['metrics'] ?? []; $x = [round((float)($m['costMicros'] ?? 0) / 1e6), round((float)($m['conversionsValue'] ?? 0)), round((float)($m['conversions'] ?? 0))]; $k = $kind($r); $t = $o['types'][$k] ?? [0, 0, 0];
        $o['campaigns'][mb_substr((string)($r['campaign']['name'] ?? ''), 0, 120)] = [...$x, $k, ($r['campaign']['status'] ?? '') === 'ENABLED']; $o['types'][$k] = [$t[0] + $x[0], $t[1] + $x[1], $t[2] + $x[2]];
    }
    foreach ($ask('SELECT campaign.advertising_channel_type, metrics.cost_micros FROM campaign WHERE metrics.cost_micros > 0 LIMIT 300') as $r) $o['ever'][$kind($r)] = 1;
    $o['ever'] = array_keys($o['ever']); return $o;
}
function pdGa4(array $b): array {
    $ask = function (array $dims, array $mets, int $limit) use ($b) {
        [$j] = pdHttp("https://analyticsdata.googleapis.com/v1beta/properties/{$b['int']['ga4_property_id']}:runReport", ['dateRanges' => [['startDate' => $b['from'], 'endDate' => $b['to']]],
            'dimensions' => array_map(fn($d) => ['name' => $d], $dims), 'metrics' => array_map(fn($m) => ['name' => $m], $mets), 'limit' => $limit, 'orderBys' => [['metric' => ['metricName' => $mets[0]], 'desc' => true]]], ['Authorization: Bearer ' . pdGoogle()]);
        $o = []; foreach ($j['rows'] ?? [] as $r) $o[mb_substr(implode(' / ', array_column($r['dimensionValues'], 'value')), 0, 150)] = array_map(fn($v) => round((float)$v, 1), array_column($r['metricValues'], 'value'));
        return $o;
    };
    return ['from' => $b['from'], 'to' => $b['to'], 'products' => $ask(['itemName'], ['itemsViewed', 'itemsAddedToCart', 'itemsPurchased'], 15), 'channels' => $ask(['sessionDefaultChannelGroup'], ['sessions', 'ecommercePurchases', 'purchaseRevenue'], 12)];
}
function pdGsc(array $b): array {
    $g = preg_replace(['#^https?://(sc-domain:)#i', '#^:#'], ['$1', 'sc-domain:'], str_ireplace('%3a', ':', trim($b['int']['gsc_site_url']))); $o = ['from' => $b['from'], 'to' => $b['to']];
    foreach (['queries' => ['query', 60], 'pages' => ['page', 20]] as $k => [$d, $n]) {
        [$j] = pdHttp('https://www.googleapis.com/webmasters/v3/sites/' . urlencode($g) . '/searchAnalytics/query', ['startDate' => $b['from'], 'endDate' => $b['to'], 'dimensions' => [$d], 'rowLimit' => $n], ['Authorization: Bearer ' . pdGoogle()]);
        $o[$k] = []; foreach ($j['rows'] ?? [] as $r) $o[$k][mb_substr((string)$r['keys'][0], 0, 150)] = [(int)$r['clicks'], (int)$r['impressions'], round((float)$r['position'], 1)];
    }
    return $o;
}
/** Clarity only answers for the last 1 to 3 days, so each day is added to what is saved, up to 35 days. */
function pdClarity(array $b): array {
    $old = dbGet("SELECT data_json,pulled_at FROM poa_data WHERE brand_id=? AND part='clarity'", [$b['id']]); $days = json_decode($old['data_json'] ?? '', true)['days'] ?? [];
    $n = $old && $old['pulled_at'] ? max(1, min(3, (int)round((time() - $old['pulled_at']) / 86400))) : 3;
    $days[gmdate('Y-m-d', time() + 19800)] = pdClarityDay($b['int']['clarity_token'], $n);
    ksort($days); return ['days' => array_slice($days, -35, null, true)];
}
/** page => [visits, rage clicks, dead clicks, script errors, scroll %] */
function pdClarityDay(string $token, int $n): array {
    [$j] = pdHttp("https://www.clarity.ms/export-data/api/v1/project-live-insights?numOfDays=$n&dimension1=URL", null, ['Authorization: Bearer ' . trim($token), 'Content-Type: application/json']);
    $at = ['traffic' => 0, 'rageclickcount' => 1, 'deadclickcount' => 2, 'scripterrorcount' => 3, 'scrolldepth' => 4]; $p = [];
    foreach ($j as $m) {
        $i = $at[strtolower(preg_replace('/[^a-z]/i', '', (string)($m['metricName'] ?? '')))] ?? null; if ($i === null) continue;
        foreach ($m['information'] ?? [] as $r) {
            $u = parse_url((string)($r['Url'] ?? $r['URL'] ?? ''), PHP_URL_PATH) ?: ''; if ($u === '') continue; $u = mb_substr($u, 0, 120);
            $p[$u] ??= [0, 0, 0, 0, 0]; $v = (float)($i === 0 ? ($r['totalSessionCount'] ?? 0) - ($r['totalBotSessionCount'] ?? 0) : ($i === 4 ? ($r['averageScrollDepth'] ?? 0) : ($r['subTotal'] ?? 0)));
            $p[$u][$i] = $i === 4 ? max($p[$u][4], round($v)) : $p[$u][$i] + (int)$v;
        }
    }
    uasort($p, fn($x, $y) => $y[0] <=> $x[0]); return array_slice($p, 0, 15, true);
}

// ── What the numbers say ─────────────────────────────────────
function pdRs(float $n): string { $s = (string)round($n); if (strlen($s) > 3) $s = preg_replace('/\B(?=(\d{2})+$)/', ',', substr($s, 0, -3)) . ',' . substr($s, -3); return '₹' . $s; }
function pdPct(float $a, float $b): float { return $b > 0 ? round($a / $b * 100, 1) : 0.0; }

/**
 * Findings worked out from the saved numbers, biggest money effect first. No AI here: each line is arithmetic
 * on saved totals, so a plan can quote it. impact is an estimate for four weeks, or 0 when it can't be worked out.
 */
function pdFindings(array $s): array {
    $d = fn(string $p) => $s[$p]['data'] ?? []; $f = []; $v = $d('visits'); $n = $v['now'] ?? null; $who = $d('months')['who'] ?? [];
    $orders = array_sum(array_column($who, 'orders')); $sales = array_sum(array_column($who, 'sales')); $aov = $orders ? $sales / $orders : 0;
    $add = function (string $key, string $area, string $title, string $number, string $fix, float $impact = 0) use (&$f) { $f[] = compact('key', 'area', 'title', 'number', 'fix') + ['impact' => round($impact)]; };
    if ($n && $n['visits'] >= 200) {
        $lost = $n['checkout'] - $n['bought'];
        if ($n['checkout'] >= 20 && pdPct($n['bought'], $n['checkout']) < 50) $add('checkout', 'Website', 'People leave at checkout', "{$n['checkout']} reached checkout, {$n['bought']} bought (" . pdPct($n['bought'], $n['checkout']) . '%). ' . "$lost left.", 'Test the checkout on a phone: total cost shown early, COD and UPI, delivery charge, number of steps', $n['checkout'] * 0.1 * $aov);
        if (pdPct($n['cart'], $n['visits']) < 5) $add('cart', 'Website', 'Few visitors add to cart', "{$n['cart']} of {$n['visits']} visits (" . pdPct($n['cart'], $n['visits']) . '%).', 'Answer the main doubt at the top of the product page: how it works, price per use, reviews', $n['cart'] ? $n['visits'] * 0.01 * ($n['bought'] / $n['cart']) * $aov : 0);
        $w = $v['before'] ?? null;
        if ($w && $w['visits'] >= 200 && $w['bought'] >= 10) { $c1 = pdPct($n['bought'], $n['visits']); $c0 = pdPct($w['bought'], $w['visits']); if ($c1 < $c0 * 0.85) $add('drop', 'Website', 'Fewer visits turn into orders than before', "$c1% now, $c0% in the four weeks before.", 'Check what changed: ads, offer, price, page or stock', $n['visits'] * ($c0 - $c1) / 100 * $aov); }
        $avg = $n['bought'] / $n['visits'];
        foreach (['pages' => ['page', 'Website', 'A busy page sells little'], 'sources' => ['source', 'Traffic', 'A traffic source sells little']] as $k => [$key, $area, $title]) { $i = 0;
            foreach ($d('pages')[$k] ?? [] as $name => $x) if ($x['visits'] >= max(150, $n['visits'] * 0.05) && $x['bought'] / $x['visits'] < $avg * 0.5 && $i++ < 2)
                $add("$key:$name", $area, $title, "$name: {$x['visits']} visits, {$x['bought']} orders (" . pdPct($x['bought'], $x['visits']) . '%). Store average ' . round($avg * 100, 1) . '%.', $key === 'page' ? 'Match the page to the ad and put one clear product and button first' : 'Send this traffic to a better page, or spend less on it', ($avg - $x['bought'] / $x['visits']) * $x['visits'] * $aov); }
        $m = $v['device'] ?? []; $mob = $desk = null; foreach ($m as $k => $x) { if (stripos($k, 'mobile') !== false) $mob = $x; if (stripos($k, 'desktop') !== false) $desk = $x; }
        if ($mob && $desk && $mob['visits'] >= 200 && $desk['visits'] >= 100 && $desk['bought'] >= 5 && $mob['bought'] / $mob['visits'] < $desk['bought'] / $desk['visits'] * 0.6) $add('mobile', 'Website', 'Phones sell less than computers', 'Phone ' . pdPct($mob['bought'], $mob['visits']) . '%, computer ' . pdPct($desk['bought'], $desk['visits']) . '%.', 'Fix the phone version first: speed, sticky buy button, short page');
    }
    $c = $d('meta')['campaigns'] ?? []; $dead = array_filter($c, fn($x, $k) => $x[0] >= 500 && $x[2] === 0 && !preg_match('/lead/i', $k), ARRAY_FILTER_USE_BOTH);   // lead campaigns are not meant to bring orders
    if ($dead) $add('waste', 'Ads', 'Ads that brought no orders', pdRs(array_sum(array_column($dead, 0))) . ' spent on ' . count($dead) . ' campaign' . (count($dead) > 1 ? 's' : '') . ' with no orders: ' . implode(', ', array_slice(array_keys($dead), 0, 3)) . '.', 'Stop them, or restart with the hook and page of the best campaign', array_sum(array_column($dead, 0)));
    $good = array_filter($c, fn($x) => $x[2] >= 3 && $x[0] > 0); uasort($good, fn($a, $b) => $b[1] / $b[0] <=> $a[1] / $a[0]);
    if ($good) { $k = array_key_first($good); $x = $good[$k]; $add('best', 'Ads', 'Best campaign to build on', "$k: " . pdRs($x[0]) . " spent, {$x[2]} orders, " . round($x[1] / $x[0], 1) . 'x in Meta.', 'Make new versions of this idea before testing a new one'); }
    $a = $d('carts'); if (($a['left'] ?? 0) >= 5) $add('carts', 'Retention', 'Unfinished checkouts to win back', "{$a['left']} unfinished checkouts worth " . pdRs($a['value']) . ". {$a['reach']} left an email or phone.", 'Send 3 messages: after 1 hour, 24 hours and 3 days', $a['reach'] / max(1, $a['left']) * $a['value'] * 0.1);
    if ($orders >= 20) { $r = $who['returning'] ?? null; $nw = $who['new'] ?? null; $share = pdPct($r['orders'] ?? 0, $orders);
        if ($share < 20) $add('repeat', 'Retention', 'Few customers come back', ($r['orders'] ?? 0) . " of $orders orders came from returning customers ($share%)." . ($r && $r['orders'] >= 3 ? ' They spend ' . pdRs($r['aov']) . ' an order, new customers ' . pdRs($nw['aov'] ?? 0) . '.' : ''), 'Ask for the second order at the right time after the first', $orders * 0.05 * $aov); }
    foreach ($d('products')['products'] ?? [] as $k => $x) if ($x['gross'] > 0 && $x['orders'] >= 10 && $x['returned'] / $x['gross'] > 0.12) $add("returns:$k", 'Products', 'A product comes back often', "$k: " . pdRs($x['returned']) . ' returned or cancelled out of ' . pdRs($x['gross']) . ' (' . pdPct($x['returned'], $x['gross']) . '%).', 'Find the reason and answer it on the page before purchase', $x['returned'] * 0.3);
    foreach ($d('stock')['stock'] ?? [] as $k => $x) if ($x['sold'] >= 5 && $x['units'] >= 0 && $x['days'] !== null && $x['days'] <= 21) $add("stock:$k", 'Products', 'Stock may run out', "$k: {$x['units']} left, about {$x['days']} days at this pace.", 'Confirm the restock date before spending more on it');
    foreach ($d('ga4')['products'] ?? [] as $k => $x) if ($x[0] >= 200 && $x[1] / $x[0] < 0.02) { $add("view:$k", 'Products', 'A product is viewed but not added to cart', "$k: " . (int)$x[0] . ' views, ' . (int)$x[1] . ' added to cart (' . pdPct($x[1], $x[0]) . '%).', 'Improve its first photo, price display and main message'); break; }
    $i = 0; foreach ($d('gsc')['queries'] ?? [] as $k => $x) if ($x[2] > 4 && $x[2] <= 20 && $x[1] >= 50 && $i++ < 3) $add("search:$k", 'Search', 'People search this, but we rank low', "\"$k\": seen {$x[1]} times, {$x[0]} clicks, position {$x[2]}.", 'Add a page or section that answers this search');
    $cl = []; foreach ($d('clarity')['days'] ?? [] as $day) foreach ($day as $u => $x) { $cl[$u] ??= [0, 0, 0]; foreach ([0, 1, 2] as $j) $cl[$u][$j] += $x[$j]; }
    uasort($cl, fn($x, $y) => $y[1] + $y[2] <=> $x[1] + $x[2]); foreach (array_slice($cl, 0, 2, true) as $u => $x) if ($x[1] + $x[2] >= 20) $add("clicks:$u", 'Website', 'Clicks that do nothing or annoy people', "$u: {$x[1]} rage clicks and {$x[2]} dead clicks in {$x[0]} visits.", 'Watch 5 recordings of this page in Clarity and fix what they tap');
    // Faults that cost trust come before search details; each kind is listed once.
    $w = $d('site')['faults'] ?? []; $top = fn($x) => preg_match('/review|timer|does not open/i', $x['title']) ? 0 : 1; usort($w, fn($x, $y) => $top($x) <=> $top($y)); $had = [];
    foreach ($w as $x) { if (isset($had[$x['title']])) continue; $had[$x['title']] = 1; $add('site:' . $x['title'], 'Website', $x['title'], "{$x['page']}: {$x['saw']}.", $x['fix']); }
    foreach (pdSurges($d('days')['days'] ?? []) as $x) $add('surge:' . $x['day'], 'Sales', $x['up'] ? 'Sudden jump in sales' : 'Sudden drop in sales', $x['text'], $x['up'] ? 'Find what caused it and repeat it' : 'Find what changed that day');
    usort($f, fn($a, $b) => $b['impact'] <=> $a['impact']);
    return $f;
}
/** Days far from the two weeks before them. */
function pdSurges(array $days): array {
    $k = array_keys($days); $o = [];
    for ($i = 14; $i < count($k); $i++) {
        $w = array_map(fn($x) => $days[$x][1], array_slice($k, $i - 14, 14)); $avg = array_sum($w) / 14; if ($avg < 500) continue;
        $sd = sqrt(array_sum(array_map(fn($x) => ($x - $avg) ** 2, $w)) / 14); $x = $days[$k[$i]]; $up = $x[1] > $avg * 2 && $x[1] > $avg + 2.5 * $sd; $down = $x[1] < $avg * 0.2 && $avg - $x[1] > 1.5 * $sd;
        if ($up || $down) $o[] = ['day' => $k[$i], 'up' => $up, 'by' => abs($x[1] - $avg), 'text' => date('j M', strtotime($k[$i])) . ': ' . pdRs($x[1]) . " from {$x[0]} orders and {$x[2]} visits. The two weeks before averaged " . pdRs($avg) . ' a day.'];
    }
    usort($o, fn($a, $b) => $b['by'] <=> $a['by']); return array_slice($o, 0, 2);
}

/** What a revenue target needs at today's numbers, and what the ad budget would bring. */
function pdReality(array $s, float $target, float $adBudget): ?array {
    $n = $s['visits']['data']['now'] ?? null; $who = $s['months']['data']['who'] ?? []; $orders = array_sum(array_column($who, 'orders')); $sales = array_sum(array_column($who, 'sales'));
    if (!$n || !$orders || !$n['visits'] || !$n['bought']) return null;
    $spend = array_sum(array_column($s['meta']['data']['campaigns'] ?? [], 0)); $aov = $sales / $orders; $need = (int)ceil($target / $aov); $o = ['sales' => round($sales), 'orders' => $orders, 'aov' => round($aov), 'need_orders' => $need, 'need_visits' => (int)round($need / ($n['bought'] / $n['visits']), -2), 'visits' => $n['visits'], 'spend' => round($spend)];
    if ($spend >= 1000 && $adBudget > 0) { $o['roas'] = round($sales / $spend, 2); $o['likely'] = round($adBudget * $sales / $spend, -3); }
    return $o;
}

const PD_LANG = ['Tamil Nadu' => 'Tamil', 'Puducherry' => 'Tamil', 'Pondicherry' => 'Tamil', 'Karnataka' => 'Kannada', 'Kerala' => 'Malayalam', 'Andhra Pradesh' => 'Telugu', 'Telangana' => 'Telugu', 'Maharashtra' => 'Marathi', 'West Bengal' => 'Bengali', 'Gujarat' => 'Gujarati', 'Punjab' => 'Punjabi', 'Odisha' => 'Odia',
    'Uttar Pradesh' => 'Hindi', 'Delhi' => 'Hindi', 'Haryana' => 'Hindi', 'Rajasthan' => 'Hindi', 'Madhya Pradesh' => 'Hindi', 'Bihar' => 'Hindi', 'Jharkhand' => 'Hindi', 'Uttarakhand' => 'Hindi', 'Chhattisgarh' => 'Hindi', 'Himachal Pradesh' => 'Hindi'];
/** Share of orders by the main language of the state: language => % */
function pdLanguages(array $s): array {
    $st = $s['places']['data']['states'] ?? []; $all = array_sum(array_column($st, 0)); $o = [];
    foreach ($st as $k => $x) if ($l = PD_LANG[$k] ?? null) $o[$l] = ($o[$l] ?? 0) + $x[0];
    arsort($o); return $all ? array_filter(array_map(fn($x) => (int)round($x / $all * 100), $o), fn($x) => $x >= 5) : [];
}

/** The numbers for the AI: short, already worked out, nothing personal. */
function pdFacts(array $s): array {
    $d = fn(string $p) => $s[$p]['data'] ?? []; $row = fn(array $x) => $x['visits'] . ' visits, ' . $x['cart'] . ' carts, ' . $x['checkout'] . ' checkouts, ' . $x['bought'] . ' orders';
    // Each campaign is judged against the average of all of them, so a plan cannot call a middling one a winner.
    $mc = $d('meta')['campaigns'] ?? []; $sell = array_filter($mc, fn($k) => !preg_match('/lead/i', $k), ARRAY_FILTER_USE_KEY); $sp = array_sum(array_column($sell, 0)); $avg = $sp > 0 ? array_sum(array_column($sell, 1)) / $sp : 0;
    $camp = []; foreach (array_slice($mc, 0, 12, true) as $k => $x) { $ret = $x[0] ? $x[1] / $x[0] : 0;
        $camp[$k] = pdRs($x[0]) . " spent, {$x[2]} orders, " . round($ret, 1) . 'x' . (!isset($sell[$k]) ? ', for leads' : ($x[0] < $sp * 0.03 || $avg <= 0 ? ', too small to judge' : ($ret >= $avg * 1.15 && $x[2] >= 10 ? ', strong' : ($ret < $avg * 0.8 ? ', weak' : ', average')))); }
    return array_filter([
        'period' => isset($d('visits')['from']) ? $d('visits')['from'] . ' to ' . $d('visits')['to'] : null,
        'findings' => array_map(fn($f) => ['area' => $f['area'], 'problem' => $f['title'], 'number' => $f['number'], 'possible_fix' => $f['fix']] + ($f['impact'] ? ['about_rupees_in_4_weeks' => $f['impact']] : []), array_slice(pdFindings($s), 0, 12)),
        'store' => isset($d('visits')['now']) ? $row($d('visits')['now']) : null, 'by_device' => array_map($row, $d('visits')['device'] ?? []), 'landing_pages' => array_map($row, array_slice($d('pages')['pages'] ?? [], 0, 8, true)), 'traffic' => array_map($row, array_slice($d('pages')['sources'] ?? [], 0, 8, true)),
        'months' => array_map(fn($m) => "{$m['orders']} orders, " . pdRs($m['sales']) . ', average ' . pdRs($m['aov']) . ", {$m['returning']} returning of {$m['customers']} customers", $d('months')['months'] ?? []),
        'new_and_returning' => array_map(fn($m) => "{$m['orders']} orders, average " . pdRs($m['aov']), $d('months')['who'] ?? []),
        'products_sold' => array_map(fn($p) => "{$p['orders']} orders, " . pdRs($p['sales']), array_slice($d('products')['products'] ?? [], 0, 8, true)), 'discount_codes' => array_map(fn($p) => "{$p['orders']} orders", $d('products')['codes'] ?? []),
        'carts_left_by_product' => array_slice($d('carts')['products'] ?? [], 0, 6, true), 'states' => array_map(fn($x) => "{$x[0]} orders", array_slice($d('places')['states'] ?? [], 0, 6, true)),
        'meta_campaigns' => $camp, 'google_ads_last_90_days' => array_map(fn($x) => pdRs($x[0]) . " spent, {$x[2]} orders, " . ($x[0] ? round($x[1] / $x[0], 1) : 0) . "x, {$x[3]}, " . ($x[4] ? 'running' : 'paused'), array_slice($d('google')['campaigns'] ?? [], 0, 8, true)), 'meta_buyers' => array_map(fn($x) => pdRs($x[0]) . " spent, {$x[2]} orders", array_slice(array_filter($d('meta')['people'] ?? [], fn($x) => $x[2] > 0), 0, 6, true)),
        'store_searches' => array_slice($d('stock')['searches'] ?? [], 0, 8, true), 'return_reasons' => $d('stock')['returns'] ?? [],
        'website_pages' => array_map(fn($p) => $p['text'], $d('site')['pages'] ?? []), 'website_faults' => $d('site')['faults'] ?? [],
        'google_searches' => array_map(fn($x) => "seen {$x[1]}, clicks {$x[0]}, position {$x[2]}", array_slice($d('gsc')['queries'] ?? [], 0, 10, true)),
    ]);
}

/** For the screen: what is saved, how old it is, and what it says. */
function pdOut(array $brand, float $target = 0, float $ads = 0): array {
    $b = pdBrand($brand); $s = pdLoad($brand['id']); $src = [];
    foreach (['shopify' => 'Shopify', 'meta' => 'Meta Ads', 'gads' => 'Google Ads', 'ga4' => 'Google Analytics', 'gsc' => 'Search Console', 'clarity' => 'Clarity', 'site' => 'Website'] as $k => $n) $src[$k] = [$n, pdHas($b, $k)];
    $err = []; foreach ($s as $p => $x) if ($x['error'] !== '' && isset(PD_NAMES[$p])) $err[PD_NAMES[$p]] = $x['error'];
    foreach ($s as $p => $x) if ($x['error'] === '' && !empty($x['data']['missed']) && isset(PD_NAMES[$p])) $err['Part of ' . PD_NAMES[$p]] = $x['data']['missed'];
    $at = array_filter(array_map(fn($x) => $x['at'], array_intersect_key($s, PD_PARTS)));
    return ['at' => $at ? max($at) : 0, 'due' => count(pdDue($b, $s)), 'sources' => $src, 'errors' => $err, 'findings' => pdFindings($s), 'reality' => pdReality($s, $target, $ads), 'languages' => pdLanguages($s),
        'show' => ['visits' => $s['visits']['data'] ?? null, 'months' => $s['months']['data'] ?? null, 'pages' => $s['pages']['data'] ?? null, 'products' => $s['products']['data'] ?? null, 'carts' => $s['carts']['data'] ?? null, 'repeat' => $s['repeat']['data'] ?? null, 'places' => $s['places']['data'] ?? null,
            'meta' => array_intersect_key($s['meta']['data'] ?? [], ['campaigns' => 1]), 'stock' => $s['stock']['data'] ?? null, 'gsc' => $s['gsc']['data'] ?? null, 'site' => isset($s['site']['data']['pages']) ? ['pages' => array_keys($s['site']['data']['pages']), 'faults' => $s['site']['data']['faults'], 'read' => $s['site']['data']['read']] : null]];
}
