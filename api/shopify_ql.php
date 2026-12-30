<?php
require_once __DIR__ . '/shopify_auth.php';
// ShopifyQL through the Admin GraphQL API: the same numbers Shopify's own Analytics screens show
// (Total sales, new customers, customers). Needs the store's access token to have the
// `read_reports` scope; without it every call returns ['error' => ...] and callers fall back.
//
// Checked against Yaara's Shopify reports (7–20 Dec 2026): the two daily queries below return
// exactly the dashboard's Total sales and new-customer counts, and daily new customers add up
// to the weekly figure.

const SHOPIFYQL_API_VERSION = '2026-10';

/**
 * Run one ShopifyQL query. Returns ['rows' => [ [column => value, ...], ... ]] or ['error' => msg].
 */
function shopifyQL(string $sub, string $token, string $ql): array {
    $ch = curl_init("https://{$sub}.myshopify.com/admin/api/" . SHOPIFYQL_API_VERSION . "/graphql.json");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["X-Shopify-Access-Token: {$token}", "Content-Type: application/json"]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'query' => 'query($q:String!){ shopifyqlQuery(query:$q){ tableData{ columns{ name } rows } parseErrors } }',
        'variables' => ['q' => $ql],
    ]));
    $resp = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($resp === false) return ['error' => 'could not reach Shopify (' . $curlErr . ')'];
    return parseShopifyQLResponse((int)$status, (string)$resp);
}

/** Turn a shopifyqlQuery HTTP response into ['rows' => [...]] or ['error' => msg]. */
function parseShopifyQLResponse(int $status, string $resp): array {
    $json = json_decode($resp, true);
    if ($status !== 200) {
        $msg = $json['errors'][0]['message'] ?? (is_string($json['errors'] ?? null) ? $json['errors'] : '');
        return ['error' => "HTTP {$status}" . ($msg !== '' ? ": {$msg}" : '')];
    }
    if (!empty($json['errors'])) return ['error' => (string)($json['errors'][0]['message'] ?? 'request refused')];

    $res = $json['data']['shopifyqlQuery'] ?? null;
    if (!$res) return ['error' => 'no ShopifyQL result'];
    if (!empty($res['parseErrors'])) return ['error' => 'query error: ' . implode('; ', (array)$res['parseErrors'])];

    $table = $res['tableData'] ?? null;
    $rows = $table['rows'] ?? [];
    if (is_string($rows)) $rows = json_decode($rows, true) ?: [];   // JSON scalar may arrive encoded
    $cols = array_map(fn($c) => $c['name'] ?? '', $table['columns'] ?? []);
    // Rows are objects keyed by column name; accept positional arrays too, just in case.
    $out = [];
    foreach ((array)$rows as $r) {
        if (is_array($r) && $cols && array_keys($r) === range(0, count($r) - 1)) {
            $r = array_combine(array_slice($cols, 0, count($r)), $r);
        }
        if (is_array($r)) $out[] = $r;
    }
    return ['rows' => $out];
}

/**
 * Per-day Total sales and new customers, as Shopify Analytics reports them.
 * Returns ['days' => ['YYYY-MM-DD' => ['sales' => float, 'new_cust' => int]]] or ['error' => msg].
 */
function shopifyDailyFromQL(string $sub, string $token, string $start, string $end): array {
    $sales = shopifyQL($sub, $token,
        "FROM sales SHOW total_sales GROUP BY day SINCE {$start} UNTIL {$end} ORDER BY day ASC LIMIT 1000");
    if (isset($sales['error'])) return $sales;
    $newc = shopifyQL($sub, $token,
        "FROM sales SHOW customers WHERE new_or_returning_customer = 'New' GROUP BY day SINCE {$start} UNTIL {$end} ORDER BY day ASC LIMIT 1000");
    if (isset($newc['error'])) return $newc;

    $days = [];
    for ($t = strtotime($start); $t <= strtotime($end); $t += 86400) {
        $days[date('Y-m-d', $t)] = ['sales' => 0.0, 'new_cust' => 0];
    }
    foreach ($sales['rows'] as $r) {
        $d = substr((string)($r['day'] ?? ''), 0, 10);
        if (isset($days[$d])) $days[$d]['sales'] = round((float)($r['total_sales'] ?? 0), 2);
    }
    foreach ($newc['rows'] as $r) {
        $d = substr((string)($r['day'] ?? ''), 0, 10);
        if (isset($days[$d])) $days[$d]['new_cust'] = (int)($r['customers'] ?? 0);
    }
    return ['days' => $days];
}

