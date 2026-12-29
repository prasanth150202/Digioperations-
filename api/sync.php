<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/shopify_ql.php';
ini_set('memory_limit', '512M');
set_time_limit(240);

// Google Ads API version. Google now ships monthly and sunsets each major ~1 year
// after launch, at which point requests to the old version path return a bare HTML
// 404 (not a JSON API error). Bump this one constant when that happens.
define('GOOGLE_ADS_API_VERSION', 'v25');

// CLI vs Web authentication helper
$user = null;
if (php_sapi_name() === 'cli') {
    // CLI execution
    $brandSlug = '';
    $opts = getopt('', ['brand:', 'start:', 'end:', 'sync_all::', 'mode:']);
    $slug = $opts['brand'] ?? '';
    $startDate = $opts['start'] ?? date('Y-m-d', strtotime('-1 day'));
    $endDate = $opts['end'] ?? date('Y-m-d', strtotime('-1 day'));
    $action = 'sync';
    $mode = $opts['mode'] ?? '';
    
    if (!$slug) {
        die("Usage: php api/sync.php --brand=brand-slug [--start=YYYY-MM-DD] [--end=YYYY-MM-DD]\n");
    }
    $brand = dbGet('SELECT * FROM brands WHERE slug=?', [$slug]);
    if (!$brand) die("Error: Brand not found.\n");
} else {
    // Web execution
    $user = requireAuth();
    $slug = $_GET['brand_id'] ?? '';
    $startDate = $_GET['start_date'] ?? '';
    $endDate = $_GET['end_date'] ?? '';
    $action = $_GET['action'] ?? '';
    $mode = $_GET['mode'] ?? '';

    if (!$slug) json_err('Brand slug required');

    // Support lookup by ID or slug
    $brand = dbGet('SELECT * FROM brands WHERE slug=? OR id=?', [$slug, $slug]);
    // Checked on the brand's short name: people's access lists hold that, and the app may send the id.
    if (!canAccessBrand($user, $brand['slug'] ?? $slug)) json_err('Access denied', 403);
    if (!$brand) json_err('Brand not found', 404);
    session_write_close();   // a pull takes up to a minute; without this every other page would wait for it
}

// ── GET CONFIGURATION TOKENS ──
$int = json_decode($brand['integrations_json'] ?? '{}', true);

// If testing connections, use payload from body
if ($action === 'test_connections') {
    $body = body();
    if (!empty($body)) $int = $body;
}

// Normalize the Shopify subdomain field — the UI asks for just the bare subdomain (e.g.
// "blackape"), but if someone pastes a full URL (e.g. "http://blackape.myshopify.com") it gets
// concatenated into "https://http://blackape.myshopify.com.myshopify.com", which fails to
// resolve and shows up as a connection timeout rather than the actual input mistake.
if (!empty($int['shopify_subdomain'])) {
    $sd = trim($int['shopify_subdomain']);
    $sd = preg_replace('#^https?://#i', '', $sd);
    $sd = preg_replace('#\.myshopify\.com.*$#i', '', $sd);
    $sd = trim($sd, "/ \t\n\r\0\x0B");
    $int['shopify_subdomain'] = $sd;
}

// Normalize the GSC site URL — "sc-domain:example.com" is Search Console's own scheme-like
// prefix for a Domain property and should never be preceded by http(s)://, but it's an easy
// combination to type by mistake (e.g. "http://sc-domain:example.com"), which Google's API
// correctly rejects as not a valid site URL. Also undo an accidentally pre-encoded colon
// (literal "%3A" typed/pasted in instead of ":") before checking, and strip a stray leading
// "%3A" left behind if "sc-domain" itself got lost in an earlier bad edit.
if (!empty($int['gsc_site_url'])) {
    $g = trim($int['gsc_site_url']);
    $g = str_ireplace('%3a', ':', $g);
    $g = preg_replace('#^https?://(sc-domain:)#i', '$1', $g);
    $g = preg_replace('#^:#', 'sc-domain:', $g); // e.g. stray ":example.com" -> "sc-domain:example.com"
    $int['gsc_site_url'] = $g;
}

// ── GOOGLE CLIENT REFRESH TOKEN HELPER ──
function getGoogleAccessToken() {
    $clientId = getSetting('google_client_id');
    $clientSecret = getSetting('google_client_secret');
    $refreshToken = getSetting('google_refresh_token');
    
    if (empty($clientId) || empty($clientSecret) || empty($refreshToken)) {
        return null;
    }
    
    $ch = curl_init("https://oauth2.googleapis.com/token");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'refresh_token' => $refreshToken,
        'grant_type' => 'refresh_token'
    ]));

    $resp = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($status !== 200) return null;
    $data = json_decode($resp, true);
    return $data['access_token'] ?? null;
}

// ── ACTION: TEST CONNECTIONS ──
// Every check below runs through one curl_multi batch instead of sequential curl_exec calls,
// so the total wait is bounded by the single slowest check (~10-15s) rather than their sum
// (previously up to ~50s+ with all 5 integrations configured, which read as the UI "hanging").
if ($action === 'test_connections') {
    $res = ['shopify' => 'disabled', 'meta' => 'disabled', 'google_ads' => 'disabled', 'ga4' => 'disabled', 'gsc' => 'disabled'];
    $mh = curl_multi_init();
    $handles = []; // key => curl handle, for every check we actually queue up

    // Resolve real (unmasked) tokens up front — trimmed defensively in case stray whitespace/
    // newlines got saved into an older record before the save form started trimming on its own.
    // Shopify: test what is typed in the form (an access token, or a client ID and secret for a
    // 24-hour token) before it is saved; otherwise test the saved connection.
    $isMasked = fn($v) => $v === '' || $v === str_repeat('·', 8) || $v === str_repeat('•', 16);
    $shopifyTok = ''; $shopifyTokErr = ''; $shopifyTokNote = '';
    $formMode = $int['shopify_auth_mode'] ?? '';
    $typedTok = trim($int['shopify_access_token'] ?? '');
    $typedId = trim($int['shopify_client_id'] ?? '');
    $typedSecret = trim($int['shopify_client_secret'] ?? '');
    if (!empty($int['shopify_enabled']) && !empty($int['shopify_subdomain'])) {
        if ($formMode === 'client_credentials' && $typedId !== '' && !$isMasked($typedSecret)) {
            $t = shopifyClientCredentialsToken((string)$int['shopify_subdomain'], $typedId, $typedSecret);
            $shopifyTok = $t['token'] ?? ''; $shopifyTokErr = $t['error'] ?? '';
            if ($shopifyTok !== '') $shopifyTokNote = ' – client ID and secret work; a new token is generated on every pull';
        } elseif (!in_array($formMode, ['client_credentials', 'oauth'], true) && !$isMasked($typedTok)) {
            $shopifyTok = $typedTok;
        } else {
            $t = shopifyAccessToken($brand['id']);
            $shopifyTok = $t['token'] ?? ''; $shopifyTokErr = $t['error'] ?? '';
            if ($shopifyTok !== '' && ($t['mode'] ?? '') === 'client_credentials') $shopifyTokNote = ' – new token generated from the client ID and secret';
            elseif ($shopifyTok !== '' && ($t['mode'] ?? '') === 'oauth') $shopifyTokNote = ' – new expiring token generated from the refresh token';
        }
    }
    $metaTok = trim($int['meta_access_token'] ?? '');
    if (empty($metaTok) || $metaTok === str_repeat('·', 8) || $metaTok === str_repeat('•', 16)) {
        $dbBrand = dbGet('SELECT integrations_json FROM brands WHERE id=?', [$brand['id']]);
        $dbInt = json_decode($dbBrand['integrations_json'] ?? '{}', true);
        $metaTok = trim($dbInt['meta_access_token'] ?? '');
    }

    // 1. Shopify
    if (!empty($int['shopify_enabled']) && !empty($int['shopify_subdomain']) && !empty($shopifyTok)) {
        $ch = curl_init("https://{$int['shopify_subdomain']}.myshopify.com/admin/api/2025-01/shop.json");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ["X-Shopify-Access-Token: {$shopifyTok}"]);
        $handles['shopify'] = $ch;
    }

    // 2. Meta — test EVERY configured account, not just the first. A token can easily be valid
    // for an account that's been connected a while but not yet granted access to one just added,
    // and that was previously invisible here since only $accts[0] ever got checked.
    $accts = array_filter(array_map('trim', explode(',', $int['meta_ad_account_ids'] ?? '')));
    $metaAcctByKey = [];
    if (!empty($accts) && !empty($metaTok)) {
        foreach (array_values($accts) as $i => $testAcct) {
            if (!str_starts_with($testAcct, 'act_')) $testAcct = 'act_' . $testAcct;
            $key = "meta_{$i}";
            $metaAcctByKey[$key] = $testAcct;
            $ch = curl_init("https://graph.facebook.com/v21.0/{$testAcct}?fields=id,name&access_token=" . urlencode($metaTok));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            $handles[$key] = $ch;
        }
    }

    // 3. Google family (Ads / GA4 / GSC) — share one OAuth token, itself now timeout-bounded
    $gAccessToken = getGoogleAccessToken();
    if ($gAccessToken) {
        if (!empty($int['google_ads_enabled']) && !empty($int['google_ads_customer_id'])) {
            $cust = preg_replace('/[^0-9]/', '', $int['google_ads_customer_id']);
            if (!empty($cust)) {
                $devTok = getSetting('google_developer_token');
                $mccRaw = !empty($int['google_ads_mcc_id']) ? preg_replace('/[^0-9]/', '', $int['google_ads_mcc_id']) : '';
                $mcc = !empty($mccRaw) ? $mccRaw : $cust;
                $ch = curl_init("https://googleads.googleapis.com/" . GOOGLE_ADS_API_VERSION . "/customers/{$cust}/googleAds:search");
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 10);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    "Authorization: Bearer {$gAccessToken}",
                    "developer-token: {$devTok}",
                    "login-customer-id: {$mcc}",
                    "Content-Type: application/json"
                ]);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['query' => "SELECT campaign.id FROM campaign LIMIT 1"]));
                $handles['google_ads'] = $ch;
            } else {
                $res['google_ads'] = 'Failed (Invalid or missing Google Ads Customer ID)';
            }
        }

        if (!empty($int['ga4_property_id'])) {
            $ch = curl_init("https://analyticsdata.googleapis.com/v1beta/properties/{$int['ga4_property_id']}:runReport");
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer {$gAccessToken}", "Content-Type: application/json"]);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
                'dateRanges' => [['startDate' => date('Y-m-d'), 'endDate' => date('Y-m-d')]],
                'metrics' => [['name' => 'sessions']]
            ]));
            $handles['ga4'] = $ch;
        }

        if (!empty($int['gsc_site_url'])) {
            $gscUrl = urlencode($int['gsc_site_url']);
            $ch = curl_init("https://www.googleapis.com/webmasters/v3/sites/{$gscUrl}/searchAnalytics/query");
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer {$gAccessToken}", "Content-Type: application/json"]);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
                'startDate' => date('Y-m-d', strtotime('-7 days')),
                'endDate' => date('Y-m-d', strtotime('-1 day')),
                'rowLimit' => 1
            ]));
            $handles['gsc'] = $ch;
        }
    } else if (!empty($int['google_ads_enabled']) || !empty($int['ga4_property_id']) || !empty($int['gsc_site_url'])) {
        $res['google_ads'] = $res['ga4'] = $res['gsc'] = 'Failed (Google OAuth unauthorized)';
    }

    // Run every queued check concurrently
    foreach ($handles as $ch) curl_multi_add_handle($mh, $ch);
    $running = null;
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 1.0);
    } while ($running > 0);

    foreach ($handles as $key => $ch) {
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        if ($code === 200) {
            $res[$key] = 'Connected';
        } elseif ($errno === CURLE_OPERATION_TIMEDOUT) {
            $res[$key] = 'Failed (timeout — server could not reach the endpoint in time)';
        } elseif ($errno !== 0) {
            // Any other curl-level failure (DNS resolution, malformed URL, connection refused, SSL, etc.)
            $res[$key] = 'Failed (' . curl_error($ch) . ')';
        } else {
            // Got a real HTTP response back — surface the API's own error message if present,
            // instead of just the bare status code, so a wrong token/ID is diagnosable at a glance.
            // Different APIs shape their error bodies differently (Meta: error.message, Google:
            // error.message, Shopify: errors as a plain string OR an object of field => [messages]),
            // so try each in turn and fall back to a raw body snippet rather than showing nothing.
            $body = curl_multi_getcontent($ch);
            $decoded = json_decode($body, true);
            $apiMsg = '';
            if (is_array($decoded)) {
                if (!empty($decoded['error']['message'])) {
                    $apiMsg = $decoded['error']['message'];
                } elseif (!empty($decoded['errors'])) {
                    if (is_string($decoded['errors'])) {
                        $apiMsg = $decoded['errors'];
                    } elseif (is_array($decoded['errors'])) {
                        $first = reset($decoded['errors']);
                        $apiMsg = is_string($first) ? $first : (is_array($first) ? ($first['message'] ?? json_encode($first)) : json_encode($decoded['errors']));
                    }
                } elseif (!empty($decoded['error_description'])) {
                    $apiMsg = $decoded['error_description'];
                } elseif (!empty($decoded['message'])) {
                    $apiMsg = $decoded['message'];
                }
            }
            if ($apiMsg === '' && !empty($body)) {
                $apiMsg = trim(strip_tags($body));
            }
            $res[$key] = 'Failed (' . $code . ($apiMsg !== '' ? ': ' . substr($apiMsg, 0, 100) : '') . ')';
        }
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    if ($shopifyTokErr !== '') $res['shopify'] = 'Failed (' . $shopifyTokErr . ')';
    elseif (($res['shopify'] ?? '') === 'Connected' && $shopifyTokNote !== '') $res['shopify'] .= $shopifyTokNote;
    if (stripos($res['shopify'] ?? '', 'Non-expiring access tokens') !== false) $res['shopify'] = 'Failed (Shopify no longer accepts this permanent token: apps created since 1 Dec 2026 must use expiring tokens. Enter the app\'s client ID and secret and click "Convert to expiring token", or switch to "Install link" and click "Connect store".)';
    curl_multi_close($mh);

    // Collapse the per-account meta_0/meta_1/... results (added above so every configured
    // account actually gets tested) back into the single `meta` field the settings UI reads —
    // "Connected" only if every account passed, otherwise name which account(s) failed instead
    // of just reporting on whichever one happened to be first.
    if (!empty($metaAcctByKey)) {
        $failedAccts = [];
        foreach ($metaAcctByKey as $key => $acctId) {
            if (($res[$key] ?? '') !== 'Connected') $failedAccts[] = "{$acctId}: " . ($res[$key] ?? 'unknown error');
            unset($res[$key]);
        }
        $res['meta'] = empty($failedAccts)
            ? 'Connected'
            : 'Failed (' . count($failedAccts) . ' of ' . count($metaAcctByKey) . ' accounts — ' . implode('; ', array_slice($failedAccts, 0, 3)) . ')';
    }

    json_out(array_merge(['ok' => true], $res));
}

