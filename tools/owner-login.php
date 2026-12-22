<?php
// Command line only. Creates (or updates) a superadmin login; the password is read from standard input.
//   php tools/owner-login.php you@company.com "Your Name"
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REQUEST_METHOD'] = 'CLI';
require_once __DIR__ . '/../api/config.php';
$email = strtolower(trim($argv[1] ?? '')); $name = trim($argv[2] ?? '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '') exit("Usage: php tools/owner-login.php email \"Name\"\n");
fwrite(STDERR, "Password for $email: ");
$pw = rtrim((string)fgets(STDIN), "\r\n");
if (strlen($pw) < 8) exit("Use at least 8 characters\n");
dbRun("INSERT INTO users (id,name,email,password,role,pages,brands,active) VALUES (?,?,?,?,'superadmin',?,'*',1)
       ON DUPLICATE KEY UPDATE name=VALUES(name),password=VALUES(password),role='superadmin',pages=VALUES(pages),brands='*',active=1,must_change_pw=0,session_ver=session_ver+1",
    [uuid4(), $name, $email, password_hash($pw, PASSWORD_BCRYPT), json_encode(WL_ROLES['founder']['pages'])]);
dbRun("INSERT IGNORE INTO wl_people (user_id,job_role,team,start_date) SELECT id,'founder','Leadership',CURDATE() FROM users WHERE email=?", [$email]);
echo "Superadmin login ready for $email\n";