/**
 * Gross sales per day (price x quantity, before discounts, returns, tax and shipping), for the
 * Budget Tracker and the client reports. Asked separately so a problem here never costs the reports their Total sales.
 * Returns ['YYYY-MM-DD' => float] with every day of the range, or null when Shopify won't say.
 */
function shopifyDailyGrossFromQL(string $sub, string $token, string $start, string $end): ?array {
    $r = shopifyQL($sub, $token, "FROM sales SHOW gross_sales GROUP BY day SINCE {$start} UNTIL {$end} ORDER BY day ASC LIMIT 1000");
    return isset($r['error']) ? null : shopifyGrossRows($r['rows'], $start, $end);
}
function shopifyGrossRows(array $rows, string $start, string $end): array {
    $days = []; for ($t = strtotime($start); $t <= strtotime($end); $t = strtotime('+1 day', $t)) $days[date('Y-m-d', $t)] = 0.0;
    foreach ($rows as $x) { $d = substr((string)($x['day'] ?? ''), 0, 10); if (isset($days[$d])) $days[$d] = round((float)($x['gross_sales'] ?? 0), 2); }
    return $days;
}

/** The same from orders, for stores whose token can't read Shopify Analytics. Tax inside the price is taken out. */
function shopifyDailyGrossFromOrders(array $orders, string $start, string $end): array {
    $days = shopifyGrossRows([], $start, $end);
    foreach ($orders as $o) {
        $d = substr((string)($o['created_at'] ?? ''), 0, 10); if (!isset($days[$d])) continue;
        $v = (float)($o['total_line_items_price'] ?? 0); $tax = (float)($o['total_tax'] ?? 0); $net = (float)($o['total_price'] ?? 0) - $tax;
        if (!empty($o['taxes_included']) && $tax > 0 && $net > 0) $v /= 1 + $tax / $net;
        $days[$d] += $v;
    }
    return array_map(fn($v) => round($v, 2), $days);
}

/** Distinct customers who bought in a range (Shopify's "Customers"), or null if unavailable. */
function shopifyCustomersFromQL(string $sub, string $token, string $start, string $end): ?int {
    $r = shopifyQL($sub, $token, "FROM sales SHOW customers SINCE {$start} UNTIL {$end}");
    if (isset($r['error']) || empty($r['rows'])) return null;
    return (int)($r['rows'][0]['customers'] ?? 0);
}

/** A brand's Shopify store subdomain and a usable Admin API token, or null if not connected.
 *  Brands connected with a client ID and secret get a 24-hour token, renewed as needed. */
function brandShopifyCreds(string $brandId): ?array {
    $b = dbGet('SELECT integrations_json FROM brands WHERE id=?', [$brandId]);
    $int = json_decode($b['integrations_json'] ?? '{}', true) ?: [];
    $sub = trim($int['shopify_subdomain'] ?? '');
    if (empty($int['shopify_enabled']) || $sub === '') return null;
    $t = shopifyAccessToken($brandId);
    if (empty($t['token'])) return null;
    return ['sub' => $sub, 'token' => $t['token']];
}

/**
 * Fallback when ShopifyQL is not allowed: rebuild Shopify's "Total sales" per day from orders.
 * Total sales = what was charged (products after discounts + shipping + tax) on the day the order
 * was placed, minus reversals on the day they happen: a cancelled order is taken back in full on
 * its cancel date; a refund or return on any order is taken back on the refund date.
 *
 * $placed:   orders created in the range (fields: created_at, total_price, cancelled_at)
 * $changed:  orders updated in the range (fields: id, cancelled_at, total_price, refunds)
 */