// ── CORE SYNC EXECUTION ──
if (empty($startDate) || empty($endDate)) {
    if (php_sapi_name() === 'cli') die("Error: start and end dates required.\n");
    json_err('start_date and end_date required');
}

// Never past today: days that haven't happened would be saved as zeros.
$istToday = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
if ($startDate <= $istToday && $endDate > $istToday) $endDate = $istToday;

// mode=daily (the weekly report's pull) only needs the per-day Shopify/Meta/Google Ads totals
// written to budget_days. It skips everything that exists only for the monthly deck — the
// 6-month cohort backfill, Meta campaign/ad/placement/creative breakdowns, Google campaign and
// search-ad lists, GA4 and GSC — which took a weekly pull from a few seconds to 90+.
$dailyOnly = $mode === 'daily';

// Resolve password / token obfuscation values (trimmed defensively — see test_connections above)
// Shopify: a saved access token, or a 24-hour token from the brand's client ID and secret.
$shopifyToken = ''; $shopifyTokenError = '';
if (!empty($int['shopify_enabled']) && !empty($int['shopify_subdomain'])) {
    $t = shopifyAccessToken($brand['id']);
    $shopifyToken = $t['token'] ?? '';
    $shopifyTokenError = $t['error'] ?? '';
}

$metaToken = trim($int['meta_access_token'] ?? '');
if ($metaToken === str_repeat('·', 8)) {
    $dbBrand = dbGet('SELECT integrations_json FROM brands WHERE id=?', [$brand['id']]);
    $dbInt = json_decode($dbBrand['integrations_json'] ?? '{}', true);
    $metaToken = trim($dbInt['meta_access_token'] ?? '');
}

// 1. Google OAuth Client Access
$gAccessToken = getGoogleAccessToken();

// Google Ads, GA4, and Search Console all share this ONE org-wide OAuth token — connected
// separately by a superadmin via the "Google Global Keys" panel, NOT the per-brand
// Integrations modal (which only has plain fields like a property ID or customer ID, no
// "enabled"/OAuth-status indicator). If a brand has any of those three configured but the
// shared token is missing or expired, all three quietly return zero data below with nothing
// in the sync output to explain why — surface it explicitly instead.
$syncWarnings = [];
if ($shopifyTokenError !== '') $syncWarnings[] = 'Shopify was not pulled: ' . $shopifyTokenError;
if (!$gAccessToken && (!empty($int['google_ads_enabled']) || !empty($int['ga4_property_id']) || !empty($int['gsc_site_url']))) {
    $syncWarnings[] = 'Google Ads / GA4 / Search Console data was not pulled: the shared Google account is not connected (or its access has expired). This is a separate, org-wide connection from the per-brand integration fields — ask a superadmin to reconnect it under Admin → Google Global Keys.';
}

// Which sources this brand can actually be pulled from. Without this a brand with nothing
// connected "syncs" successfully with every count at 0, and the report built on it shows ₹0
// everywhere with no hint why.
$connected = [
    'shopify'    => !empty($int['shopify_enabled']) && !empty($int['shopify_subdomain']) && $shopifyToken !== '',
    'meta'       => !empty($int['meta_ad_account_ids']) && $metaToken !== '',
    'google_ads' => !empty($int['google_ads_enabled']) && !empty($int['google_ads_customer_id']) && (bool)$gAccessToken,
    'ga4'        => !empty($int['ga4_property_id']) && (bool)$gAccessToken,
    'gsc'        => !empty($int['gsc_site_url']) && (bool)$gAccessToken,
];
if (!$connected['shopify'] && !$connected['meta'] && !$connected['google_ads']) {
    $syncWarnings[] = "{$brand['name']} has no Shopify, Meta or Google Ads connection set up, so there was nothing to pull. Add them under Admin → Brands → Connections.";
}

// Create datetime periods array
$dates = [];
$curr = strtotime($startDate);
$last = strtotime($endDate);
while ($curr <= $last) {
    $dates[] = date('Y-m-d', $curr);
    $curr = strtotime('+1 day', $curr);
}

// Stats outputs
$syncShopifyCount = 0;
$syncMetaCount = 0;
$syncGoogleAdsCount = 0;
$syncGA4Count = 0;
$syncGSCCount = 0;

$metaCampaigns = [];
$metaCreatives = [];
$metaAdAudit = new stdClass();
$googleCampaigns = [];
$googleAdAudit = new stdClass();
$googleSearchAds = [];
$googleTopAds = [];
$ga4Channels = [];
$ga4Funnel = [];
$gscPages = [];
$gscQueries = [];
$shopifyProducts = [];
$shopifyLocations = [];
$shopifyCampaigns = [];
$shopifyAttributionMeta = null;
$workLog = ['meta' => null, 'google' => null];
$cohortMatrix = [];

// ── CRAWL THIRD-PARTY APIS FOR RANGE ──

