<?php
// The monthly form for channels no API covers (email, WhatsApp, SMS, push, marketplaces, offline
// stores, influencer work) plus the team's notes on work done. Staff create a link per brand and
// month in the monthly deck builder; whoever has the link fills it in without logging in
// (manual-input.html). The deck reads the submission when it is generated (reports.php).
//
//   POST ?action=link    (staff)   {brand_id, month: YYYY-MM}  → {url, token, submitted_at, ...}
//   GET  ?action=status  (staff)   brand_id, month              → {submitted, data, by, at, url}
//   GET  ?action=form    (public)  token                        → {brand, month, data, expired}
//   POST ?action=submit  (public)  token, {name, data}          → {ok}
require_once __DIR__ . '/config.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

const MI_LIFETIME_DAYS = 45;

function miUrl(string $token): string {
    return rtrim(APP_URL, '/') . '/manual-input.html?t=' . $token;
}

function miRowByToken(string $token): ?array {
    if (!preg_match('/^[a-f0-9]{40}$/', $token)) return null;
    return dbGet('SELECT m.*, b.name AS brand_name FROM report_manual_inputs m JOIN brands b ON b.id = m.brand_id WHERE m.token=?', [$token]);
}

// Keep only what the form asks for: numbers ≥ 0 in known fields, short text for names and notes.
function miClean(array $in): array {
    $num = function ($v) { return is_numeric($v) && $v >= 0 ? round((float)$v, 2) : 0.0; };
    $pick = function ($a, array $keys) use ($num) {
        $out = [];
        if (!is_array($a)) return $out;
        foreach ($keys as $k) if (isset($a[$k]) && $a[$k] !== '') $out[$k] = $num($a[$k]);
        return $out;
    };
    $d = [
        'email'      => $pick($in['email'] ?? null, ['sent', 'open_rate', 'click_rate', 'orders', 'revenue', 'spend']),
        'whatsapp'   => $pick($in['whatsapp'] ?? null, ['sent', 'orders', 'revenue', 'spend']),
        'sms'        => $pick($in['sms'] ?? null, ['sent', 'orders', 'revenue', 'spend']),
        'push'       => $pick($in['push'] ?? null, ['sent', 'open_rate', 'click_rate', 'revenue']),
        'offline'    => $pick($in['offline'] ?? null, ['orders', 'revenue']),
        'influencer' => $pick($in['influencer'] ?? null, ['creators', 'posts', 'reach', 'orders', 'revenue', 'spend']),
        'marketplaces' => [],
        'work_notes' => [],
        'next_month_focus' => mb_substr(trim((string)($in['next_month_focus'] ?? '')), 0, 600),
    ];
    foreach (array_slice((array)($in['marketplaces'] ?? []), 0, 8) as $m) {
        $name = mb_substr(trim((string)($m['name'] ?? '')), 0, 40);
        if ($name === '') continue;
        $d['marketplaces'][] = ['name' => $name] + $pick($m, ['orders', 'revenue', 'spend']);
    }
    foreach (array_slice((array)($in['work_notes'] ?? []), 0, 12) as $n) {
        $n = mb_substr(trim((string)$n), 0, 200);
        if ($n !== '') $d['work_notes'][] = $n;
    }
    foreach (['open_rate', 'click_rate'] as $k) {
        foreach (['email', 'push'] as $ch) if (isset($d[$ch][$k])) $d[$ch][$k] = min(100, $d[$ch][$k]);
    }
    return $d;
}

// ── Public: the form itself ──
if ($action === 'form' && $method === 'GET') {
    $row = miRowByToken($_GET['t'] ?? '');
    if (!$row) json_err('This link is not valid. Ask your Digifyce account manager for a new one.', 404);
    $expired = strtotime($row['expires_at']) < time();
    json_out([
        'ok' => true,
        'brand' => $row['brand_name'],
        'month' => $row['period_month'],
        'month_label' => date('F Y', strtotime($row['period_month'] . '-01')),
        'data' => json_decode($row['data_json'] ?? 'null', true),
        'submitted_at' => $row['submitted_at'],
        'submitted_name' => $row['submitted_name'],
        'expired' => $expired,
    ]);
}