function shopifyDailySalesFromOrders(array $placed, array $changed, string $start, string $end): array {
    $days = [];
    $inRange = fn($d) => $d !== '' && $d >= $start && $d <= $end;
    foreach ($placed as $o) {
        $d = substr((string)($o['created_at'] ?? ''), 0, 10);
        if (!$inRange($d)) continue;
        $days[$d] = ($days[$d] ?? 0) + (float)($o['total_price'] ?? 0);
    }
    foreach ($changed as $o) {
        $cancelDay = substr((string)($o['cancelled_at'] ?? ''), 0, 10);
        if ($cancelDay !== '') {
            // A cancellation reverses the whole order; its refund records are part of that same
            // reversal, so they are not subtracted again.
            if ($inRange($cancelDay)) $days[$cancelDay] = ($days[$cancelDay] ?? 0) - (float)($o['total_price'] ?? 0);
            continue;
        }
        foreach ($o['refunds'] ?? [] as $rf) {
            $d = substr((string)($rf['created_at'] ?? ''), 0, 10);
            if (!$inRange($d)) continue;
            $amt = 0.0;
            foreach ($rf['refund_line_items'] ?? [] as $li) {
                $amt += (float)($li['subtotal'] ?? 0) + (float)($li['total_tax'] ?? 0);
            }
            foreach ($rf['order_adjustments'] ?? [] as $adj) {
                // Shipping refunds are recorded as negative adjustments.
                if (($adj['kind'] ?? '') === 'shipping_refund') $amt += abs((float)($adj['amount'] ?? 0)) + abs((float)($adj['tax_amount'] ?? 0));
            }
            $days[$d] = ($days[$d] ?? 0) - $amt;
        }
    }
    ksort($days);
    return array_map(fn($v) => round($v, 2), $days);
}

/**
 * New people who entered their details at checkout in the range but did not order: Shopify's
 * abandoned checkouts with an email or phone, one per person, leaving out anyone who placed an
 * order in the range (they are counted as buyers) and anyone whose first-ever order is before the
 * range (they are not new). Returns an int, or null when Shopify would not give the data.
 */
function shopifyNewAbandoned(string $sub, string $token, string $start, string $end): ?int {
    $get = function (string $url) use ($token): ?array {
        $all = [];
        while ($url) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ["X-Shopify-Access-Token: {$token}"]);
            $head = '';
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($c, $h) use (&$head) { $head .= $h; return strlen($h); });
            $resp = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($status !== 200) return null;
            $json = json_decode((string)$resp, true) ?: [];
            $all = array_merge($all, $json['checkouts'] ?? $json['orders'] ?? []);
            $url = preg_match('/<([^>]+)>;\s*rel="next"/', $head, $m) ? $m[1] : null;
        }
        return $all;
    };
    $range = "created_at_min={$start}T00:00:00%2B05:30&created_at_max={$end}T23:59:59%2B05:30&limit=250";
    $base = "https://{$sub}.myshopify.com/admin/api/2025-01";
    $checkouts = $get("{$base}/checkouts.json?{$range}&fields=id,created_at,completed_at,email,phone,customer,billing_address,shipping_address");
    if ($checkouts === null) return null;
    $orders = $get("{$base}/orders.json?status=any&{$range}&fields=id,email,phone,customer");
    if ($orders === null) return null;

    $people = shopifyAbandonedPeople($checkouts, $orders);

    // Drop people who had ordered before the range (not new). Guests with no customer record have
    // no order history to check and count as new.
    $ids = array_values(array_filter(array_map(fn($p) => $p['customer_id'], $people)));
    $firstOrderAt = [];
    foreach (array_chunk($ids, 100) as $chunk) {
        $ch = curl_init("{$base}/graphql.json");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ["X-Shopify-Access-Token: {$token}", "Content-Type: application/json"]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
            'query' => 'query($ids:[ID!]!){ nodes(ids:$ids){ ... on Customer { legacyResourceId orders(first:1, sortKey:CREATED_AT){ nodes{ createdAt } } } } }',
            'variables' => ['ids' => array_map(fn($c) => "gid://shopify/Customer/{$c}", $chunk)],
        ]));
        $gql = json_decode((string)curl_exec($ch), true);
        curl_close($ch);
        if (!empty($gql['errors']) || !isset($gql['data']['nodes'])) return null;
        foreach ($gql['data']['nodes'] as $n) {
            if (empty($n['legacyResourceId'])) continue;
            $firstOrderAt[(string)$n['legacyResourceId']] = $n['orders']['nodes'][0]['createdAt'] ?? null;
        }
    }
    return shopifyCountNewAbandoned($people, $firstOrderAt, $start);
}