// A. Shopify Rest API
if (!empty($int['shopify_enabled']) && !empty($int['shopify_subdomain']) && !empty($shopifyToken)) {
    $sub = $int['shopify_subdomain'];
    // Only the fields read below — a full order payload is ~10 KB, so a month of orders was
    // tens of MB. mode=daily leaves out the product / region / attribution fields too.
    $orderFields = 'id,created_at,cancelled_at,subtotal_price,total_price,total_line_items_price,total_tax,taxes_included,customer'
        . ($dailyOnly ? '' : ',line_items,shipping_address,billing_address,landing_site,referring_site');
    $url = "https://{$sub}.myshopify.com/admin/api/2025-01/orders.json?status=any&fields={$orderFields}&created_at_min={$startDate}T00:00:00%2B05:30&created_at_max={$endDate}T23:59:59%2B05:30&limit=250";
    
    $orders = [];
    $ordersComplete = true;
    while ($url) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "X-Shopify-Access-Token: {$shopifyToken}",
            "Content-Type: application/json"
        ]);
        // Capture the Link header (pagination) on the same request. This used to call curl_exec
        // a second time just to read headers, downloading every page of orders twice.
        $headerText = '';
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($ch, $header) use (&$headerText) {
            $headerText .= $header;
            return strlen($header);
        });
        $resp = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($status !== 200) {
            if (php_sapi_name() === 'cli') echo "Shopify sync failed: " . $resp . "\n";
            $errMsg = json_decode((string)$resp, true)['errors'] ?? '';
            if (is_array($errMsg)) $errMsg = json_encode($errMsg);
            $syncWarnings[] = "Shopify refused the order request (HTTP {$status}" . ($errMsg !== '' ? ': ' . substr((string)$errMsg, 0, 120) : '') . ')'
                . ($orders ? ' partway through, so some orders are missing' : '') . '. Website sales and orders were not fully updated.';
            $ordersComplete = false;
            break;
        }

        $data = json_decode($resp, true);
        $orders = array_merge($orders, $data['orders'] ?? []);
        
        // Link header regex pagination check
        $url = null;
        if (preg_match('/<([^>]+)>;\s*rel="next"/', $headerText, $match)) {
            $url = $match[1];
        }
    }
    
    // Shopify's own analytics (ShopifyQL) first: exact Total sales and new customers per day, as
    // the store's dashboard shows them. Needs the token's read_reports scope; without it we fall
    // back to rebuilding both from orders below.
    $qlDaily = shopifyDailyFromQL($sub, $shopifyToken, $startDate, $endDate);
    $useQL = isset($qlDaily['days']);

    // Fallback for new customers: each customer's first-ever order id (Shopify's definition: the
    // first order falls in the period). One GraphQL call resolves 100 customers; they run 10 at a
    // time (each costs ~4 of Shopify's 2000-point GraphQL budget).
    $firstOrderIdByCustomer = [];
    $newCustLookupFailed = false;
    $custIds = $useQL ? [] : array_values(array_unique(array_filter(array_map(fn($o) => $o['customer']['id'] ?? null, $orders))));
    $lookupChunk = function (array $chunk) use ($sub, $shopifyToken) {
        $ch = curl_init("https://{$sub}.myshopify.com/admin/api/2025-01/graphql.json");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ["X-Shopify-Access-Token: {$shopifyToken}", "Content-Type: application/json"]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
            'query' => 'query($ids:[ID!]!){ nodes(ids:$ids){ ... on Customer { legacyResourceId orders(first:1, sortKey:CREATED_AT){ nodes{ legacyResourceId } } } } }',
            'variables' => ['ids' => array_map(fn($c) => "gid://shopify/Customer/{$c}", $chunk)],
        ]));
        return $ch;
    };
    $readChunk = function (?array $gql) use (&$firstOrderIdByCustomer): bool {
        if (!empty($gql['errors']) || !isset($gql['data']['nodes'])) return false;
        foreach ($gql['data']['nodes'] as $node) {
            $first = $node['orders']['nodes'][0]['legacyResourceId'] ?? null;
            if (!empty($node['legacyResourceId']) && $first) $firstOrderIdByCustomer[(string)$node['legacyResourceId']] = (string)$first;
        }
        return true;
    };
    $failedChunks = [];
    foreach (array_chunk(array_chunk($custIds, 100), 10) as $wave) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($wave as $i => $chunk) {
            $ch = $lookupChunk($chunk);
            curl_multi_add_handle($mh, $ch);
            $handles[$i] = $ch;
        }
        do {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 1.0);
        } while ($running > 0);
        foreach ($handles as $i => $ch) {
            $ok = $readChunk(json_decode((string)curl_multi_getcontent($ch), true));
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            if (!$ok) $failedChunks[] = $wave[$i];
        }
        curl_multi_close($mh);
    }
    // One slower retry for any batch that failed (usually Shopify's rate limit). If it still fails,
    // say so rather than guessing: a guess was what made last week's count disagree with Shopify.
    $lastLookupError = '';
    foreach ($failedChunks as $chunk) {
        sleep(1);
        $ch = $lookupChunk($chunk);
        $gql = json_decode((string)curl_exec($ch), true);
        curl_close($ch);
        if (!$readChunk($gql)) {
            $newCustLookupFailed = true;
            $lastLookupError = (string)($gql['errors'][0]['message'] ?? 'no response');
        }
    }
    if ($newCustLookupFailed) {
        $syncWarnings[] = "Shopify did not say which customers were new for some orders ({$lastLookupError}), so new customers may be under-counted. Pull again in a minute.";
    }

    // Group Shopify orders by date (Kolkata offset time)
    $shopifyDaily = [];
    $prodAgg = [];
    $cityAgg = [];
    $utmAgg = [];
    $attrOrders = [];   // order id => ['value' => net sales, 'channel' => attributed channel]

    $seenCustomers = [];
    $newCustomersCount = 0;

    // One transaction for the cohort-ledger writes below rather than an autocommit (and a disk
    // flush) per order.
    db()->beginTransaction();
    foreach ($orders as $order) {
        $date = substr($order['created_at'], 0, 10);
        if (!isset($shopifyDaily[$date])) {
            $shopifyDaily[$date] = ['sales' => 0, 'orders' => 0, 'new_cust' => 0];
        }
        // Orders placed, as Shopify counts them: a cancelled order still counts on the day it was
        // placed (its money is taken back on the cancel date, in Total sales below).
        $shopifyDaily[$date]['orders'] += 1;

        if (!empty($order['cancelled_at'])) {
            // Cancelled since an earlier sync: drop it from the ledger, which the report's
            // "customers who ordered" count is taken from.
            if (!empty($order['id'])) {
                dbRun('DELETE FROM shopify_customer_orders WHERE brand_id=? AND shopify_order_id=?', [$brand['id'], (string)$order['id']]);
            }
            continue;
        }

        $subtotal = (float)($order['subtotal_price'] ?? 0.0);
        
        // Track customer acquisition: a new customer is counted on the day of their first-ever order
        if (!empty($order['customer'])) {
            $cid = (string)$order['customer']['id'];
            // New = this is the customer's first-ever order (Shopify's definition). When ShopifyQL
            // worked, its own daily count replaces these after the loop.
            $isNew = ($firstOrderIdByCustomer[$cid] ?? null) === (string)$order['id'];
            $seenCustomers[$cid] = true;
            if ($isNew) {
                $shopifyDaily[$date]['new_cust'] += 1;
                $newCustomersCount++;
            }
        }
        
        // Shipping region — computed before line items so each product can be cross-referenced
        // against the region of the order it shipped in (see Product×Region aggregation below).
        $addr = $order['shipping_address'] ?? $order['billing_address'] ?? [];
        $city = trim($addr['city'] ?? 'Unknown');
        $prov = trim($addr['province'] ?? '');
        $loc = $prov ? $city . ', ' . $prov : $city;
        if (!isset($cityAgg[$loc])) $cityAgg[$loc] = ['location' => $loc, 'orders' => 0, 'revenue' => 0];
        $cityAgg[$loc]['orders'] += 1;
        $cityAgg[$loc]['revenue'] += $subtotal;

        // Aggregates for reports (products cross-referenced with the region of the order)
        foreach ($order['line_items'] ?? [] as $item) {
            $name = trim($item['title'] ?? '');
            if (empty($name)) continue;
            $qty = (int)($item['quantity'] ?? 0);
            $price = (float)($item['price'] ?? 0.0);
            // After the discounts applied to this line, so products, regions and the
            // attribution table all count sales the same way (the order's subtotal: products
            // after discounts, before shipping and tax).
            $lineDiscount = 0.0;
            foreach ($item['discount_allocations'] ?? [] as $da) $lineDiscount += (float)($da['amount'] ?? 0);
            $lineRevenue = max(0, $qty * $price - $lineDiscount);
            if (!isset($prodAgg[$name])) $prodAgg[$name] = ['name' => $name, 'orders' => 0, 'revenue' => 0, 'regions' => []];
            $prodAgg[$name]['orders'] += $qty;
            $prodAgg[$name]['revenue'] += $lineRevenue;
            if (!isset($prodAgg[$name]['regions'][$loc])) $prodAgg[$name]['regions'][$loc] = 0;
            $prodAgg[$name]['regions'][$loc] += $lineRevenue;
        }

        // Feed the persistent cohort ledger so repeat-purchase behavior can be tracked across
        // months over time (a single sync only ever sees orders within its own date range).
        if (!empty($order['id']) && !empty($order['customer']['id'])) {
            try {
                dbRun('INSERT INTO shopify_customer_orders (id, brand_id, shopify_order_id, shopify_customer_id, order_date, order_value) VALUES (?,?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE order_value = VALUES(order_value)',
                    [uuid4(), $brand['id'], (string)$order['id'], (string)$order['customer']['id'], $date, $subtotal]);
            } catch (Throwable $e) {}
        }

        // Attribution: one channel per order, so the channel rows add up to exactly the orders
        // and sales in the period (see shopifyOrderChannel() below). The order's own landing /
        // referring site is the fallback; Shopify's customer-journey data replaces it after the
        // loop when the token can read it.
        if (!$dailyOnly && !empty($order['id'])) {
            $attrOrders[(string)$order['id']] = [
                'value' => $subtotal,
                'channel' => shopifyOrderChannel(
                    ['landing' => $order['landing_site'] ?? '', 'referrer' => $order['referring_site'] ?? ''], null),
            ];
        }
    }
    if (db()->inTransaction()) db()->commit();

    // Gross sales per day, for the Budget Tracker and the client reports. Null (keep what is saved) when it can't be trusted.
    $shopifyGross = shopifyDailyGrossFromQL($sub, $shopifyToken, $startDate, $endDate)
        ?? ($ordersComplete ? shopifyDailyGrossFromOrders($orders, $startDate, $endDate) : null);

    // ── Website sales = Shopify "Total sales" ──
    // Products after discounts, plus shipping and tax, minus cancellations and returns on the day
    // they happen — the number on the store's own Analytics page. (This used to add up each
    // order's subtotal, which matched no Shopify figure.)
    if ($useQL) {
        foreach ($qlDaily['days'] as $d => $v) {
            if (!isset($shopifyDaily[$d])) $shopifyDaily[$d] = ['sales' => 0, 'orders' => 0, 'new_cust' => 0];
            $shopifyDaily[$d]['sales'] = $v['sales'];
            $shopifyDaily[$d]['new_cust'] = $v['new_cust'];
        }
    } else {
        // No read_reports scope: rebuild Total sales from orders. Returns and cancellations of
        // orders placed before the range still count on their own day, so also fetch every order
        // that changed in the range.
        $changed = [];
        $cUrl = "https://{$sub}.myshopify.com/admin/api/2025-01/orders.json?status=any&fields=id,cancelled_at,total_price,refunds&updated_at_min={$startDate}T00:00:00%2B05:30&limit=250";
        while ($cUrl) {
            $ch = curl_init($cUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ["X-Shopify-Access-Token: {$shopifyToken}"]);
            $cHead = '';
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $h) use (&$cHead) { $cHead .= $h; return strlen($h); });
            $cResp = curl_exec($ch);
            $cStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($cStatus !== 200) {
                $syncWarnings[] = "Shopify refused the returns request (HTTP {$cStatus}), so this week's returns and cancellations are not taken off website sales.";
                break;
            }
            $changed = array_merge($changed, json_decode((string)$cResp, true)['orders'] ?? []);
            $cUrl = preg_match('/<([^>]+)>;\s*rel="next"/', $cHead, $m) ? $m[1] : null;
        }
        $rebuilt = shopifyDailySalesFromOrders($orders, $changed, $startDate, $endDate);
        foreach ($shopifyDaily as $d => &$row) $row['sales'] = $rebuilt[$d] ?? 0;
        unset($row);
        foreach ($rebuilt as $d => $v) {
            if (!isset($shopifyDaily[$d])) $shopifyDaily[$d] = ['sales' => $v, 'orders' => 0, 'new_cust' => 0];
        }
        $syncWarnings[] = "Website sales were worked out from Shopify orders because this store's access token can't read Shopify Analytics ({$qlDaily['error']}). Add the read_reports permission to the token so figures match the Shopify dashboard exactly.";
    }

    // Sort and slice top products, then attach each product's primary shipping region
    // (Product×Region cross-reference) and its share of total product revenue.
    usort($prodAgg, fn($a, $b) => $b['revenue'] <=> $a['revenue']);
    $shopifyProducts = array_slice($prodAgg, 0, 6);
    $totalProductRevenue = array_sum(array_column($prodAgg, 'revenue'));
    foreach ($shopifyProducts as &$p) {
        $topRegion = 'Unknown';
        $topRegionRev = -1;
        foreach ($p['regions'] as $region => $rev) {
            if ($rev > $topRegionRev) { $topRegionRev = $rev; $topRegion = $region; }
        }
        $p['primary_region'] = $topRegion;
        $p['revenue_share'] = $totalProductRevenue > 0 ? round($p['revenue'] / $totalProductRevenue * 100, 1) : 0;
        unset($p['regions']);
    }
    unset($p);

    usort($cityAgg, fn($a, $b) => $b['revenue'] <=> $a['revenue']);
    $shopifyLocations = array_slice($cityAgg, 0, 8);

    // Shopify's own record of how each customer arrived (customerJourneySummary), 50 orders a
    // call. Last non-direct click, as Shopify Analytics attributes by default: the last visit,
    // unless that was direct and an earlier visit came from a channel.
    $journeyRead = 0;
    if (!$dailyOnly && $attrOrders) {
        $journeyErr = null;
        foreach (array_chunk(array_keys($attrOrders), 50) as $chunk) {
            $visitFields = 'source referrerUrl landingPage utmParameters { source medium campaign }';
            $ch = curl_init("https://{$sub}.myshopify.com/admin/api/2025-01/graphql.json");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => ["X-Shopify-Access-Token: {$shopifyToken}", 'Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode([
                    'query' => "query(\$ids:[ID!]!){ nodes(ids:\$ids){ ... on Order { legacyResourceId customerJourneySummary { ready firstVisit { {$visitFields} } lastVisit { {$visitFields} } } } } }",
                    'variables' => ['ids' => array_map(fn($id) => "gid://shopify/Order/{$id}", $chunk)],
                ])]);
            $gql = json_decode((string)curl_exec($ch), true);
            curl_close($ch);
            if (!empty($gql['errors']) || !isset($gql['data']['nodes'])) {
                $journeyErr = (string)($gql['errors'][0]['message'] ?? 'no response');
                break;
            }
            foreach ($gql['data']['nodes'] as $node) {
                $oid = (string)($node['legacyResourceId'] ?? '');
                $j = $node['customerJourneySummary'] ?? null;
                if ($oid === '' || !isset($attrOrders[$oid]) || !$j || (!$j['lastVisit'] && !$j['firstVisit'])) continue;
                $attrOrders[$oid]['channel'] = shopifyOrderChannel($j['lastVisit'] ?? null, $j['firstVisit'] ?? null);
                $journeyRead++;
            }
        }
        if ($journeyErr !== null) {
            $syncWarnings[] = "Shopify did not share its customer-journey data ({$journeyErr}), so the attribution slide uses each order's landing page and referrer instead.";
        }
    }
    foreach ($attrOrders as $a) {
        $c = $a['channel'];
        if (!isset($utmAgg[$c])) $utmAgg[$c] = ['channel' => $c, 'orders' => 0, 'revenue' => 0, 'paid' => in_array($c, SHOPIFY_PAID_CHANNELS, true)];
        $utmAgg[$c]['orders'] += 1;
        $utmAgg[$c]['revenue'] += $a['value'];
    }
    usort($utmAgg, fn($a, $b) => $b['revenue'] <=> $a['revenue']);
    $shopifyCampaigns = array_values($utmAgg);
    $shopifyAttributionMeta = [
        'model' => 'last non-direct click',
        'source' => $journeyRead > 0 ? 'shopify_customer_journey' : 'landing_page_utm',
        'basis' => 'net sales (products after discounts, before shipping and tax), cancelled orders excluded',
        'orders' => count($attrOrders),
        'revenue' => round(array_sum(array_column($attrOrders, 'value')), 2),
    ];

    // ── BACKFILL THE COHORT LEDGER WITH A TRAILING HISTORICAL WINDOW ──
    // The ledger otherwise only grows from orders inside each report's own date range, so the
    // cohort matrix would only reach real multi-month depth after several months of syncing.
    // Pull an extra ~6 months of order history (customer id + date + value only, via `fields=`
    // to keep the payload light) purely to seed the ledger, before computing the matrix below —
    // this doesn't touch $shopifyDaily/day-level revenue, only the ledger table. Matches the
    // 6-month cohort depth (rows and Month-0..5 columns) computed below.
    // Skipped for mode=daily: the cohort matrix is only used by the monthly deck.
    if (!$dailyOnly) try {
        $backfillStart = date('Y-m-01', strtotime($startDate . ' -6 months'));
        $backfillEnd = date('Y-m-d', strtotime($startDate . ' -1 day'));
        if (strtotime($backfillStart) < strtotime($backfillEnd)) {
            $bfUrl = "https://{$sub}.myshopify.com/admin/api/2025-01/orders.json?status=any&fields=id,customer,created_at,subtotal_price,cancelled_at&created_at_min={$backfillStart}T00:00:00%2B05:30&created_at_max={$backfillEnd}T23:59:59%2B05:30&limit=250";
            while ($bfUrl) {
                $ch = curl_init($bfUrl);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 20);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ["X-Shopify-Access-Token: {$shopifyToken}"]);
                $bfHeaderText = '';
                curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $header) use (&$bfHeaderText) { $bfHeaderText .= $header; return strlen($header); });
                $bfResp = curl_exec($ch);
                $bfStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if ($bfStatus !== 200) break;

                $bfData = json_decode($bfResp, true);
                db()->beginTransaction();
                foreach ($bfData['orders'] ?? [] as $bfOrder) {
                    if (!empty($bfOrder['cancelled_at']) || empty($bfOrder['customer']['id']) || empty($bfOrder['id'])) continue;
                    try {
                        dbRun('INSERT INTO shopify_customer_orders (id, brand_id, shopify_order_id, shopify_customer_id, order_date, order_value) VALUES (?,?,?,?,?,?)
                               ON DUPLICATE KEY UPDATE order_value = VALUES(order_value)',
                            [uuid4(), $brand['id'], (string)$bfOrder['id'], (string)$bfOrder['customer']['id'], substr($bfOrder['created_at'], 0, 10), (float)($bfOrder['subtotal_price'] ?? 0)]);
                    } catch (Throwable $e) {}
                }
                if (db()->inTransaction()) db()->commit();

                $bfUrl = null;
                if (preg_match('/<([^>]+)>;\s*rel="next"/', $bfHeaderText, $bfMatch)) $bfUrl = $bfMatch[1];
            }
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->commit();
    }

    // ── REPEAT-PURCHASE COHORT MATRIX (from the persistent ledger, not just this period) ──
    if (!$dailyOnly) try {
        $firstOrders = dbAll('SELECT shopify_customer_id, MIN(order_date) AS first_date FROM shopify_customer_orders WHERE brand_id=? GROUP BY shopify_customer_id', [$brand['id']]);
        $firstMonthByCustomer = [];
        foreach ($firstOrders as $fo) {
            $firstMonthByCustomer[$fo['shopify_customer_id']] = substr($fo['first_date'], 0, 7);
        }

        $allLedgerOrders = dbAll('SELECT shopify_customer_id, order_date FROM shopify_customer_orders WHERE brand_id=?', [$brand['id']]);
        $ordersByCustomerMonth = [];
        foreach ($allLedgerOrders as $o) {
            $ordersByCustomerMonth[$o['shopify_customer_id']][substr($o['order_date'], 0, 7)] = true;
        }

        // The six acquisition months ending with the report's month (later months, synced for a
        // newer report, don't belong in this deck).
        $reportMonth = substr($endDate, 0, 7);
        $cohortWindow = [];
        for ($i = 5; $i >= 0; $i--) $cohortWindow[] = date('Y-m', strtotime($reportMonth . "-01 -{$i} months"));

        // The ledger only reaches back ~6 months, so a customer whose real first order is older
        // looks new there. Ask Shopify for each candidate's true first order and keep only real
        // first-time buyers in each cohort.
        $candidates = array_keys(array_filter($firstMonthByCustomer, fn($m) => in_array($m, $cohortWindow, true)));
        $trueFirstMonth = [];
        $cohortCheckFailed = false;
        foreach (array_chunk(array_chunk($candidates, 100), 8) as $wave) {
            $mh = curl_multi_init();
            $handles = [];
            foreach ($wave as $i => $chunk) {
                $ch = curl_init("https://{$sub}.myshopify.com/admin/api/2025-01/graphql.json");
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 30,
                    CURLOPT_HTTPHEADER => ["X-Shopify-Access-Token: {$shopifyToken}", 'Content-Type: application/json'],
                    CURLOPT_POSTFIELDS => json_encode([
                        'query' => 'query($ids:[ID!]!){ nodes(ids:$ids){ ... on Customer { legacyResourceId orders(first:1, sortKey:CREATED_AT){ nodes{ createdAt } } } } }',
                        'variables' => ['ids' => array_map(fn($c) => "gid://shopify/Customer/{$c}", $chunk)],
                    ])]);
                curl_multi_add_handle($mh, $ch);
                $handles[$i] = $ch;
            }
            do { curl_multi_exec($mh, $running); curl_multi_select($mh, 1.0); } while ($running > 0);
            foreach ($handles as $ch) {
                $gql = json_decode((string)curl_multi_getcontent($ch), true);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                if (!isset($gql['data']['nodes'])) { $cohortCheckFailed = true; continue; }
                foreach ($gql['data']['nodes'] as $node) {
                    $created = $node['orders']['nodes'][0]['createdAt'] ?? null;
                    if (!empty($node['legacyResourceId']) && $created) {
                        // Shopify gives UTC; the store's months are IST.
                        $trueFirstMonth[(string)$node['legacyResourceId']] = date('Y-m', strtotime($created) + 19800);
                    }
                }
            }
            curl_multi_close($mh);
        }
        if ($cohortCheckFailed) {
            $syncWarnings[] = 'Shopify did not confirm every customer’s first order, so the cohort table may count a few returning customers as new.';
        }

        $cohorts = [];
        foreach ($candidates as $cust) {
            $month = $firstMonthByCustomer[$cust];
            if (isset($trueFirstMonth[$cust]) && $trueFirstMonth[$cust] < $month) continue;   // bought before the ledger began
            $cohorts[$month][] = $cust;
        }
        ksort($cohorts);
        $recentCohortMonths = array_keys($cohorts);

        foreach ($recentCohortMonths as $cohortMonth) {
            $custIds = $cohorts[$cohortMonth];
            $cohortSize = count($custIds);
            $row = ['cohort_month' => $cohortMonth, 'cohort_size' => $cohortSize, 'months' => []];
            for ($offset = 0; $offset <= 5; $offset++) {
                $targetMonth = date('Y-m', strtotime($cohortMonth . '-01 +' . $offset . ' months'));
                if ($targetMonth > $reportMonth) {
                    $row['months'][$offset] = null; // hasn't happened yet, don't fabricate a value
                    continue;
                }
                $activeCount = 0;
                foreach ($custIds as $cid) {
                    if (!empty($ordersByCustomerMonth[$cid][$targetMonth])) $activeCount++;
                }
                $row['months'][$offset] = $cohortSize > 0 ? round($activeCount / $cohortSize * 100, 1) : 0.0;
            }
            $cohortMatrix[] = $row;
        }
    } catch (Throwable $e) {}

    $syncShopifyCount = count($orders);
}

