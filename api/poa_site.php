<?php
// Reads a brand's website the way a visitor does: home page, top products and policies, about ten short
// requests once a week. Keeps short page texts and the faults found, never the pages themselves.

/** Only public web addresses: an address typed by a person must never reach the server's own network. */
function siteHost(string $url): string {
    $p = parse_url($url); $h = strtolower($p['host'] ?? '');
    if (!in_array($p['scheme'] ?? '', ['http', 'https'], true) || $h === '' || isset($p['user']) || !empty($p['port'])) throw new RuntimeException('this is not a website address');
    if (getenv('DATA_TEST_BASE')) return $h;
    $ip = filter_var($h, FILTER_VALIDATE_IP) ? $h : gethostbyname($h);
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) throw new RuntimeException('the website address was not found');
    return $h . '|' . $ip;
}
/** One page: [status, text of the page (first 1 MB), milliseconds to the first byte, final address] */
function siteGet(string $url, int $wait = 12, array $headers = []): array {
    for ($i = 0; $i < 4; $i++) {
        [$host, $ip] = explode('|', siteHost($url) . '|'); $body = ''; $to = '';
        $ch = curl_init(($t = getenv('DATA_TEST_BASE')) ? $t . '/' . preg_replace('#^https?://#', '', $url) : $url);
        curl_setopt_array($ch, [CURLOPT_TIMEOUT => $wait, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'DigifyceSiteCheck/1.0', CURLOPT_HTTPHEADER => array_merge(['Accept: text/html,application/xml'], $headers),
            CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$body) { $body .= $d; return strlen($body) > 1048576 ? 0 : strlen($d); },
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$to) { if (stripos($h, 'location:') === 0) $to = trim(substr($h, 9)); return strlen($h); }]);
        if ($ip !== '') curl_setopt($ch, CURLOPT_RESOLVE, ["$host:443:$ip", "$host:80:$ip"]);
        curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $ms = (int)(curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME) * 1000); curl_close($ch);
        if ($code >= 300 && $code < 400 && $to !== '') { $url = siteJoin($url, $to); continue; }
        return [$code, $body, $ms, $url];
    }
    return [0, '', 0, $url];
}
function siteJoin(string $base, string $u): string {
    $u = html_entity_decode($u); $p = parse_url($base); $root = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '');
    return preg_match('#^https?://#i', $u) ? $u : (str_starts_with($u, '//') ? 'https:' . $u : $root . '/' . ltrim($u, '/'));
}
function siteText(string $h): string {
    $h = preg_replace('#<(script|style|noscript|svg|template|select)\b.*?</\1>#is', ' ', $h) ?? $h;
    if (preg_match('#<main\b.*?</main>#is', $h, $m)) $h = $m[0]; elseif (preg_match('#<body\b.*#is', $h, $m)) $h = $m[0];
    $t = html_entity_decode(strip_tags(preg_replace('#<(?:br|/?(?:p|div|li|h\d|td|tr|section|button|a|span))\b[^>]*>#i', "\n", $h) ?? $h), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace(['/[^\S\n]+/u', '/\s*\n\s*/u'], [' ', ' | '], mb_convert_encoding($t, 'UTF-8', 'UTF-8')) ?? '');
}

