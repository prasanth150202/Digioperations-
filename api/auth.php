<?php
require_once __DIR__ . '/config.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// POST /api/auth.php?action=login
if ($method === 'POST' && $action === 'login') {
    $email = strtolower(trim(bodyGet('email', '')));
    $pass  = bodyGet('password', '');
    if (!$email || !$pass) json_err('Email and password required');

    $user = dbGet('SELECT * FROM users WHERE email=? AND active=1', [$email]);
    if (!$user || !password_verify($pass, $user['password'])) {
        $rq = $user ? null : dbGet("SELECT password FROM wl_requests WHERE email=? AND status='pending'", [$email]);
        if ($rq && password_verify($pass, $rq['password'])) json_err('Your request is waiting for approval. You can sign in once an admin approves it.', 403);
        json_err('Invalid credentials', 401);
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['ver'] = (int)($user['session_ver'] ?? 0);
    auditLog($user['id'], $user['name'], 'LOGIN');
    json_out(['ok' => true]);
}

// Join page: anyone with a company email can ask for access. Nothing opens until an admin approves it.
if ($action === 'join') {
    $roles = array_map(fn($r) => $r['label'], array_diff_key(WL_ROLES, ['founder'=>1]));
    $on = getSetting('wl_join', '1') === '1'; $domains = array_filter(array_map('trim', explode(',', getSetting('wl_join_domains', ''))));
    if ($method === 'GET') json_out(['on'=>$on, 'roles'=>$roles, 'domains'=>array_values($domains)]);
    if ($method !== 'POST') json_err('Not found', 404);
    if (!$on) json_err('New requests are closed. Ask your admin for a login.', 403);
    $name = trim((string)bodyGet('name', '')); $email = strtolower(trim((string)bodyGet('email', ''))); $pass = (string)bodyGet('password', ''); $role = (string)bodyGet('job_role', '');
    if (mb_strlen($name) < 2 || mb_strlen($name) > 100) json_err('Enter your full name', 422);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) json_err('Enter your work email', 422);
    if (!in_array(substr(strrchr($email, '@'), 1), $domains, true)) json_err('Use your work email ('.implode(' or ', array_map(fn($d) => '@'.$d, $domains)).')', 422);
    if (!isset($roles[$role])) json_err('Choose your role', 422);
    if (strlen($pass) < 8 || strlen($pass) > 72) json_err('Use a password of 8 to 72 characters', 422);
    if (dbGet('SELECT id FROM users WHERE email=?', [$email])) json_err('This email already has a login. Sign in, or ask your admin to reset the password.', 409);
    if (dbGet("SELECT id FROM wl_requests WHERE email=? AND status='pending'", [$email])) json_err('This email is already waiting for approval.', 409);
    $ip = substr((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? ''), 0, 64); $day = gmdate('Y-m-d H:i:s', time() - 86400);
    if ((int)dbGet('SELECT COUNT(*) c FROM wl_requests WHERE ip=? AND created_at>?', [$ip, $day])['c'] >= 60 || (int)dbGet("SELECT COUNT(*) c FROM wl_requests WHERE status='pending'")['c'] >= 300) json_err('Too many requests for now. Ask your admin to add you.', 429);
    dbRun('INSERT INTO wl_requests (id,name,email,password,job_role,ip,created_at) VALUES (?,?,?,?,?,?,?)', [uuid4(), $name, $email, password_hash($pass, PASSWORD_BCRYPT), $role, $ip, gmdate('Y-m-d H:i:s')]);
    json_out(['ok'=>true]);
}

// POST /api/auth.php?action=logout
if ($method === 'POST' && $action === 'logout') {
    session_destroy();
    json_out(['ok' => true]);
}

// GET /api/auth.php?action=me
if ($method === 'GET' && $action === 'me') {
    if (empty($_SESSION['user_id'])) json_err('Unauthorized', 401);
    $u = dbGet('SELECT id,name,email,role,pages,brands,active,session_ver,must_change_pw FROM users WHERE id=? AND active=1', [$_SESSION['user_id']]);
    if (!$u || (int)($_SESSION['ver'] ?? 0) !== (int)$u['session_ver']) json_err('Unauthorized', 401);
    unset($u['session_ver']);
    $u['must_change_pw'] = (bool)$u['must_change_pw'];
    $u['wl'] = wlPerms($u);
    $u['pages']  = json_decode($u['pages']  ?? '[]', true);
    $u['brands'] = $u['brands'] === '*' ? '*' : json_decode($u['brands'] ?? '[]', true);
    json_out(['user' => $u, 'app_url' => defined('APP_URL') ? APP_URL : '']);
}

// POST /api/auth.php?action=change-password — also signs the account out everywhere else
if ($method === 'POST' && $action === 'change-password') {
    if (empty($_SESSION['user_id'])) json_err('Unauthorized', 401);
    $u = dbGet('SELECT * FROM users WHERE id=? AND active=1', [$_SESSION['user_id']]);
    if (!$u || (int)($_SESSION['ver'] ?? 0) !== (int)$u['session_ver']) json_err('Unauthorized', 401);
    $new = (string)bodyGet('new_password', '');
    if (!password_verify((string)bodyGet('current_password', ''), $u['password'])) json_err('Your current password is not correct', 422);
    if (strlen($new) < 8) json_err('Use at least 8 characters', 422);
    if (password_verify($new, $u['password'])) json_err('Choose a password you have not used before', 422);
    dbRun('UPDATE users SET password=?,must_change_pw=0,session_ver=session_ver+1 WHERE id=?', [password_hash($new, PASSWORD_BCRYPT), $u['id']]);
    session_regenerate_id(true);
    $_SESSION['ver'] = (int)$u['session_ver'] + 1;
    auditLog($u['id'], $u['name'], 'CHANGE_PASSWORD');
    json_out(['ok' => true]);
}

json_err('Not found', 404);