// Fetches one Meta Graph API insights URL with a bounded timeout, and records any curl-level
// or Graph-API-level error into $errors (keyed by ad account) instead of silently degrading to
// an empty result. Without this, a problem specific to one account — e.g. the token not yet
// having been granted access to a newly-added account, or a rate limit now that syncing 2+
// accounts multiplies the request count — was indistinguishable from "this account genuinely
// has no data for the period," which is exactly what made a broken second account invisible.
// Every insights call asks for the ad sets' own attribution setting
// (use_unified_attribution_setting), which is what Ads Manager shows. Without it the API falls
// back to 7-day click + 1-day view for every ad set, so an account set to 7-day click only
// reported more purchases here than the client sees in Ads Manager. Follows paging.next so
// accounts with more rows than one page holds are counted in full.
function fetchMetaInsights(string $url, string $acct, array &$errors): array {
    if (strpos($url, 'use_unified_attribution_setting') === false) $url .= '&use_unified_attribution_setting=true';
    return fetchMetaPaged($url, $acct, $errors);
}

function fetchMetaPaged(string $url, string $acct, array &$errors): array {
    $rows = [];
    for ($page = 0; $url && $page < 30; $page++) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        $resp = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($resp === false) {
            $errors[$acct][] = "Request failed: {$curlErr}";
            return $rows;
        }
        $data = json_decode($resp, true);
        if ($status !== 200 || isset($data['error'])) {
            $errors[$acct][] = $data['error']['message'] ?? "HTTP {$status}";
            return $rows;
        }
        $rows = array_merge($rows, $data['data'] ?? []);
        $url = $data['paging']['next'] ?? null;
    }
    return $rows;
}

// Meta's "Purchases" and "Purchase conversion value" as Ads Manager shows them. Meta reports the
// same purchases under several action types (purchase, omni_purchase,
// offsite_conversion.fb_pixel_purchase, onsite_web_purchase, …) that overlap, so they must never
// be added together: take omni_purchase (Ads Manager's column since 2023), else purchase, else
// the pixel purchase.
function metaPurchaseValue(array $list): float {
    $by = [];
    foreach ($list as $a) $by[$a['action_type'] ?? ''] = (float)($a['value'] ?? 0);
    foreach (['omni_purchase', 'purchase', 'offsite_conversion.fb_pixel_purchase'] as $t) {
        if (isset($by[$t])) return $by[$t];
    }
    return 0.0;
}