if ($action === 'submit' && $method === 'POST') {
    $row = miRowByToken($_GET['t'] ?? '');
    if (!$row) json_err('This link is not valid. Ask your Digifyce account manager for a new one.', 404);
    if (strtotime($row['expires_at']) < time()) json_err('This link has expired. Ask your Digifyce account manager for a new one.', 410);
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 50000) json_err('Too much data', 413);
    $body = json_decode($raw, true) ?: [];
    $name = mb_substr(trim((string)($body['name'] ?? '')), 0, 120);
    if ($name === '') json_err('Please add your name so the team knows who sent the numbers.');
    $data = miClean(is_array($body['data'] ?? null) ? $body['data'] : []);
    dbRun('UPDATE report_manual_inputs SET data_json=?, submitted_name=?, submitted_at=NOW() WHERE id=?', [json_encode($data), $name, $row['id']]);
    json_out(['ok' => true]);
}

// ── Staff only from here ──
$user = requireAuth();

if ($action === 'link' && $method === 'POST') {
    $brandId = bodyGet('brand_id', '');
    $month = bodyGet('month', '');
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) json_err('month must be YYYY-MM');
    $brand = dbGet('SELECT id, slug FROM brands WHERE id=?', [$brandId]);
    if (!$brand || !canAccessBrand($user, $brand['slug'])) json_err('Access denied', 403);

    $row = dbGet('SELECT * FROM report_manual_inputs WHERE brand_id=? AND period_month=?', [$brandId, $month]);
    $expires = date('Y-m-d H:i:s', strtotime('+' . MI_LIFETIME_DAYS . ' days'));
    if ($row) {
        // Re-sharing a link keeps it working another 45 days.
        dbRun('UPDATE report_manual_inputs SET expires_at=? WHERE id=?', [$expires, $row['id']]);
        $token = $row['token'];
    } else {
        $token = bin2hex(random_bytes(20));
        // Start from last month's names (marketplaces) so the team doesn't retype them.
        $prevMonth = date('Y-m', strtotime($month . '-01 -1 month'));
        $prev = dbGet('SELECT data_json FROM report_manual_inputs WHERE brand_id=? AND period_month=?', [$brandId, $prevMonth]);
        $seed = null;
        if ($prev && ($pd = json_decode($prev['data_json'] ?? '', true))) {
            $seed = json_encode(['marketplaces' => array_map(fn($m) => ['name' => $m['name']], $pd['marketplaces'] ?? [])]);
        }
        dbRun('INSERT INTO report_manual_inputs (id, brand_id, period_month, token, data_json, expires_at, created_by) VALUES (?,?,?,?,?,?,?)',
            [uuid4(), $brandId, $month, $token, $seed, $expires, $user['name']]);
        auditLog($user['id'], $user['name'], 'MANUAL_FORM_LINK', "Monthly form link for brand {$brand['slug']}, {$month}");
    }
    json_out(['ok' => true, 'token' => $token, 'url' => miUrl($token), 'expires_at' => $expires]);
}

if ($action === 'status' && $method === 'GET') {
    $brandId = $_GET['brand_id'] ?? '';
    $month = $_GET['month'] ?? '';
    $brand = dbGet('SELECT id, slug FROM brands WHERE id=?', [$brandId]);
    if (!$brand || !canAccessBrand($user, $brand['slug'])) json_err('Access denied', 403);
    $row = dbGet('SELECT * FROM report_manual_inputs WHERE brand_id=? AND period_month=?', [$brandId, $month]);
    if (!$row) json_out(['ok' => true, 'exists' => false]);
    json_out([
        'ok' => true, 'exists' => true,
        'url' => miUrl($row['token']),
        'submitted' => !empty($row['submitted_at']),
        'submitted_name' => $row['submitted_name'],
        'submitted_at' => $row['submitted_at'],
        'data' => json_decode($row['data_json'] ?? 'null', true),
        'expired' => strtotime($row['expires_at']) < time(),
    ]);
}

json_err('Not found', 404);