/** One entry per person who abandoned and did not order in the range: ['customer_id' => ?string]. */
function shopifyAbandonedPeople(array $checkouts, array $orders): array {
    $keys = function (array $x): array {
        $k = [];
        if (!empty($x['customer']['id'])) $k[] = 'c:' . $x['customer']['id'];
        $email = strtolower(trim((string)($x['email'] ?? $x['customer']['email'] ?? '')));
        if ($email !== '') $k[] = 'e:' . $email;
        $phone = $x['phone'] ?? $x['customer']['phone'] ?? $x['billing_address']['phone'] ?? $x['shipping_address']['phone'] ?? '';
        $digits = substr(preg_replace('/\D/', '', (string)$phone), -10);   // last 10 digits: +91 or not
        if (strlen($digits) === 10) $k[] = 'p:' . $digits;
        return $k;
    };
    $buyers = [];
    foreach ($orders as $o) foreach ($keys($o) as $k) $buyers[$k] = true;

    $people = [];   // person key => entry
    $alias = [];    // any key => person key, so one person with several checkouts counts once
    foreach ($checkouts as $c) {
        if (!empty($c['completed_at'])) continue;
        $ks = $keys($c);
        if (!$ks) continue;                                        // no details entered
        $bought = false;
        foreach ($ks as $k) if (isset($buyers[$k])) $bought = true;
        if ($bought) continue;
        $pk = null;
        foreach ($ks as $k) if (isset($alias[$k])) { $pk = $alias[$k]; break; }
        if ($pk === null) { $pk = $ks[0]; $people[$pk] = ['customer_id' => null]; }
        foreach ($ks as $k) $alias[$k] = $pk;
        if (!empty($c['customer']['id'])) $people[$pk]['customer_id'] = (string)$c['customer']['id'];
    }
    return array_values($people);
}

/** Count the people whose first-ever order is not before the range start (or who never ordered). */
function shopifyCountNewAbandoned(array $people, array $firstOrderAt, string $start): int {
    $n = 0;
    foreach ($people as $p) {
        $first = $p['customer_id'] !== null ? ($firstOrderAt[$p['customer_id']] ?? null) : null;
        if ($first !== null) {
            // GraphQL gives UTC; the week runs on India time.
            try { $day = (new DateTime((string)$first))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('Y-m-d'); }
            catch (Throwable $e) { $day = substr((string)$first, 0, 10); }
            if ($day < $start) continue;   // ordered before the range: returning, not new
        }
        $n++;
    }
    return $n;
}

// ── ORDER ATTRIBUTION ──
// One channel per order. Shopify Analytics can show several attribution models (last click,
// first click, any click, linear…); "any click" credits one order to every channel it touched,
// so channel rows add up to more than the store sold. The deck uses a single-touch model — last
// non-direct click, Shopify's default — so every order lands in exactly one row.

const SHOPIFY_PAID_CHANNELS = ['Meta Ads', 'Google Ads', 'Other Paid'];

/**
 * The channel one visit came from, or null when it carries no signal (a direct visit).
 * $v: a Shopify CustomerVisit (source, referrerUrl, landingPage, utmParameters{source,medium,campaign})
 *     or the order fallback ['landing' => landing_site, 'referrer' => referring_site].
 */