// B. Meta Ads insights
if (!empty($int['meta_ad_account_ids']) && !empty($metaToken)) {
    $accts = array_filter(array_map('trim', explode(',', $int['meta_ad_account_ids'])));
    $timeRange = json_encode(['since' => $startDate, 'until' => $endDate]);

    $metaDaily = [];
    $metaAnglesTested = 0;
    $metaPlacementAgg = [];
    $metaSyncErrors = [];

    foreach ($accts as $acct) {
        // Auto-add act_ prefix if not present (Meta Graph API requires it)
        if (!str_starts_with($acct, 'act_')) $acct = 'act_' . $acct;

        // 1. Daily Breakdown logs (the only part mode=daily needs)
        $df = urlencode("date_start,spend,impressions,clicks,actions,action_values");
        $dailyUrl = "https://graph.facebook.com/v21.0/{$acct}/insights?fields={$df}&level=account&time_increment=1&time_range=" . urlencode($timeRange) . "&limit=100&access_token=" . urlencode($metaToken);

        foreach (fetchMetaInsights($dailyUrl, $acct, $metaSyncErrors) as $d) {
            $day = $d['date_start'];
            if (!isset($metaDaily[$day])) {
                $metaDaily[$day] = ['spend' => 0, 'sales' => 0, 'orders' => 0, 'clicks' => 0, 'impressions' => 0];
            }
            $dspend = (float)($d['spend'] ?? 0.0);
            $drev = metaPurchaseValue($d['action_values'] ?? []);
            $dorders = (int)round(metaPurchaseValue($d['actions'] ?? []));
            $metaDaily[$day]['spend'] += $dspend;
            $metaDaily[$day]['sales'] += $drev;
            $metaDaily[$day]['orders'] += $dorders;
            $metaDaily[$day]['clicks'] += (int)($d['clicks'] ?? 0);
            $metaDaily[$day]['impressions'] += (int)($d['impressions'] ?? 0);
        }

        if ($dailyOnly) continue;

        // 2. Campaign Breakdown
        $cf = urlencode("campaign_name,spend,impressions,clicks,actions,action_values");
        $curlUrl = "https://graph.facebook.com/v21.0/{$acct}/insights?fields={$cf}&level=campaign&time_range=" . urlencode($timeRange) . "&limit=100&access_token=" . urlencode($metaToken);

        foreach (fetchMetaInsights($curlUrl, $acct, $metaSyncErrors) as $row) {
            $spend = (float)($row['spend'] ?? 0.0);
            $revenue = metaPurchaseValue($row['action_values'] ?? []);
            $orders = (int)round(metaPurchaseValue($row['actions'] ?? []));
            $metaCampaigns[] = [
                'channel' => 'META',
                'name' => $row['campaign_name'] ?? 'Campaign',
                'spent' => round($spend),
                'sales' => round($revenue),
                'orders' => $orders,
                'roas' => $spend > 0 ? number_format($revenue / $spend, 1) . 'x' : '—',
                'account' => $acct
            ];
        }
        
        // 3. Creative Ad breakdown
        $adf = urlencode("ad_id,ad_name,spend,ctr,actions,action_values");
        $adUrl = "https://graph.facebook.com/v21.0/{$acct}/insights?fields={$adf}&level=ad&limit=200&time_range=" . urlencode($timeRange) . "&access_token=" . urlencode($metaToken);

        $adRows = fetchMetaInsights($adUrl, $acct, $metaSyncErrors);
        // "Angles tested" = distinct ads that actually spent budget this period.
        $metaAnglesTested += count(array_filter($adRows, fn($ad) => (float)($ad['spend'] ?? 0) > 0));

        foreach ($adRows as $ad) {
            $adSpend = (float)($ad['spend'] ?? 0.0);
            $adOrders = (int)round(metaPurchaseValue($ad['actions'] ?? []));
            $adRevenue = metaPurchaseValue($ad['action_values'] ?? []);
            if ($adOrders > 0) {
                $metaCreatives[] = [
                    'ad_id' => $ad['ad_id'] ?? '',
                    'name' => $ad['ad_name'] ?? 'Ad Creative',
                    'ctr' => number_format((float)($ad['ctr'] ?? 0.0), 1) . '%',
                    'cpa' => $adOrders > 0 ? '₹' . round($adSpend / $adOrders) : '—',
                    'orders' => $adOrders,
                    'revenue' => round($adRevenue),
                    'roas' => $adSpend > 0 ? round($adRevenue / $adSpend, 2) : 0
                ];
            }
        }

        // 4. Placement breakdown — which surface (Reels/Stories/Feed) actually won
        $pf = urlencode("spend,actions,action_values");
        $placementUrl = "https://graph.facebook.com/v21.0/{$acct}/insights?fields={$pf}&level=account&breakdowns=publisher_platform,platform_position&time_range=" . urlencode($timeRange) . "&limit=50&access_token=" . urlencode($metaToken);

        foreach (fetchMetaInsights($placementUrl, $acct, $metaSyncErrors) as $row) {
            $platform = ucwords(str_replace('_', ' ', $row['publisher_platform'] ?? 'unknown'));
            $position = ucwords(str_replace('_', ' ', $row['platform_position'] ?? ''));
            $label = $position ? "{$platform} {$position}" : $platform;
            $pSpend = (float)($row['spend'] ?? 0.0);
            $pRevenue = metaPurchaseValue($row['action_values'] ?? []);
            if (!isset($metaPlacementAgg[$label])) $metaPlacementAgg[$label] = ['spend' => 0, 'revenue' => 0];
            $metaPlacementAgg[$label]['spend'] += $pSpend;
            $metaPlacementAgg[$label]['revenue'] += $pRevenue;
        }
    }
    
    usort($metaCreatives, fn($a, $b) => $b['revenue'] <=> $a['revenue']);
    $metaCreatives = array_slice($metaCreatives, 0, 3);

    // Fetch actual creative previews (image/thumbnail/copy/CTA) only for the top 3 winners,
    // to avoid an expensive per-ad call across the whole account.
    foreach ($metaCreatives as &$topAd) {
        if (empty($topAd['ad_id'])) continue;
        $cf2 = urlencode("creative{thumbnail_url,image_url,body,object_story_spec}");
        $creativeUrl = "https://graph.facebook.com/v21.0/{$topAd['ad_id']}?fields={$cf2}&access_token=" . urlencode($metaToken);
        $chCr = curl_init($creativeUrl);
        curl_setopt($chCr, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($chCr, CURLOPT_TIMEOUT, 10);
        $respCr = curl_exec($chCr);
        curl_close($chCr);
        $crData = json_decode($respCr, true);
        $creative = $crData['creative'] ?? [];
        $storySpec = $creative['object_story_spec'] ?? [];
        $linkData = $storySpec['link_data'] ?? $storySpec['video_data'] ?? [];
        $topAd['image_url'] = $creative['thumbnail_url'] ?? $creative['image_url'] ?? '';
        $topAd['body'] = $creative['body'] ?? ($linkData['message'] ?? '');
        $topAd['cta'] = $linkData['call_to_action']['type'] ?? '';
    }
    unset($topAd);

    // Winning placement = highest-ROAS surface that actually spent meaningfully this period.
    $metaWinningPlacement = '—';
    $bestPlacementRoas = -1;
    foreach ($metaPlacementAgg as $label => $m) {
        if ($m['spend'] <= 0) continue;
        $roas = $m['revenue'] / $m['spend'];
        if ($roas > $bestPlacementRoas) { $bestPlacementRoas = $roas; $metaWinningPlacement = $label; }
    }

    $metaAdAudit = [
        'angles_tested' => $metaAnglesTested,
        'winning_placement' => $metaWinningPlacement,
        'winning_placement_roas' => $bestPlacementRoas > 0 ? round($bestPlacementRoas, 2) : 0,
        'winning_angle' => $metaCreatives[0]['name'] ?? '—'
    ];

    $syncMetaCount = count($metaCampaigns);

    // Work delivered: every change made in the ad accounts this month, from Meta's activity log,
    // counted by kind. Only counts are kept — no names of the people who made them.
    if (!$dailyOnly) {
        $wl = ['campaigns_launched' => 0, 'ad_sets_launched' => 0, 'ads_launched' => 0, 'creative_updates' => 0,
               'budget_changes' => 0, 'bid_changes' => 0, 'targeting_changes' => 0, 'status_changes' => 0, 'other_changes' => 0, 'total' => 0];
        $logOk = false;
        $since = strtotime($startDate . ' 00:00:00 +05:30');
        $until = strtotime($endDate . ' 23:59:59 +05:30');
        foreach ($accts as $acct) {
            if (!str_starts_with($acct, 'act_')) $acct = 'act_' . $acct;
            $actErrors = [];
            $acts = fetchMetaPaged("https://graph.facebook.com/v21.0/{$acct}/activities?fields=event_type,event_time,object_type&since={$since}&until={$until}&limit=500&access_token=" . urlencode($metaToken), $acct, $actErrors);
            if (!$actErrors) $logOk = true;
            foreach ($acts as $a) {
                $t = strtolower($a['event_type'] ?? '');
                if ($t === '') continue;
                $wl['total']++;
                if ($t === 'create_campaign_group') $wl['campaigns_launched']++;
                elseif ($t === 'create_campaign' || $t === 'create_ad_set') $wl['ad_sets_launched']++;
                elseif ($t === 'create_ad') $wl['ads_launched']++;
                elseif (str_contains($t, 'creative')) $wl['creative_updates']++;
                elseif (str_contains($t, 'budget') || str_contains($t, 'spend_cap')) $wl['budget_changes']++;
                elseif (str_contains($t, 'bid') || str_contains($t, 'optimization_goal')) $wl['bid_changes']++;
                elseif (str_contains($t, 'target') || str_contains($t, 'audience')) $wl['targeting_changes']++;
                elseif (str_contains($t, 'run_status') || str_contains($t, 'status')) $wl['status_changes']++;
                else $wl['other_changes']++;
            }
        }
        if ($logOk) $workLog['meta'] = $wl;
        else $syncWarnings[] = 'Meta did not share the account activity log, so the work-delivered slide has no Meta changes. The access token needs ads_read on the ad account.';
    }
}

// C. Google Ads API
if ($gAccessToken && !empty($int['google_ads_enabled']) && !empty($int['google_ads_customer_id'])) {
    $cust = str_replace('-', '', $int['google_ads_customer_id']);
    $devTok = getSetting('google_developer_token');
    $mcc = !empty($int['google_ads_mcc_id']) ? str_replace('-', '', $int['google_ads_mcc_id']) : $cust;

    // 1. Fetch daily logs (the only part mode=daily needs)
    $qDaily = "SELECT segments.date, metrics.cost_micros, metrics.conversions, metrics.conversions_value, metrics.impressions, metrics.clicks FROM campaign WHERE segments.date BETWEEN '{$startDate}' AND '{$endDate}'";
    $chD = curl_init("https://googleads.googleapis.com/" . GOOGLE_ADS_API_VERSION . "/customers/{$cust}/googleAds:search");
    curl_setopt($chD, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($chD, CURLOPT_POST, true);
    curl_setopt($chD, CURLOPT_TIMEOUT, 30);
    curl_setopt($chD, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($chD, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer {$gAccessToken}",
        "developer-token: {$devTok}",
        "login-customer-id: {$mcc}",
        "Content-Type: application/json"
    ]);
    curl_setopt($chD, CURLOPT_POSTFIELDS, json_encode(['query' => $qDaily]));
    $respD = curl_exec($chD);
    curl_close($chD);

    $googleDaily = [];
    $jsonD = json_decode((string)$respD, true);
    // An error used to come back as an empty result: Google looked "connected" with ₹0 and the
    // report simply left it out. Say why instead.
    $gErr = $jsonD['error']['message'] ?? (is_array($jsonD) && isset($jsonD[0]['error']['message']) ? $jsonD[0]['error']['message'] : null);
    if ($respD === false || $gErr !== null || !is_array($jsonD)) {
        $gCode = $jsonD['error']['code'] ?? ($jsonD[0]['error']['code'] ?? '');
        $hint = ((string)$gCode === '403' || stripos((string)$gErr, 'permission') !== false)
            ? ' The shared Google account has no access to this Google Ads account: give it access, or set the right manager (MCC) ID under Admin → Brands → Connections.'
            : '';
        $syncWarnings[] = 'Google Ads data was not pulled (' . ($gErr ?: 'no response from Google') . ').' . $hint;
    }
    foreach ($jsonD['results'] ?? [] as $row) {
        $m = $row['metrics'] ?? [];
        $day = $row['segments']['date'];
        if (!isset($googleDaily[$day])) {
            $googleDaily[$day] = ['spend' => 0, 'sales' => 0, 'orders' => 0, 'clicks' => 0, 'impressions' => 0];
        }
        // The REST API returns camelCase metric names (costMicros, conversionsValue); reading only
        // the snake_case GAQL names left Google spend and revenue at 0. Conversions are fractional
        // (data-driven attribution), so they're summed as-is and rounded once per day.
        $googleDaily[$day]['spend'] += (float)($m['costMicros'] ?? $m['cost_micros'] ?? 0.0) / 1e6;
        $googleDaily[$day]['sales'] += (float)($m['conversionsValue'] ?? $m['conversions_value'] ?? 0.0);
        $googleDaily[$day]['orders'] += (float)($m['conversions'] ?? 0);
        $googleDaily[$day]['clicks'] += (int)($m['clicks'] ?? 0);
        $googleDaily[$day]['impressions'] += (int)($m['impressions'] ?? 0);
    }

    if (!$dailyOnly) {
        // 2. Fetch campaigns details (including network/channel type, for the ad-structure audit)
        $q = "SELECT campaign.name, campaign.advertising_channel_type, metrics.cost_micros, metrics.conversions, metrics.conversions_value, metrics.impressions, metrics.clicks FROM campaign WHERE segments.date BETWEEN '{$startDate}' AND '{$endDate}' AND metrics.cost_micros > 0 ORDER BY metrics.cost_micros DESC LIMIT 500";

        $ch = curl_init("https://googleads.googleapis.com/" . GOOGLE_ADS_API_VERSION . "/customers/{$cust}/googleAds:search");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Authorization: Bearer {$gAccessToken}",
            "developer-token: {$devTok}",
            "login-customer-id: {$mcc}",
            "Content-Type: application/json"
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['query' => $q]));
        $resp = curl_exec($ch);
        curl_close($ch);

        $json = json_decode($resp, true);
        $googleNetworkAgg = [];
        foreach ($json['results'] ?? [] as $row) {
            $m = $row['metrics'] ?? [];
            $spend = (float)($m['costMicros'] ?? $m['cost_micros'] ?? 0.0) / 1e6;
            $revenue = (float)($m['conversionsValue'] ?? $m['conversions_value'] ?? 0.0);
            $orders = (int)round((float)($m['conversions'] ?? 0));
            $googleCampaigns[] = [
                'channel' => 'GOOGLE',
                'name' => $row['campaign']['name'] ?? 'Campaign',
                'spent' => round($spend),
                'sales' => round($revenue),
                'orders' => $orders,
                'roas' => $spend > 0 ? number_format($revenue / $spend, 1) . 'x' : '—'
            ];

            $network = ucwords(strtolower(str_replace('_', ' ', $row['campaign']['advertisingChannelType'] ?? $row['campaign']['advertising_channel_type'] ?? 'Unknown')));
            if (!isset($googleNetworkAgg[$network])) $googleNetworkAgg[$network] = ['spend' => 0, 'revenue' => 0];
            $googleNetworkAgg[$network]['spend'] += $spend;
            $googleNetworkAgg[$network]['revenue'] += $revenue;
        }

        // Winning network = highest-ROAS network that actually spent meaningfully this period.
        $googleWinningNetwork = '—';
        $bestNetworkRoas = -1;
        foreach ($googleNetworkAgg as $label => $m) {
            if ($m['spend'] <= 0) continue;
            $roas = $m['revenue'] / $m['spend'];
            if ($roas > $bestNetworkRoas) { $bestNetworkRoas = $roas; $googleWinningNetwork = $label; }
        }

        // 2b. Fetch top responsive search ad copy (for the creative preview slide)
        $googleSearchAds = [];
        $qAds = "SELECT ad_group_ad.ad.responsive_search_ad.headlines, ad_group_ad.ad.responsive_search_ad.descriptions, metrics.clicks, metrics.conversions_value, metrics.cost_micros FROM ad_group_ad WHERE segments.date BETWEEN '{$startDate}' AND '{$endDate}' AND metrics.cost_micros > 0 AND campaign.advertising_channel_type = 'SEARCH' ORDER BY metrics.conversions_value DESC LIMIT 3";
        $chAds = curl_init("https://googleads.googleapis.com/" . GOOGLE_ADS_API_VERSION . "/customers/{$cust}/googleAds:search");
        curl_setopt($chAds, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($chAds, CURLOPT_POST, true);
        curl_setopt($chAds, CURLOPT_TIMEOUT, 15);
        curl_setopt($chAds, CURLOPT_HTTPHEADER, [
            "Authorization: Bearer {$gAccessToken}",
            "developer-token: {$devTok}",
            "login-customer-id: {$mcc}",
            "Content-Type: application/json"
        ]);
        curl_setopt($chAds, CURLOPT_POSTFIELDS, json_encode(['query' => $qAds]));
        $respAds = curl_exec($chAds);
        curl_close($chAds);
        $adsJson = json_decode($respAds, true);
        foreach ($adsJson['results'] ?? [] as $row) {
            $rsa = $row['adGroupAd']['ad']['responsiveSearchAd'] ?? [];
            $headlines = array_map(fn($h) => $h['text'] ?? '', $rsa['headlines'] ?? []);
            $descriptions = array_map(fn($d) => $d['text'] ?? '', $rsa['descriptions'] ?? []);
            $m = $row['metrics'] ?? [];
            $aSpend = (float)($m['costMicros'] ?? $m['cost_micros'] ?? 0) / 1e6;
            $aRevenue = (float)($m['conversionsValue'] ?? $m['conversions_value'] ?? 0);
            $googleSearchAds[] = [
                'headline' => $headlines[0] ?? 'Search Ad',
                'description' => $descriptions[0] ?? '',
                'clicks' => (int)($m['clicks'] ?? 0),
                'roas' => $aSpend > 0 ? round($aRevenue / $aSpend, 2) : 0
            ];
        }

        // 2c. The top Google ads of any type (search, Demand Gen, display, video) with a picture
        // of each — an image asset's URL, or the YouTube thumbnail for video ads — for the
        // deck's Google "snip of top ad" and best-creatives slides.
        $googleTopAds = [];
        $gHeaders = [
            "Authorization: Bearer {$gAccessToken}",
            "developer-token: {$devTok}",
            "login-customer-id: {$mcc}",
            "Content-Type: application/json"
        ];
        $gSearch = function (string $query) use ($cust, $gHeaders) {
            $c = curl_init("https://googleads.googleapis.com/" . GOOGLE_ADS_API_VERSION . "/customers/{$cust}/googleAds:search");
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => $gHeaders, CURLOPT_POSTFIELDS => json_encode(['query' => $query])]);
            $r = json_decode(curl_exec($c), true);
            curl_close($c);
            return $r['results'] ?? [];
        };
        $adFields = [];
        foreach (['demand_gen_multi_asset_ad', 'demand_gen_video_responsive_ad', 'responsive_display_ad', 'video_responsive_ad', 'responsive_search_ad'] as $t) {
            $adFields[] = "ad_group_ad.ad.{$t}.headlines";
            $adFields[] = "ad_group_ad.ad.{$t}.descriptions";
        }
        $adFields = array_merge($adFields, [
            'ad_group_ad.ad.demand_gen_multi_asset_ad.marketing_images', 'ad_group_ad.ad.demand_gen_multi_asset_ad.square_marketing_images',
            'ad_group_ad.ad.demand_gen_video_responsive_ad.videos',
            'ad_group_ad.ad.responsive_display_ad.marketing_images', 'ad_group_ad.ad.video_responsive_ad.videos',
        ]);
        $topRows = $gSearch('SELECT campaign.name, campaign.advertising_channel_type, ad_group_ad.ad.type, ad_group_ad.ad.final_urls, '
            . implode(', ', $adFields) . ", metrics.cost_micros, metrics.conversions_value, metrics.clicks, metrics.impressions FROM ad_group_ad "
            . "WHERE segments.date BETWEEN '{$startDate}' AND '{$endDate}' AND metrics.cost_micros > 0 ORDER BY metrics.conversions_value DESC LIMIT 3");

        // Every asset the top ads point at, looked up in one query.
        $assetNames = [];
        $firstAsset = [];
        foreach ($topRows as $i => $row) {
            $ad = $row['adGroupAd']['ad'] ?? [];
            foreach ([['demandGenMultiAssetAd', 'marketingImages'], ['demandGenMultiAssetAd', 'squareMarketingImages'],
                      ['demandGenVideoResponsiveAd', 'videos'], ['responsiveDisplayAd', 'marketingImages'], ['videoResponsiveAd', 'videos']] as [$k, $f]) {
                $a = $ad[$k][$f][0]['asset'] ?? null;
                if ($a) { $firstAsset[$i] = $a; $assetNames[] = $a; break; }
            }
        }
        $assetInfo = [];
        if ($assetNames) {
            $list = implode(',', array_map(fn($n) => "'" . addslashes($n) . "'", array_unique($assetNames)));
            foreach ($gSearch("SELECT asset.resource_name, asset.type, asset.image_asset.full_size.url, asset.youtube_video_asset.youtube_video_id FROM asset WHERE asset.resource_name IN ({$list})") as $row) {
                $assetInfo[$row['asset']['resourceName']] = $row['asset'];
            }
        }

        foreach ($topRows as $i => $row) {
            $ad = $row['adGroupAd']['ad'] ?? [];
            $body = [];
            foreach ($ad as $v) { if (is_array($v) && isset($v['headlines'])) { $body = $v; break; } }
            $headline = $body['headlines'][0]['text'] ?? '';
            $description = $body['descriptions'][0]['text'] ?? '';
            $asset = $assetInfo[$firstAsset[$i] ?? ''] ?? [];
            $videoId = $asset['youtubeVideoAsset']['youtubeVideoId'] ?? '';
            $image = $asset['imageAsset']['fullSize']['url'] ?? ($videoId ? "https://i.ytimg.com/vi/{$videoId}/hqdefault.jpg" : '');
            $m = $row['metrics'] ?? [];
            $spend = (float)($m['costMicros'] ?? 0) / 1e6;
            $revenue = (float)($m['conversionsValue'] ?? 0);
            $clicks = (int)($m['clicks'] ?? 0);
            $impr = (int)($m['impressions'] ?? 0);
            $googleTopAds[] = [
                'campaign' => $row['campaign']['name'] ?? '',
                'format' => [
                    'DEMAND_GEN_VIDEO_RESPONSIVE_AD' => 'Demand Gen video', 'DEMAND_GEN_MULTI_ASSET_AD' => 'Demand Gen image',
                    'DEMAND_GEN_CAROUSEL_AD' => 'Demand Gen carousel', 'RESPONSIVE_DISPLAY_AD' => 'Display',
                    'VIDEO_RESPONSIVE_AD' => 'YouTube video', 'RESPONSIVE_SEARCH_AD' => 'Search',
                ][$ad['type'] ?? ''] ?? ucwords(strtolower(str_replace('_', ' ', preg_replace('/_AD$/', '', $ad['type'] ?? '')))),
                'headline' => $headline,
                'description' => $description,
                'image_url' => $image,
                'video_url' => $videoId ? "https://www.youtube.com/watch?v={$videoId}" : '',
                'final_url' => $ad['finalUrls'][0] ?? '',
                'spend' => round($spend),
                'revenue' => round($revenue),
                'clicks' => $clicks,
                'ctr' => $impr > 0 ? round($clicks / $impr * 100, 2) : 0,
                'roas' => $spend > 0 ? round($revenue / $spend, 2) : 0,
            ];
        }

        // Work delivered: the account's change history this month, counted by kind. Google keeps
        // change history queryable for 30 days only, so an older month is counted from day 30
        // back and marked partial.
        $ceStart = max(strtotime($startDate), strtotime('-29 days'));
        $ceEnd = strtotime($endDate . ' 23:59:59');
        if ($ceStart <= $ceEnd) {
            $ceRows = $gSearch("SELECT change_event.change_date_time, change_event.change_resource_type, change_event.resource_change_operation, change_event.changed_fields FROM change_event WHERE change_event.change_date_time >= '" . date('Y-m-d H:i:s', $ceStart) . "' AND change_event.change_date_time <= '" . date('Y-m-d H:i:s', $ceEnd) . "' ORDER BY change_event.change_date_time DESC LIMIT 10000");
            $gwl = ['campaigns_launched' => 0, 'ad_groups_launched' => 0, 'ads_launched' => 0, 'keywords_added' => 0, 'creative_updates' => 0,
                    'budget_changes' => 0, 'bid_changes' => 0, 'targeting_changes' => 0, 'status_changes' => 0, 'other_changes' => 0, 'total' => 0,
                    'partial' => strtotime($startDate) < $ceStart, 'counted_from' => date('Y-m-d', $ceStart)];
            foreach ($ceRows as $r) {
                $ce = $r['changeEvent'] ?? [];
                $type = $ce['changeResourceType'] ?? '';
                $op = $ce['resourceChangeOperation'] ?? '';
                $fields = strtolower(is_array($ce['changedFields'] ?? null) ? implode(',', $ce['changedFields']) : (string)($ce['changedFields'] ?? ''));
                $gwl['total']++;
                if ($op === 'CREATE' && $type === 'CAMPAIGN') $gwl['campaigns_launched']++;
                elseif ($op === 'CREATE' && $type === 'AD_GROUP') $gwl['ad_groups_launched']++;
                elseif ($op === 'CREATE' && $type === 'AD_GROUP_AD') $gwl['ads_launched']++;
                elseif ($op === 'CREATE' && $type === 'AD_GROUP_CRITERION') $gwl['keywords_added']++;
                elseif (in_array($type, ['ASSET', 'AD', 'AD_GROUP_ASSET', 'CAMPAIGN_ASSET', 'ASSET_GROUP', 'ASSET_GROUP_ASSET'], true)) $gwl['creative_updates']++;
                elseif ($type === 'CAMPAIGN_BUDGET' || str_contains($fields, 'budget')) $gwl['budget_changes']++;
                elseif (preg_match('/bidding|target_cpa|target_roas|cpc_bid|bid_modifier/', $fields)) $gwl['bid_changes']++;
                elseif (str_contains($type, 'CRITERION')) $gwl['targeting_changes']++;
                elseif (str_contains($fields, 'status')) $gwl['status_changes']++;
                else $gwl['other_changes']++;
            }
            $workLog['google'] = $gwl;
        }

        $googleAdAudit = [
            'networks_tested' => count($googleNetworkAgg),
            'winning_network' => $googleWinningNetwork,
            'winning_network_roas' => $bestNetworkRoas > 0 ? round($bestNetworkRoas, 2) : 0
        ];
    }

    $syncGoogleAdsCount = count($googleCampaigns);
}

