<?php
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

/** Distinct customers who bought in a range (Shopify's "Customers"), or null if unavailable. */
function shopifyCustomersFromQL(string $sub, string $token, string $start, string $end): ?int {
    $r = shopifyQL($sub, $token, "FROM sales SHOW customers SINCE {$start} UNTIL {$end}");
    if (isset($r['error']) || empty($r['rows'])) return null;
    return (int)($r['rows'][0]['customers'] ?? 0);
}

/** A brand's Shopify store subdomain and real (unmasked) token, or null if not connected. */
function brandShopifyCreds(string $brandId): ?array {
    $b = dbGet('SELECT integrations_json FROM brands WHERE id=?', [$brandId]);
    $int = json_decode($b['integrations_json'] ?? '{}', true) ?: [];
    $sub = trim($int['shopify_subdomain'] ?? '');
    $tok = trim($int['shopify_access_token'] ?? '');
    if (empty($int['shopify_enabled']) || $sub === '' || $tok === '') return null;
    return ['sub' => $sub, 'token' => $tok];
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