function shopifyVisitChannel(?array $v): ?string {
    if (!$v) return null;
    $landing = (string)($v['landingPage'] ?? $v['landing'] ?? '');
    $referrer = strtolower((string)($v['referrerUrl'] ?? $v['referrer'] ?? ''));
    $q = [];
    $qs = parse_url($landing, PHP_URL_QUERY);
    if ($qs === null && strpos($landing, '?') !== false) $qs = substr($landing, strpos($landing, '?') + 1);
    if ($qs) parse_str($qs, $q);
    $utm = $v['utmParameters'] ?? [];
    $src = strtolower(trim((string)($utm['source'] ?? $q['utm_source'] ?? '')));
    $med = strtolower(trim((string)($utm['medium'] ?? $q['utm_medium'] ?? '')));
    $cmp = strtolower(trim((string)($utm['campaign'] ?? $q['utm_campaign'] ?? '')));
    $shopSource = strtolower(trim((string)($v['source'] ?? '')));

    $paidMedium = (bool)preg_match('/^(cpc|ppc|paid|paidsocial|paid_social|paid-social|paid social|cpm|cpa|ad|ads|display|retargeting|remarketing|pmax|shopping_ads)$/', $med);
    $organicMedium = (bool)preg_match('/^(social|organic|referral|bio|link_in_bio|post|story|profile)$/', $med);
    $isMeta = (bool)preg_match('/^(fb|ig|an|msg|meta|facebook|instagram|threads)$|facebook|instagram/', $src);
    $isGoogle = (bool)preg_match('/google|youtube|^yt$/', $src);

    // WhatsApp, email and SMS go by source/medium first: a broadcast link is owned media even
    // when its UTM names a campaign.
    if (preg_match('/whatsapp|zingbot|wati|interakt|gallabox|aisensy|^wa$/', $src . ' ' . $med)) return 'WhatsApp';
    if (preg_match('/^(email|e-mail|newsletter|mail)$/', $med) || preg_match('/klaviyo|mailchimp|omnisend|sendinblue|brevo|^email$|shopify_email/', $src)) return 'Email';
    if ($med === 'sms' || preg_match('/^sms$|postscript|attentive/', $src)) return 'SMS';
    if ($med === 'push' || preg_match('/pushowl|onesignal|^push$/', $src)) return 'Push';

    if ($isMeta) {
        if ($paidMedium) return 'Meta Ads';
        if ($organicMedium) return 'Meta Organic';
        // No medium: an agency ad URL template names the campaign (and often utm_id / ad ids);
        // Shopify's own link-in-bio and profile links don't.
        if (($cmp !== '' && strpos($cmp, 'bio') === false) || isset($q['utm_id']) || isset($q['h_ad_id'])) return 'Meta Ads';
        return 'Meta Organic';
    }
    if (isset($q['gclid']) || isset($q['gbraid']) || isset($q['wbraid']) || isset($q['gad_source'])) return 'Google Ads';
    if ($isGoogle) return $paidMedium ? 'Google Ads' : 'Google Organic';
    if ($src !== '') return $paidMedium ? 'Other Paid' : 'Other';
    if (isset($q['fbclid'])) return 'Meta Organic';   // a link click from Facebook / Instagram without UTMs

    // No UTMs: the referring site, then what Shopify itself recorded as the source.
    $ref = $referrer . ' ' . $shopSource;
    if (preg_match('/instagram|facebook|fb\.com|threads\.net/', $ref)) return 'Meta Organic';
    if (preg_match('/google\.|google$|youtube/', $ref)) return 'Google Organic';
    if (preg_match('/bing\.|yahoo\.|duckduckgo|bing$|yahoo$/', $ref)) return 'Other Search';
    if (preg_match('/whatsapp|wa\.me/', $ref)) return 'WhatsApp';
    if (preg_match('/mail\.|outlook|gmail/', $ref)) return 'Email';
    if ($referrer !== '' && !preg_match('/myshopify\.com|shop\.app|checkout/', $referrer)) return 'Referral';
    return null;
}

/** Last non-direct click: the last visit's channel, else the first visit's, else Direct. */
function shopifyOrderChannel(?array $lastVisit, ?array $firstVisit): string {
    return shopifyVisitChannel($lastVisit) ?? shopifyVisitChannel($firstVisit) ?? 'Direct';
}

// ── SHOPIFY'S OWN REPORTS FOR THE MONTHLY DECK ──
// Each query below is the one Shopify's own admin screen runs (Growth → Attribution, the
// sessions funnel, Analytics → Customer cohort analysis), so the deck shows the numbers the
// brand sees in Shopify rather than our own re-working of order data. Checked against
// Hapli earth's admin for November 2026: channel rows add up to Total sales (₹3,00,306,
// 518 orders) exactly.

/**
 * Sales and orders per marketing channel, last non-direct click (Shopify's default model).
 * Every order lands in exactly one row, so rows add up to the store's Total sales.
 * 'gross' is the channel's gross sales, or null when Shopify won't give it.
 * Returns ['rows' => [['channel','traffic_type','sales','gross','orders'], ...]] or ['error' => msg].
 */