// D. GA4 API
if (!$dailyOnly && $gAccessToken && !empty($int['ga4_property_id'])) {
    $gaPid = $int['ga4_property_id'];
    
    // 1. Fetch channel grouping metrics
    $ch = curl_init("https://analyticsdata.googleapis.com/v1beta/properties/{$gaPid}:runReport");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer {$gAccessToken}",
        "Content-Type: application/json"
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'dateRanges' => [['startDate' => $startDate, 'endDate' => $endDate]],
        // sessionDefaultChannelGroup is the current name (…Grouping was retired). Orders are
        // ecommercePurchases and revenue is purchaseRevenue: the old `conversions` metric counted
        // every key event (sign-ups, leads, add-to-carts marked as key events), which inflated the
        // conversion rate, and totalRevenue also includes ad and subscription revenue.
        'dimensions' => [['name' => 'sessionDefaultChannelGroup']],
        'metrics' => [['name' => 'sessions'], ['name' => 'ecommercePurchases'], ['name' => 'purchaseRevenue']]
    ]));
    $resp = curl_exec($ch);
    curl_close($ch);

    $ga4Data = json_decode($resp, true);
    if (!empty($ga4Data['error'])) {
        $syncWarnings[] = 'GA4 traffic channels were not pulled (' . ($ga4Data['error']['message'] ?? 'request refused') . ').';
    }
    // Every channel GA4 counts as earned or owned, under the deck's labels. Paid groups (Paid
    // Search, Paid Social, Cross-network, Display…) are left out: the ad slides cover them.
    $lmap = [
        'Organic Search' => 'SEO / Search',
        'Direct' => 'Direct',
        'Organic Social' => 'Social Organic',
        'Referral' => 'Referral',
        'Email' => 'Email',
        'Organic Shopping' => 'Organic Shopping',
        'Organic Video' => 'Organic Video',
        'SMS' => 'SMS',
        'Mobile Push Notifications' => 'Push',
    ];

    foreach ($ga4Data['rows'] ?? [] as $row) {
        $orig = $row['dimensionValues'][0]['value'] ?? '';
        $lbl = $lmap[$orig] ?? null;
        if (!$lbl) continue;

        $sessions = (int)($row['metricValues'][0]['value'] ?? 0);
        $orders = (int)round((float)($row['metricValues'][1]['value'] ?? 0));
        $revenue = (float)($row['metricValues'][2]['value'] ?? 0.0);

        $ga4Channels[$lbl] = [
            'sessions' => $sessions,
            'orders' => $orders,
            'convRate' => $sessions > 0 ? number_format(($orders / $sessions) * 100, 2, '.', '') : '0.00',
            'revenue' => round($revenue)
        ];
    }
    // Biggest first, so the deck shows the channels that matter.
    uasort($ga4Channels, fn($a, $b) => $b['sessions'] <=> $a['sessions']);

    $syncGA4Count = count($ga4Data['rows'] ?? []);

    // 2. The monthly deck's conversion funnel: how many sessions reached each ecommerce step.
    // Counted in sessions, not events — one shopper can fire begin_checkout several times, and
    // raw event counts made checkouts outnumber add-to-carts (with a "0% drop-off" between them).
    $ch3 = curl_init("https://analyticsdata.googleapis.com/v1beta/properties/{$gaPid}:runReport");
    curl_setopt($ch3, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch3, CURLOPT_POST, true);
    curl_setopt($ch3, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch3, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer {$gAccessToken}",
        "Content-Type: application/json"
    ]);
    curl_setopt($ch3, CURLOPT_POSTFIELDS, json_encode([
        'dateRanges' => [['startDate' => $startDate, 'endDate' => $endDate]],
        'dimensions' => [['name' => 'eventName']],
        'metrics' => [['name' => 'sessions']],
        'dimensionFilter' => [
            'filter' => [
                'fieldName' => 'eventName',
                'inListFilter' => ['values' => ['session_start', 'view_item', 'add_to_cart', 'begin_checkout', 'purchase']]
            ]
        ]
    ]));
    $resp3 = curl_exec($ch3);
    curl_close($ch3);

    $ga4EventData = json_decode($resp3, true);
    $ga4Funnel = ['basis' => 'sessions', 'session_start' => 0, 'view_item' => 0, 'add_to_cart' => 0, 'begin_checkout' => 0, 'purchase' => 0];
    foreach ($ga4EventData['rows'] ?? [] as $row) {
        $ev = $row['dimensionValues'][0]['value'] ?? '';
        $cnt = (int)($row['metricValues'][0]['value'] ?? 0);
        if (isset($ga4Funnel[$ev])) $ga4Funnel[$ev] = $cnt;
    }
}