function pdSite(array $b): array {
    $start = time(); $home = $b['site']; $pages = []; $f = []; $skip = 0;
    $add = function (string $page, string $title, string $saw, string $fix) use (&$f) { $f[] = compact('page', 'title', 'saw', 'fix'); };
    [$code, $h, $ms, $home] = siteGet($home, 15);
    if ($code !== 200 || $h === '') throw new RuntimeException($code ? "the website answered with error $code" : 'the website did not answer');
    $host = parse_url($home, PHP_URL_HOST);
    $same = fn(string $u) => preg_replace('/^www\./', '', (string)parse_url($u, PHP_URL_HOST)) === preg_replace('/^www\./', '', (string)$host);
    $path = fn(string $u) => rtrim((string)(parse_url($u, PHP_URL_PATH) ?: '/'), '/') ?: '/';
    // Pages worth reading: products linked most from the home page, then the policies.
    preg_match_all('#href="([^"\#]+)"#i', $h, $m); $n = [];
    foreach ($m[1] as $u) { $u = siteJoin($home, $u); if ($same($u)) { $k = $path($u); $n[$k] = ($n[$k] ?? 0) + 1; } }
    arsort($n); $prod = array_slice(array_filter(array_keys($n), fn($k) => preg_match('#/products?/[^/]+$#', $k)), 0, 3);
    $pol = array_slice(array_filter(array_keys($n), fn($k) => preg_match('#(shipping|delivery|refund|return)#i', $k)), 0, 2);
    $read = function (string $k, string $kind, int $code, string $h, int $ms) use (&$pages, $add) {
        $one = fn(string $re) => preg_match($re, $h, $m) ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
        $text = siteText($h); if (preg_match('/review[-_]?count/i', $h) && preg_match('/reviewcount\s*=\s*\d+/i', $h) && str_contains($h, 'Math.random')) $add($k, 'The review count is written by code', 'A script on the page makes up the number of reviews shown', 'Show the real count from the review app. A made-up count can break ad and consumer rules'); preg_match_all('#<img\b[^>]*>#i', $h, $im); $bare = count(array_filter($im[0], fn($x) => !preg_match('/\balt="[^"]+"/i', $x)));
        $pages[$k] = ['kind' => $kind, 'title' => mb_substr($one('#<title[^>]*>(.*?)</title>#is'), 0, 150), 'text' => mb_substr($text, 0, $kind === 'policy' ? 1500 : 3500)];
        if ($kind !== 'policy' && !preg_match('#<meta[^>]+name="description"[^>]+content="[^"]{20,}#i', $h)) $add($k, 'No description for Google', 'The page has no meta description, so Google picks random text for the result', 'Write a 150-letter description with the product, the age or size, and the price');
        if ($kind !== 'policy' && $one('#<h1[^>]*>(.*?)</h1>#is') === '') $add($k, 'The main heading is empty', 'The page has no words in its main heading (H1)', 'Add a heading that says what is sold and for whom');
        if (count($im[0]) >= 8 && $bare / count($im[0]) > 0.5) $add($k, 'Images have no description', "$bare of " . count($im[0]) . ' images have no alt text', 'Name each image, starting with the product photos');
        if ($ms > 1500) $add($k, 'The page starts slowly', 'The first answer took ' . round($ms / 1000, 1) . ' seconds', 'Remove apps that are not used and check the theme');
        return $text;
    };
    $jina = function (string $u, string $as) { $key = getSetting('jina_api_key'); return siteGet('https://r.jina.ai/' . $u, 25, array_merge(["X-Return-Format: $as"], $key ? ["Authorization: Bearer $key"] : [])); };
    $read('/', 'home', $code, $h, $ms); unset($h); $full = [];
    foreach ([['product', $prod], ['policy', $pol]] as [$kind, $list]) foreach ($list as $k) {
        if (time() - $start > 60) { $skip++; continue; }
        usleep(getenv('DATA_TEST_BASE') ? 1000 : 1000000);
        [$code, $h, $ms] = siteGet($u = siteJoin($home, $k));
        if ($code === 200) $full[$k] = [$kind, $read($k, $kind, $code, $h, $ms)];
        elseif (in_array($code, [403, 429, 503], true)) {      // the store limits automatic readers, so use the reader the tool already has
            [$c2, $t] = $jina($u, 'html');
            if ($c2 === 200 && strlen($t) > 2000) $full[$k] = [$kind, $read($k, $kind, 200, $t, 0)];
            else $skip++;
        } elseif ($code >= 400) $add($k, 'A linked page does not open', "The home page links to it and it answers with error $code", 'Fix or remove the link'); else $skip++;
        unset($h, $t);
        // Apps add prices, badges and timers after the page opens, so take the text a visitor sees.
        if ($kind === 'product' && isset($full[$k])) { [$c2, $t] = $jina($u, 'text'); if ($c2 === 200 && mb_strlen($t) > 300) { $t = preg_replace('/\s*\n\s*/', ' | ', mb_convert_encoding(strip_tags($t), 'UTF-8', 'UTF-8')); if ($i = mb_stripos($t, 'regular price')) $t = mb_substr($t, max(0, $i - 150)); $full[$k][1] = $t . ' | ' . $full[$k][1]; $pages[$k]['text'] = mb_substr($t, 0, 3500); } }
    }
    // Faults only seen by comparing.
    $seen = [];
    foreach ($full as $k => [$kind, $t]) { if ($kind !== 'product') continue;
        preg_match_all('/\b([\d,]+)\s+(?:verified\s+|customer\s+)?(?:reviews?|ratings?)\b/i', $t, $m); $c = array_filter(array_map(fn($x) => (int)str_replace(',', '', $x), $m[1]));
        if ($c && max($c) >= 20 && max($c) >= 5 * min($c)) $add($k, 'Two different review counts', 'The page says "' . max($c) . '" reviews in one place and "' . min($c) . '" in another', 'Show only the real count. A number customers can disprove costs trust');
        if (preg_match('/\bhours?\b.{0,40}\bmin(?:ute)?s?\b.{0,40}\bsec(?:ond)?s?\b/is', $t)) $add($k, 'Countdown timer on the page', 'The page shows an offer with a running timer', 'Keep it only if the offer really ends. A timer that restarts each day costs trust');
        preg_match_all('/[“"]([^”"|]{45,300})[”"]/u', $t, $m); foreach (array_unique($m[1]) as $q) $seen[$q][] = $k;
    }
    $rep = array_filter($seen, fn($x) => count($x) >= 2); if (count($rep) >= 3) $add(implode(', ', array_slice(array_keys(array_filter($full, fn($x) => $x[0] === 'product')), 0, 3)), 'The same reviews on every product', count($rep) . ' identical customer quotes are on more than one product page', 'Show reviews of that product only');
    // Forgotten pages: only names that look like leftovers are opened.
    [$c, $sm] = siteGet(siteJoin($home, '/sitemap.xml')); $names = [];
    if ($c === 200 && preg_match('#<loc>([^<]*sitemap_pages[^<]*)#i', $sm, $m) && $same($u = html_entity_decode($m[1]))) { [, $sm] = siteGet($u); preg_match_all('#<loc>([^<]+)#i', $sm, $m); $names = $m[1]; }
    $junk = array_filter($names, fn($u) => $same($u) && preg_match('#/pages/(.*-(?:com|in|copy)(?:-\d+)?|test.*|untitled.*|sample.*|page-?\d*)$#i', $u));
    foreach (array_slice($junk, 0, 2) as $u) { [$c, $h] = siteGet($u); if ($c === 200 && count(preg_split('/\s+/', siteText($h))) < 60) $add($path($u), 'An empty page is live', 'The page is in the sitemap and has almost no words', 'Delete or hide it'); }
    return ['url' => $home, 'read' => gmdate('Y-m-d', time() + 19800), 'pages' => $pages, 'faults' => array_slice($f, 0, 20)] + ($skip ? ['missed' => "$skip page" . ($skip > 1 ? 's' : '') . ' could not be read'] : []);
}

/** Open each competitor's link once: does the page open, and is the price really on it? */
function siteCheckPrice(string $link, string $price): string {
    if ($link === '') return 'No link';
    try { [$c, $h] = siteGet($link, 9); } catch (Throwable $e) { return 'Could not open the link'; }
    if ($c !== 200) return in_array($c, [403, 429, 503], true) ? 'The site blocks automatic checks. Open the link yourself' : 'Could not open the link';
    if (!preg_match('/\d[\d,]*/', $price, $m)) return 'The page opens. No price given';
    $n = str_replace(',', '', $m[0]);
    return preg_match('/(?<!\d)' . preg_quote($n, '/') . '(?:00)?(?!\d)/', str_replace(',', '', $h)) ? 'Price seen on the page today' : 'Price not found on the page';
}