function shopifyQlAttribution(string $sub, string $token, string $start, string $end): array {
    $ask = fn(string $show) => shopifyQL($sub, $token,
        "FROM sales SHOW {$show} GROUP BY marketing_channel, traffic_type "
        . "WITH LAST_NON_DIRECT_CLICK_ATTRIBUTION SINCE {$start} UNTIL {$end} "
        . "ORDER BY total_sales__last_non_direct_click DESC LIMIT 500");
    $r = $ask('total_sales, gross_sales, orders');
    if (isset($r['error'])) $r = $ask('total_sales, orders');
    if (isset($r['error'])) return $r;
    $out = [];
    foreach ($r['rows'] as $row) {
        $pick = function (string $base) use ($row) {
            foreach ($row as $k => $v) if ($k === $base || strpos($k, $base . '__') === 0) return $v;
            return null;
        };
        $out[] = [
            // Shopify's API leaves the channel empty where its admin shows "Unattributed" (no visit to trace).
            'channel' => trim((string)($row['marketing_channel'] ?? '')),
            'traffic_type' => strtolower(trim((string)($row['traffic_type'] ?? 'unknown'))),
            'sales' => round((float)$pick('total_sales'), 2),
            'gross' => ($g = $pick('gross_sales')) === null ? null : round((float)$g, 2),
            'orders' => (int)$pick('orders'),
        ];
    }
    return ['rows' => $out];
}

/**
 * Put Shopify's channel rows into the deck's channels. Shopify's names are kept; three things
 * are folded so the client reads them correctly:
 *  - rows Shopify lists as "Unknown" whose name is one of this brand's Meta campaign or ad set
 *    names (links tagged utm_source=<campaign name>) count as Meta Ads, paid;
 *  - WhatsApp bots, email tools and payment pages get a plain name;
 *  - Unattributed stays its own row: Shopify had no visit to trace the order to.
 * $metaNames: Meta campaign / ad set / ad names (any case).
 */