// E. GSC API
if (!$dailyOnly && $gAccessToken && !empty($int['gsc_site_url'])) {
    $gscUrl = urlencode($int['gsc_site_url']);
    
    // Query landing pages (limit 5)
    $chPages = curl_init("https://www.googleapis.com/webmasters/v3/sites/{$gscUrl}/searchAnalytics/query");
    curl_setopt($chPages, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($chPages, CURLOPT_POST, true);
    curl_setopt($chPages, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer {$gAccessToken}",
        "Content-Type: application/json"
    ]);
    curl_setopt($chPages, CURLOPT_POSTFIELDS, json_encode([
        'startDate' => $startDate,
        'endDate' => $endDate,
        'dimensions' => ['page'],
        'rowLimit' => 5
    ]));
    $respPages = curl_exec($chPages);
    curl_close($chPages);
    
    $pagesData = json_decode($respPages, true);
    foreach ($pagesData['rows'] ?? [] as $r) {
        $gscPages[] = [
            'page' => $r['keys'][0],
            'clicks' => $r['clicks'],
            'impressions' => $r['impressions'],
            'ctr' => number_format($r['ctr'] * 100, 1) . '%',
            'position' => number_format($r['position'], 1)
        ];
    }
    
    // Query organic search keywords (limit 5)
    $chQueries = curl_init("https://www.googleapis.com/webmasters/v3/sites/{$gscUrl}/searchAnalytics/query");
    curl_setopt($chQueries, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($chQueries, CURLOPT_POST, true);
    curl_setopt($chQueries, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer {$gAccessToken}",
        "Content-Type: application/json"
    ]);
    curl_setopt($chQueries, CURLOPT_POSTFIELDS, json_encode([
        'startDate' => $startDate,
        'endDate' => $endDate,
        'dimensions' => ['query'],
        'rowLimit' => 5
    ]));
    $respQueries = curl_exec($chQueries);
    curl_close($chQueries);
    
    $queriesData = json_decode($respQueries, true);
    foreach ($queriesData['rows'] ?? [] as $r) {
        $gscQueries[] = [
            'query' => $r['keys'][0],
            'clicks' => $r['clicks'],
            'impressions' => $r['impressions'],
            'ctr' => number_format($r['ctr'] * 100, 1) . '%',
            'position' => number_format($r['position'], 1)
        ];
    }
    
    $syncGSCCount = count($gscQueries);
    if (!empty($pagesData['error'])) {
        $syncWarnings[] = 'Search Console was not pulled (' . ($pagesData['error']['message'] ?? 'request refused') . ').';
    }
    // Search Console publishes each day's data 2–3 days late; a deck built right after month-end
    // would otherwise show a month missing its last days without saying so.
    if (strtotime($endDate) > strtotime('-3 days')) {
        $syncWarnings[] = 'Search Console data for the last 2–3 days of the month is not published yet, so its clicks and impressions will be slightly low. Pull again after ' . date('j M', strtotime($endDate . ' +3 days')) . ' for the final figures.';
    }
}

