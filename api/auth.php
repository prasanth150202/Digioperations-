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
    if (!$user || !password_verify($pass, $user['password'])) json_err('Invalid credentials', 401);

    session_regenerate_id(true);
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['ver'] = (int)($user['session_ver'] ?? 0);
    auditLog($user['id'], $user['name'], 'LOGIN');
    json_out(['ok' => true]);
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