function shopifyAttributionChannels(array $rows, array $metaNames): array {
    $known = [];
    foreach ($metaNames as $n) { $n = strtolower(trim((string)$n)); if ($n !== '') $known[$n] = true; }
    // The naming prefix the account uses ("df_he_" from "DF_HE_Sales_…"), from its campaigns.
    $prefixes = [];
    foreach (array_keys($known) as $n) {
        if (preg_match('/^([a-z0-9]+_[a-z0-9]+_)/', $n, $m)) $prefixes[$m[1]] = ($prefixes[$m[1]] ?? 0) + 1;
    }
    $prefixes = array_keys(array_filter($prefixes, fn($c) => $c >= 2));
    $agg = [];
    $metaFolded = ['orders' => 0, 'sales' => 0.0, 'rows' => 0];
    foreach ($rows as $r) {
        // Keep rows with negative sales (returns): Shopify counts them in Total sales.
        if ((int)$r['orders'] === 0 && abs((float)$r['sales']) < 0.005) continue;
        // The API gives internal names ("meta_ads", "google_ads", "direct"); the admin shows
        // "Meta Ads", "Google Ads", "Direct". Match on the spaced form, label with the admin's.
        $raw = (string)$r['channel'];
        $lc = strtolower(trim(str_replace('_', ' ', $raw)));
        $name = $raw !== '' && $raw === strtolower($raw) && !preg_match('/[0-9]/', $raw)
            ? ucwords($lc) : $raw;
        $type = $r['traffic_type'];
        if ($lc === '' || $lc === 'unattributed' || $type === 'unattributed') $lc = 'unattributed';
        $label = $name;
        $kind = $type === 'paid' ? 'paid' : ($type === 'direct' ? 'direct' : ($type === 'unattributed' ? 'unattributed' : 'organic'));
        $rawLc = strtolower(trim($raw)); // campaign names are matched as written (underscores kept)
        $isMetaName = $rawLc !== '' && isset($known[$rawLc]);
        foreach ($prefixes as $p) if ($rawLc !== '' && strpos($rawLc, $p) === 0) $isMetaName = true;
        if (preg_match('/^(meta ads|facebook ads|instagram ads)$/', $lc)) $isMetaName = true;
        if ($type === 'paid' && preg_match('/^(facebook|instagram|meta|messenger|audience network)$/', $lc)) $isMetaName = true;
        if ($isMetaName) {
            $label = 'Meta Ads'; $kind = 'paid';
            if ($lc !== 'meta ads') { // Shopify's own Meta Ads row is not a fold
                $metaFolded['orders'] += $r['orders']; $metaFolded['sales'] += $r['sales']; $metaFolded['rows']++;
            }
        } elseif (preg_match('/whatsapp|zingbot|wati|interakt|gallabox|aisensy/', $lc)) {
            $label = 'WhatsApp'; $kind = 'owned';
        } elseif (preg_match('/klaviyo|mailchimp|omnisend|gmail|email|newsletter/', $lc)) {
            $label = 'Email'; $kind = 'owned';
        } elseif (preg_match('/razorpay|gokwik|shiprocket|cashfree|payu|paytm|phonepe/', $lc)) {
            $label = 'Payment & checkout pages'; $kind = 'other';
        } elseif ($lc === 'unattributed') {
            $label = 'Not traceable'; $kind = 'unattributed';
        } elseif ($lc === 'unknown' || $type === 'unknown') {
            $label = $lc === 'unknown' ? 'Other sources' : $name; $kind = 'other';
        } elseif ((int)$r['orders'] === 0) {
            // Returns booked against a channel that brought no order this month: keep the
            // amount (it is in Total sales) but not as a channel row of its own.
            $label = 'Other sources'; $kind = 'other';
        } elseif ($type === 'paid') {
            $label = $name . (in_array($lc, ['meta ads', 'google ads'], true) ? '' : ' (paid)');
        } elseif ($type === 'direct' || $lc === 'direct') {
            $label = 'Direct'; $kind = 'direct';
        } elseif ($type === 'organic' && in_array($lc, ['instagram', 'facebook', 'youtube'], true)) {
            $label = $name . ' (organic)';
        } elseif ($type === 'organic' && in_array($lc, ['google', 'bing'], true)) {
            $label = ucfirst($lc) . ' Search (organic)';
        }
        $key = $label . '|' . $kind;
        if (!isset($agg[$key])) $agg[$key] = ['channel' => $label, 'kind' => $kind, 'orders' => 0, 'revenue' => 0.0, 'paid' => $kind === 'paid'];
        $agg[$key]['orders'] += $r['orders'];
        $agg[$key]['revenue'] = round($agg[$key]['revenue'] + $r['sales'], 2);
    }
    // Small "other" rows (one or two orders each) read as noise: fold them into one row.
    $out = []; $rest = ['channel' => 'Other sources', 'kind' => 'other', 'orders' => 0, 'revenue' => 0.0, 'paid' => false];
    foreach ($agg as $a) {
        if ($a['kind'] === 'other' && $a['orders'] <= 2) { $rest['orders'] += $a['orders']; $rest['revenue'] += $a['revenue']; continue; }
        $out[] = $a;
    }
    if ($rest['orders'] > 0 || abs($rest['revenue']) >= 0.005) { $rest['revenue'] = round($rest['revenue'], 2); $out[] = $rest; }
    usort($out, fn($a, $b) => $b['revenue'] <=> $a['revenue']);
    return ['channels' => $out, 'meta_folded' => $metaFolded];
}

/**
 * Shopify's store funnel: sessions, sessions that added to cart, reached checkout and
 * completed checkout. Returns the four counts or ['error' => msg].
 */
function shopifyQlFunnel(string $sub, string $token, string $start, string $end): array {
    $r = shopifyQL($sub, $token,
        "FROM sessions SHOW sessions, sessions_with_cart_additions, sessions_that_reached_checkout, "
        . "sessions_that_completed_checkout SINCE {$start} UNTIL {$end}");
    if (isset($r['error'])) return $r;
    $row = $r['rows'][0] ?? null;
    if (!$row || !(int)($row['sessions'] ?? 0)) return ['error' => 'no sessions recorded'];
    return [
        'basis' => 'shopify_sessions',
        'sessions' => (int)$row['sessions'],
        'cart' => (int)($row['sessions_with_cart_additions'] ?? 0),
        'checkout' => (int)($row['sessions_that_reached_checkout'] ?? 0),
        'purchase' => (int)($row['sessions_that_completed_checkout'] ?? 0),
    ];
}

/**
 * Shopify's customer cohort analysis (Analytics → Customer cohort analysis): for each month's new
 * customers (first order that month), the share who ordered again in month 0 (the same month),
 * 1, 2 … after. Six cohorts ending with $end's month.
 * The query is Shopify's own report query with only the range changed; its date range is
 * relative to today (startOfMonth(-Nm)), the form that report accepts.
 * Returns ['rows' => [['cohort_month','cohort_size','months'=>[0..5 => % or null]], ...]]
 * or ['error' => msg].
 */