// ── SAVE DAY-LEVEL STATISTICS TO DATABASE ──
// Retrieve or create the brand's budget_months row for this period. The real schema
// (see install.sql / api/budget.php) keys this by (brand_id, year, month) with a `label`
// column — this previously queried a `month_label` column that doesn't exist and an INSERT
// missing several NOT NULL columns (year, month, channels), which is why every sync failed
// outright with "Unknown column 'month_label'" as soon as it reached this point.
// Resolved per day: a range can cross a month boundary (a weekly pull covers two weeks), and
// filing every day under the start date's month left the later days as duplicate rows under
// the wrong month, which aggregateStats() (it reads by brand + date) then double-counted.
$monthIds = [];
$monthIdFor = function (string $date) use (&$monthIds, $brand): string {
    $dt = new DateTime($date);
    $year = (int)$dt->format('Y');
    $month = (int)$dt->format('n');
    $key = "$year-$month";
    if (isset($monthIds[$key])) return $monthIds[$key];

    $monthRow = dbGet('SELECT id FROM budget_months WHERE brand_id=? AND year=? AND month=?', [$brand['id'], $year, $month]);
    if (!$monthRow) {
        $monthId = uuid4();
        dbRun('INSERT INTO budget_months (id, brand_id, label, year, month, total_days, revenue_target, overall_roas, channels, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$monthId, $brand['id'], $dt->format('F Y'), $year, $month, (int)$dt->format('t'), 0, 3.0, '{}', 'auto-sync']);
    } else {
        $monthId = $monthRow['id'];
    }
    return $monthIds[$key] = $monthId;
};

// With no ad/storefront source connected there is nothing to write, and running the loop would
// only clear Meta/Google/Shopify numbers someone typed in by hand. The weekly builder syncs as
// soon as it opens, so an unconnected brand must leave budget_days untouched.
if (!$connected['shopify'] && !$connected['meta'] && !$connected['google_ads']) {
    $dates = [];
}

foreach ($dates as $date) {
    $monthId = $monthIdFor($date);

    // 1. Get or create budget day row
    // A day typed without its date is still that day: found by its number.
    $dayRow = dbGet('SELECT id, channels_json, entered_by FROM budget_days WHERE month_id=? AND (day_date=? OR day_number=?) ORDER BY day_number=? DESC LIMIT 1', [$monthId, $date, (int)date('j', strtotime($date)), (int)date('j', strtotime($date))]);

    // When sync runs, refresh API-connected channels (shopify, meta, google) in $existingChannels,
    // while preserving any manual channels (email_marketing, whatsapp, marketplace, retention) intact.

    $existingChannels = [];
    if ($dayRow && !empty($dayRow['channels_json'])) {
        $existingChannels = json_decode($dayRow['channels_json'], true) ?: [];
    }

    // Clear any channel that isn't currently enabled/configured for this brand. Without this,
    // a channel that was ever synced once (or manually entered, or connected and later
    // disconnected) keeps showing its last real numbers forever — every subsequent report for
    // this brand would silently display stale spend/ROAS for an integration that's now off,
    // with no way to tell from the deck that it's not actually connected.
    //   Days a person entered (entered_by is set) are the exception: for a source that isn't
    // connected their typed numbers are the only data there is, so keep them.
    if (empty($dayRow['entered_by'])) {
        if (empty($int['shopify_enabled']) || empty($int['shopify_subdomain'])) unset($existingChannels['shopify']);
        if (empty($int['meta_ad_account_ids'])) unset($existingChannels['meta']);
        if (empty($int['google_ads_enabled']) || empty($int['google_ads_customer_id'])) unset($existingChannels['google']);
    }

    // Shopify storefront values
    $shopifySales = 0.0;
    $shopifyOrders = 0;
    $customersAcquired = 0;
    
    // A day with no orders is a real zero once Shopify has answered.
    if (isset($shopifyGross[$date]) && !isset($shopifyDaily[$date])) $shopifyDaily[$date] = ['sales' => 0, 'orders' => 0, 'new_cust' => 0];
    if (isset($shopifyDaily[$date])) {
        $gross = $shopifyGross[$date] ?? $existingChannels['shopify']['gross'] ?? null;
        $shopifySales = $shopifyDaily[$date]['sales'];
        $shopifyOrders = $shopifyDaily[$date]['orders'];
        $customersAcquired = $shopifyDaily[$date]['new_cust'];
        
        $existingChannels['shopify'] = [
            'spend' => 0.0,
            'sales' => $shopifySales,
            'conversions' => $shopifyOrders,
            'customers_acquired' => $customersAcquired,
            'roas' => 0.0
        ] + ($gross === null ? [] : ['gross' => $gross]);
    }
    
    // Meta Ads daily values
    $metaSpend = 0.0;
    $metaSales = 0.0;
    $metaOrders = 0;
    $metaClicks = 0;
    $metaImpressions = 0;
    
    if (isset($metaDaily[$date])) {
        $metaSpend = $metaDaily[$date]['spend'];
        $metaSales = $metaDaily[$date]['sales'];
        $metaOrders = $metaDaily[$date]['orders'];
        $metaClicks = $metaDaily[$date]['clicks'];
        $metaImpressions = $metaDaily[$date]['impressions'];
        
        $existingChannels['meta'] = [
            'spend' => $metaSpend,
            'sales' => $metaSales,
            'conversions' => $metaOrders,
            'clicks' => $metaClicks,
            'sessions' => $metaImpressions,
            'roas' => $metaSpend > 0 ? $metaSales / $metaSpend : 0.0
        ];
    }
    
    // Google Ads daily values
    $googleSpend = 0.0;
    $googleSales = 0.0;
    $googleOrders = 0;
    $googleClicks = 0;
    $googleImpressions = 0;
    
    if (isset($googleDaily[$date])) {
        $googleSpend = $googleDaily[$date]['spend'];
        $googleSales = $googleDaily[$date]['sales'];
        $googleOrders = (int)round($googleDaily[$date]['orders']);
        $googleClicks = $googleDaily[$date]['clicks'];
        $googleImpressions = $googleDaily[$date]['impressions'];
        
        $existingChannels['google'] = [
            'spend' => $googleSpend,
            'sales' => $googleSales,
            'conversions' => $googleOrders,
            'clicks' => $googleClicks,
            'sessions' => $googleImpressions,
            'roas' => $googleSpend > 0 ? $googleSales / $googleSpend : 0.0
        ];
    }
    
    $chJson = json_encode($existingChannels);
    $dayNum = date('j', strtotime($date));
    
    if ($dayRow) {
        dbRun('UPDATE budget_days SET channels_json=?, day_date=COALESCE(day_date,?) WHERE id=?', [$chJson, $date, $dayRow['id']]);
    } else {
        // budget_days has no spend_real/sales_real/conversions_real columns (those don't exist —
        // real per-channel numbers live entirely in channels_json, which is what aggregateStats()
        // actually reads) and brand_id is NOT NULL with no default, so it must be supplied here.
        dbRun(
            'INSERT INTO budget_days (id, month_id, brand_id, day_number, day_date, channels_json) VALUES (?,?,?,?,?,?)',
            [uuid4(), $monthId, $brand['id'], $dayNum, $date, $chJson]
        );
    }
}

// ── SHOPIFY'S OWN REPORTS: attribution, store funnel, customer cohorts ──
// The numbers the brand sees in its Shopify admin. Each replaces our own working of the same
// thing only when Shopify answers; otherwise the order-based figures above stay.
$shopifyFunnel = null;
if (!$dailyOnly && $shopifyToken !== '' && !empty($sub)) {
    $qa = shopifyQlAttribution($sub, $shopifyToken, $startDate, $endDate);
    if (!isset($qa['error']) && $qa['rows']) {
        $metaNames = array_merge(array_column($metaCampaigns, 'name'), array_column($metaCreatives, 'name'));
        $mapped = shopifyAttributionChannels($qa['rows'], $metaNames);
        $shopifyCampaigns = $mapped['channels'];
        $shopifyAttributionMeta = [
            'model' => 'last non-direct click',
            'source' => 'shopify_analytics',
            'basis' => 'total sales, as Shopify reports them',
            'orders' => array_sum(array_column($shopifyCampaigns, 'orders')),
            'revenue' => round(array_sum(array_column($shopifyCampaigns, 'revenue')), 2),
            'meta_folded_orders' => $mapped['meta_folded']['orders'],
            'meta_folded_revenue' => round($mapped['meta_folded']['sales'], 2),
        ];
        // The same channels in gross sales, for decks whose store total is gross (reports.php picks).
        if (!in_array(null, array_column($qa['rows'], 'gross'), true)) {
            $shopifyAttributionMeta['gross_channels'] = shopifyAttributionChannels(array_map(fn($r) => ['sales' => $r['gross']] + $r, $qa['rows']), $metaNames)['channels'];
        }
    } elseif (isset($qa['error'])) {
        $syncWarnings[] = "Shopify's attribution report did not load ({$qa['error']}), so the attribution slide uses each order's customer journey instead.";
    }
    $qf = shopifyQlFunnel($sub, $shopifyToken, $startDate, $endDate);
    if (!isset($qf['error'])) $shopifyFunnel = $qf;
    $qc = shopifyQlCohorts($sub, $shopifyToken, $endDate);
    if (!isset($qc['error'])) $cohortMatrix = $qc['rows'];
    else $syncWarnings[] = "Shopify's cohort report did not load ({$qc['error']}), so the retention slide uses order history instead.";
}

// ── COMPILE METADATA PACKAGE FOR MONTHLY REPORTS CREATOR ──
// Surface anything that silently degraded to empty/partial data instead of leaving the caller
// to guess why a source came back thin: the shared-Google-OAuth gate (set earlier), plus any
// per-Meta-account fetch failures collected during the sync above.
$warnings = $syncWarnings ?? [];
foreach (($metaSyncErrors ?? []) as $acct => $msgs) {
    foreach ($msgs as $msg) {
        $warnings[] = "Meta account {$acct}: {$msg}";
    }
}

// When each month was last filled, for the Budget Tracker.
if ($dates) foreach (array_unique(array_map(fn($d) => substr($d, 0, 7), $dates)) as $ym)
    dbRun('INSERT INTO budget_sync (brand_id,ym,done_at,note) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE done_at=VALUES(done_at),note=VALUES(note)', [$brand['id'], $ym, gmdate('Y-m-d H:i:s'), mb_substr(implode(' ', $warnings), 0, 900)]);

$outData = [
    'ok' => true,
    'warnings' => $warnings,
    'connected' => $connected,
    'sync_shopify' => $syncShopifyCount,
    'sync_meta' => $syncMetaCount,
    'sync_google_ads' => $syncGoogleAdsCount,
    'sync_ga4' => $syncGA4Count,
    'sync_gsc' => $syncGSCCount,
    'meta_campaigns' => $metaCampaigns,
    'meta_creatives' => $metaCreatives,
    'meta_ad_audit' => $metaAdAudit,
    'google_campaigns' => $googleCampaigns,
    'google_ad_audit' => $googleAdAudit,
    'google_search_ads' => $googleSearchAds,
    'google_top_ads' => $googleTopAds,
    'ga4_channels' => $ga4Channels,
    'ga4_funnel' => $ga4Funnel,
    'gsc_pages' => $gscPages,
    'gsc_queries' => $gscQueries,
    'shopify_products' => $shopifyProducts,
    'shopify_locations' => $shopifyLocations,
    'shopify_campaigns' => $shopifyCampaigns,
    'shopify_attribution' => $shopifyAttributionMeta,
    'work_log' => $workLog,
    'shopify_funnel' => $shopifyFunnel,
    'cohort_source' => isset($qc) && !isset($qc['error']) ? 'shopify_cohorts' : 'orders',
    'cohort_matrix' => $cohortMatrix
];

if (php_sapi_name() === 'cli') {
    echo "Sync complete!\n";
    echo json_encode($outData, JSON_PRETTY_PRINT) . "\n";
} else {
    json_out($outData);
}
