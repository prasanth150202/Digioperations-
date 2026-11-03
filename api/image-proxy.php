<?php
// Relays an ad image (Meta CDN, YouTube thumbnail, Google Ads image asset) from our own origin.
// The monthly deck needs this to embed creatives in its PowerPoint export: pptxgenjs reads each
// image with fetch(), which the ad CDNs' CORS rules would otherwise block. Only image responses
// from the ad-image hosts below are relayed, so this can't be used to reach anything else.

$url = $_GET['url'] ?? '';
$parts = parse_url($url);
$host = strtolower($parts['host'] ?? '');
$allowed = ['.fbcdn.net', '.facebook.com', 'i.ytimg.com', '.googleusercontent.com', '.ggpht.com', 'tpc.googlesyndication.com'];
$hostOk = false;
foreach ($allowed as $a) {
    if ($a[0] === '.' ? str_ends_with($host, $a) : $host === $a) { $hostOk = true; break; }
}
if (($parts['scheme'] ?? '') !== 'https' || !$hostOk) {
    http_response_code(400);
    exit('Image host not allowed');
}

$maxBytes = 8 * 1024 * 1024;
$body = '';
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$body, $maxBytes) {
        $body .= $chunk;
        return strlen($body) > $maxBytes ? 0 : strlen($chunk);   // abort oversized downloads
    },
]);
$ok = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
curl_close($ch);

if (!$ok || $status !== 200 || !str_starts_with($type, 'image/')) {
    http_response_code(502);
    exit('Image not available');
}

header('Content-Type: ' . $type);
header('Cache-Control: public, max-age=86400');
echo $body;