function shopifyQlCohorts(string $sub, string $token, string $end, int $cohorts = 6, ?callable $ask = null): array {
    $endMonth = date('Y-m-01', strtotime($end));
    $back = (int)((date('Y') - date('Y', strtotime($endMonth))) * 12 + (date('n') - date('n', strtotime($endMonth))));
    if ($back < 0) $back = 0;
    $from = $back + $cohorts - 1;
    $untilExpr = $back === 0 ? 'today' : "endOfMonth(-{$back}m)";
    $r = ($ask ?? fn(string $q) => shopifyQL($sub, $token, $q))(
        "FROM customer_cohorts_monthly SHOW customer_cohorts_monthly_customers, "
        . "customer_cohorts_monthly_customers_customer_cohort_period_totals, "
        . "customer_cohorts_monthly_customers_periods_since_first_purchase_totals, "
        . "customer_cohorts_monthly_customers_totals, customer_cohorts_monthly_customer_retention_rate, "
        . "customer_cohorts_monthly_customer_retention_rate_periods_since_first_purchase_totals, "
        . "customer_cohorts_monthly_customer_retention_rate_totals, customer_cohorts_monthly_customers_in_cohort, "
        . "customer_cohorts_monthly_customers_in_cohort_periods_since_first_purchase_totals, "
        . "customer_cohorts_monthly_customer_retention_rate_customer_cohort_period_totals "
        . "WHERE customer_cohorts_monthly_periods_since_first_purchase BETWEEN -1 AND 5 "
        . "GROUP BY month, customer_cohorts_monthly_periods_since_first_purchase "
        . "HAVING customer_cohorts_monthly_periods_since_first_purchase >= 0 "
        . "SINCE startOfMonth(-{$from}m) UNTIL {$untilExpr} "
        . "ORDER BY month ASC, customer_cohorts_monthly_periods_since_first_purchase ASC");
    if (isset($r['error'])) return $r;
    $until = date('Y-m-t', strtotime($endMonth));
    $byMonth = []; $scaleVotes = 0;
    foreach ($r['rows'] as $row) {
        $m = substr((string)($row['month'] ?? ''), 0, 7);
        $p = $row['customer_cohorts_monthly_periods_since_first_purchase'] ?? null;
        if ($m === '' || $p === null || $p === '' || (int)$p < 0 || (int)$p > 5) continue;
        $p = (int)$p;
        if ($m > substr($until, 0, 7)) continue;
        if (!isset($byMonth[$m])) $byMonth[$m] = ['cohort_month' => $m, 'cohort_size' => 0, 'months' => array_fill(0, 6, null)];
        $size = (int)($row['customer_cohorts_monthly_customers_in_cohort'] ?? 0);
        if ($size > $byMonth[$m]['cohort_size']) $byMonth[$m]['cohort_size'] = $size;
        $periodStart = date('Y-m-01', strtotime($m . '-01 +' . $p . ' months'));
        if ($periodStart > $until) continue;   // that month has not happened yet
        $rate = (float)($row['customer_cohorts_monthly_customer_retention_rate'] ?? 0);
        $came = (float)($row['customer_cohorts_monthly_customers'] ?? 0);
        // Fraction or percentage? Compare with returning customers / cohort size in the same row.
        if ($size > 0 && $rate > 0) {
            $f = $came / $size;
            $scaleVotes += abs($rate - $f) < abs($rate - $f * 100) ? 1 : -1;
        }
        $byMonth[$m]['months'][$p] = $rate;
    }
    if (!$byMonth) return ['error' => 'no cohorts returned'];
    if ($scaleVotes === 0) {   // no counts to compare: rates all at or under 1 mean fractions
        $max = 0;
        foreach ($byMonth as $c) foreach ($c['months'] as $v) if ($v !== null && $v > $max) $max = $v;
        $scaleVotes = $max <= 1 ? 1 : -1;
    }
    $scale = $scaleVotes > 0 ? 100 : 1;
    foreach ($byMonth as &$c) foreach ($c['months'] as &$v) if ($v !== null) $v = round($v * $scale, 2);
    unset($c, $v);
    return ['rows' => array_values(array_slice($byMonth, -$cohorts)), 'source' => 'shopify_cohorts'];
}
