<?php
// Disable showing errors in HTTP responses (prevents corrupting JSON responses with PHP warnings/notices)
ini_set('display_errors', 0);
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);

// ── Load Environment Variables from .env ──────────────────────
$envPath = dirname(__DIR__) . '/.env';
if (file_exists($envPath)) {
    $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        // Skip comments and empty lines
        if ($line === '' || (isset($line[0]) && $line[0] === '#')) {
            continue;
        }
        if (strpos($line, '=') !== false) {
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            // Handle optional quotes around values
            if (preg_match('/^["\'](.*)["\']$/', $value, $m)) {
                $value = $m[1];
            }
            // Put into environment variables so getenv() works (if not already set)
            if (getenv($key) === false) {
                putenv("$key=$value");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            } else {
                if (!isset($_ENV[$key])) $_ENV[$key] = getenv($key);
                if (!isset($_SERVER[$key])) $_SERVER[$key] = getenv($key);
            }
        }
    }
}

// ── Application URL ──────────────────────────────────────────
define('APP_URL', getenv('APP_URL') ?: (
    (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
));

define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_NAME', getenv('DB_NAME') ?: 'digifyce');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');
define('DB_CHARSET', 'utf8mb4');

// ── AI Keys (set here OR in Admin → Settings) ────────────────
define('ANTHROPIC_API_KEY', getenv('ANTHROPIC_API_KEY') ?: '');   // sk-ant-...
define('OPENAI_API_KEY', getenv('OPENAI_API_KEY') ?: '');      // sk-...

// ── Session ──────────────────────────────────────────────────
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_strict_mode', 1);
    // Only send secure cookies over HTTPS (disabled on local HTTP to allow localhost to work)
    $isSecure = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') || 
                (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    ini_set('session.cookie_secure', $isSecure ? 1 : 0);
    ini_set('session.cookie_samesite', 'Lax'); // Lax is better for cross-page redirects in some environments
    session_start();
}

require_once __DIR__ . '/worklog_schema.php';

// ── Database connection (PDO) ────────────────────────────────
function db(bool $forceReconnect = false): PDO {
    static $pdo = null;
    if ($forceReconnect) $pdo = null;
    if ($pdo) return $pdo;
    try {
        $dsn = 'mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset='.DB_CHARSET;
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        // The Claude 3 models are retired: move a saved one to the current default
        try {
            $pdo->exec("UPDATE settings SET value = 'claude-opus-5-6' WHERE `key` = 'anthropic_model' AND value LIKE 'claude-3%'");
        } catch (Throwable $migrationErr) {}

        // Self-healing migration for pricing_logs table
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `pricing_logs` (
              `id`            VARCHAR(36)  NOT NULL PRIMARY KEY,
              `brand_id`      VARCHAR(36)  NOT NULL,
              `product_id`    VARCHAR(36)  NOT NULL,
              `product_name`  VARCHAR(255) NOT NULL,
              `variant_id`    VARCHAR(36)  NOT NULL,
              `variant_name`  VARCHAR(255) NOT NULL,
              `field_changed` VARCHAR(100) NOT NULL,
              `old_value`     VARCHAR(255) DEFAULT NULL,
              `new_value`     VARCHAR(255) NOT NULL,
              `user_name`     VARCHAR(255) NOT NULL DEFAULT '',
              `created_at`    DATETIME     NOT NULL DEFAULT NOW(),
              KEY `idx_pl_brand` (`brand_id`),
              CONSTRAINT `fk_pl_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        } catch (Throwable $migrationErr) {}

        try {
            $cols = $pdo->query("SHOW COLUMNS FROM `brands` LIKE 'channels_config'")->fetchAll();
            if (empty($cols)) {
                $pdo->exec("ALTER TABLE `brands` ADD COLUMN `channels_config` TEXT DEFAULT NULL");
            }
        } catch (Throwable $migrationErr) {}

        try {
            $cols = $pdo->query("SHOW COLUMNS FROM `brands` LIKE 'integrations_json'")->fetchAll();
            if (empty($cols)) {
                $pdo->exec("ALTER TABLE `brands` ADD COLUMN `integrations_json` TEXT DEFAULT NULL");
            }
        } catch (Throwable $migrationErr) {}

        // Brand logo as a small data: URL (the browser shrinks it to 128px before upload), so it
        // needs no writable uploads folder on the host.
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM `brands` LIKE 'logo'")->fetchAll();
            if (empty($cols)) {
                $pdo->exec("ALTER TABLE `brands` ADD COLUMN `logo` MEDIUMTEXT DEFAULT NULL");
            }
        } catch (Throwable $migrationErr) {}

        try {
            $cols = $pdo->query("SHOW COLUMNS FROM `budget_days` LIKE 'channels_json'")->fetchAll();
            if (empty($cols)) {
                $pdo->exec("ALTER TABLE `budget_days` ADD COLUMN `channels_json` TEXT DEFAULT NULL AFTER `posts_real`");
            }
        } catch (Throwable $migrationErr) {}

        try {
            $cols = $pdo->query("SHOW COLUMNS FROM `budget_days` LIKE 'day_date'")->fetchAll();
            if (empty($cols)) {
                $pdo->exec("ALTER TABLE `budget_days` ADD COLUMN `day_date` DATE DEFAULT NULL AFTER `day_number`");
            }
        } catch (Throwable $migrationErr) {}

        try {
            $cols = $pdo->query("SHOW COLUMNS FROM `budget_months` LIKE 'channels'")->fetchAll();
            if (empty($cols)) {
                $pdo->exec("ALTER TABLE `budget_months` ADD COLUMN `channels` MEDIUMTEXT DEFAULT NULL AFTER `overall_roas`");
            }
        } catch (Throwable $migrationErr) {}

        // Self-healing migration for reports table
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `reports` (
              `id`                VARCHAR(36)   NOT NULL PRIMARY KEY,
              `brand_id`          VARCHAR(36)   NOT NULL,
              `report_type`       VARCHAR(20)   NOT NULL,
              `period_start`      DATE          NOT NULL,
              `period_end`        DATE          NOT NULL,
              `total_spend`       DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `total_conversions` INT           NOT NULL DEFAULT 0,
              `total_revenue`     DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `overall_cpa`       DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `overall_roas`      DECIMAL(6,2)  NOT NULL DEFAULT 0.00,
              `overall_aov`       DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `report_data`       LONGTEXT      NOT NULL,
              `shared_link`       VARCHAR(100)  DEFAULT NULL UNIQUE,
              `is_public`         TINYINT(1)    NOT NULL DEFAULT 1,
              `highlights`        TEXT          DEFAULT NULL,
              `blockers`          TEXT          DEFAULT NULL,
              `next_steps`        TEXT          DEFAULT NULL,
              `created_by`        VARCHAR(255)  NOT NULL DEFAULT '',
              `created_at`        DATETIME      NOT NULL DEFAULT NOW(),
              `updated_at`        DATETIME      NOT NULL DEFAULT NOW() ON UPDATE NOW(),
              KEY `idx_rep_brand` (`brand_id`),
              CONSTRAINT `fk_rep_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        } catch (Throwable $migrationErr) {}

        // Self-healing migration for report_links table
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `report_links` (
              `id`           VARCHAR(36)  NOT NULL PRIMARY KEY,
              `report_id`    VARCHAR(36)  NOT NULL,
              `unique_token` VARCHAR(64)  NOT NULL UNIQUE,
              `client_name`  VARCHAR(255) DEFAULT '',
              `client_email` VARCHAR(255) DEFAULT '',
              `view_count`   INT          NOT NULL DEFAULT 0,
              `last_viewed`  DATETIME     DEFAULT NULL,
              `created_at`   DATETIME     NOT NULL DEFAULT NOW(),
              KEY `idx_rl_token` (`unique_token`),
              CONSTRAINT `fk_rl_report` FOREIGN KEY (`report_id`) REFERENCES `reports`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        } catch (Throwable $migrationErr) {}

        // Self-healing migration for report_manual_data table
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `report_manual_data` (
              `report_id`     VARCHAR(36)  NOT NULL PRIMARY KEY,
              `channels_json` LONGTEXT     NOT NULL,
              `totals_json`   LONGTEXT     NOT NULL,
              `updated_at`    DATETIME     NOT NULL DEFAULT NOW() ON UPDATE NOW(),
              CONSTRAINT `fk_rmd_report` FOREIGN KEY (`report_id`) REFERENCES `reports`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        } catch (Throwable $migrationErr) {}

        // Self-healing migration for consultant_generations table
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `consultant_generations` (
              `id`                VARCHAR(36)  NOT NULL PRIMARY KEY,
              `brand_id`          VARCHAR(36)  NOT NULL,
              `brand_name`        VARCHAR(255) NOT NULL DEFAULT '',
              `brand_url`         VARCHAR(500) NOT NULL DEFAULT '',
              `crawled_json`      MEDIUMTEXT   NOT NULL,
              `brief_json`        MEDIUMTEXT   NOT NULL,
              `strategy_json`     MEDIUMTEXT   NOT NULL,
              `modules_json`      LONGTEXT     DEFAULT NULL,
              `generated_by`      VARCHAR(255) NOT NULL DEFAULT '',
              `created_at`        DATETIME     NOT NULL DEFAULT NOW(),
              KEY `idx_cg_brand`   (`brand_id`),
              CONSTRAINT `fk_cg_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        } catch (Throwable $migrationErr) {}

        // Self-healing migration for poa_generations table
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `poa_generations` (
              `id`                 VARCHAR(36)  NOT NULL PRIMARY KEY,
              `brand_id`           VARCHAR(36)  NOT NULL,
              `brand_name`         VARCHAR(255) NOT NULL,
              `poa_month`          VARCHAR(20)  NOT NULL,
              `overview_json`      LONGTEXT     NOT NULL,
              `communication_json` LONGTEXT     NOT NULL,
              `competitors_json`   LONGTEXT     NOT NULL,
              `website_json`       LONGTEXT     NOT NULL,
              `creative_json`      LONGTEXT     NOT NULL,
              `retention_json`     LONGTEXT     NOT NULL,
              `status`             VARCHAR(50)  NOT NULL DEFAULT 'Active',
              `created_by`         VARCHAR(255) NOT NULL DEFAULT '',
              `created_at`         DATETIME     NOT NULL DEFAULT NOW(),
              `updated_at`         DATETIME     NOT NULL DEFAULT NOW() ON UPDATE NOW(),
              KEY `idx_poa_brand_month` (`brand_id`, `poa_month`),
              CONSTRAINT `fk_poa_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        } catch (Throwable $migrationErr) {}

        // POA: brand profile, products with personas, monthly inputs and AI token log. extra_json on a
        // POA keeps the inputs and profile it was built from; plans from before that have none.
        try {
            if (!$pdo->query("SHOW COLUMNS FROM `poa_generations` LIKE 'extra_json'")->fetchAll())
                $pdo->exec("ALTER TABLE `poa_generations` ADD COLUMN `extra_json` LONGTEXT DEFAULT NULL");
            $end = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
            $pdo->exec("CREATE TABLE IF NOT EXISTS `poa_brand_profiles` (
              `brand_id` VARCHAR(36) NOT NULL PRIMARY KEY,
              `profile_json` MEDIUMTEXT NOT NULL,
              `status` VARCHAR(20) NOT NULL DEFAULT 'draft',
              `updated_by` VARCHAR(255) NOT NULL DEFAULT '',
              `updated_at` DATETIME NOT NULL DEFAULT NOW() ON UPDATE NOW(),
              CONSTRAINT `fk_pbp_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands`(`id`) ON DELETE CASCADE) $end");
            $pdo->exec("CREATE TABLE IF NOT EXISTS `poa_products` (
              `id` VARCHAR(36) NOT NULL PRIMARY KEY,
              `brand_id` VARCHAR(36) NOT NULL,
              `name` VARCHAR(255) NOT NULL,
              `details_json` MEDIUMTEXT NOT NULL,
              `status` VARCHAR(20) NOT NULL DEFAULT 'draft',
              `updated_by` VARCHAR(255) NOT NULL DEFAULT '',
              `updated_at` DATETIME NOT NULL DEFAULT NOW() ON UPDATE NOW(),
              KEY `idx_pop_brand` (`brand_id`),
              CONSTRAINT `fk_pop_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands`(`id`) ON DELETE CASCADE) $end");
            $pdo->exec("CREATE TABLE IF NOT EXISTS `poa_inputs` (
              `brand_id` VARCHAR(36) NOT NULL,
              `poa_month` CHAR(7) NOT NULL,
              `inputs_json` MEDIUMTEXT NOT NULL,
              `updated_by` VARCHAR(255) NOT NULL DEFAULT '',
              `updated_at` DATETIME NOT NULL DEFAULT NOW() ON UPDATE NOW(),
              PRIMARY KEY (`brand_id`, `poa_month`),
              CONSTRAINT `fk_poi_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands`(`id`) ON DELETE CASCADE) $end");
            // Totals from the store and ad accounts, one row per brand and part (api/poa_data.php)
            $pdo->exec("CREATE TABLE IF NOT EXISTS `poa_data` (
              `brand_id` VARCHAR(36) NOT NULL,
              `part` VARCHAR(20) NOT NULL,
              `data_json` MEDIUMTEXT NULL,
              `pulled_at` INT NOT NULL DEFAULT 0,
              `tried_at` INT NOT NULL DEFAULT 0,
              `error` VARCHAR(300) NOT NULL DEFAULT '',
              PRIMARY KEY (`brand_id`, `part`),
              CONSTRAINT `fk_pda_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands`(`id`) ON DELETE CASCADE) $end");
            $pdo->exec("CREATE TABLE IF NOT EXISTS `poa_ai_log` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `brand_id` VARCHAR(36) NOT NULL,
              `poa_id` VARCHAR(36) DEFAULT NULL,
              `task` VARCHAR(120) NOT NULL,
              `model` VARCHAR(100) NOT NULL DEFAULT '',
              `tokens_in` INT NOT NULL DEFAULT 0,
              `tokens_out` INT NOT NULL DEFAULT 0,
              `user_name` VARCHAR(255) NOT NULL DEFAULT '',
              `created_at` DATETIME NOT NULL DEFAULT NOW(),
              KEY `idx_pal_brand` (`brand_id`, `created_at`),
              CONSTRAINT `fk_pal_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands`(`id`) ON DELETE CASCADE) $end");
        } catch (Throwable $migrationErr) {}

        // Self-healing migration for poa_dropdown_lists table
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `poa_dropdown_lists` (
              `id`                 VARCHAR(36)  NOT NULL PRIMARY KEY,
              `brand_id`           VARCHAR(36)  DEFAULT NULL,
              `list_category`      VARCHAR(100) NOT NULL,
              `item_value`         VARCHAR(255) NOT NULL,
              `item_description`   TEXT         DEFAULT NULL,
              `is_active`          TINYINT(1)   NOT NULL DEFAULT 1,
              `sort_order`         INT          NOT NULL DEFAULT 0,
              `created_at`         DATETIME     NOT NULL DEFAULT NOW(),
              KEY `idx_pdl_category` (`list_category`),
              KEY `idx_pdl_brand`    (`brand_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        } catch (Throwable $migrationErr) {}

        // Add modules_json column to existing tables (self-healing)
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM `consultant_generations` LIKE 'modules_json'")->fetchAll();
            if (empty($cols)) {
                $pdo->exec("ALTER TABLE `consultant_generations` ADD COLUMN `modules_json` LONGTEXT DEFAULT NULL");
            }
        } catch (Throwable $migrationErr) {}

        // Self-healing migration for shopify_customer_orders table (feeds the monthly deck's
        // repeat-purchase cohort matrix — accumulates across syncs since cohort behavior can only
        // be measured by comparing a customer's orders across multiple calendar months over time).
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `shopify_customer_orders` (
              `id`                 VARCHAR(36)  NOT NULL PRIMARY KEY,
              `brand_id`           VARCHAR(36)  NOT NULL,
              `shopify_order_id`   VARCHAR(64)  NOT NULL,
              `shopify_customer_id` VARCHAR(64) NOT NULL,
              `order_date`         DATE         NOT NULL,
              `order_value`        DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `created_at`         DATETIME     NOT NULL DEFAULT NOW(),
              UNIQUE KEY `uniq_sco_order` (`brand_id`, `shopify_order_id`),
              KEY `idx_sco_customer` (`brand_id`, `shopify_customer_id`),
              KEY `idx_sco_date` (`brand_id`, `order_date`),
              CONSTRAINT `fk_sco_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        } catch (Throwable $migrationErr) {}

        // Self-healing migration for report_manual_inputs: the monthly form a brand's team fills in
        // (through a shareable link, no login) for the channels no API covers — email, WhatsApp,
        // SMS, push, marketplaces, offline stores, influencer work — plus notes on the work done.
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `report_manual_inputs` (
              `id`             VARCHAR(36)  NOT NULL PRIMARY KEY,
              `brand_id`       VARCHAR(36)  NOT NULL,
              `period_month`   CHAR(7)      NOT NULL,
              `token`          VARCHAR(64)  NOT NULL,
              `data_json`      LONGTEXT     NULL,
              `submitted_name` VARCHAR(120) NULL,
              `submitted_at`   DATETIME     NULL,
              `expires_at`     DATETIME     NOT NULL,
              `created_by`     VARCHAR(120) NULL,
              `created_at`     DATETIME     NOT NULL DEFAULT NOW(),
              UNIQUE KEY `uniq_rmi_brand_month` (`brand_id`, `period_month`),
              UNIQUE KEY `uniq_rmi_token` (`token`),
              CONSTRAINT `fk_rmi_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        } catch (Throwable $migrationErr) {}

        // Seed intelligence API key settings rows if not present
        try {
            foreach (['firecrawl_api_key','tavily_api_key','serpapi_api_key','jina_api_key'] as $k) {
                $pdo->exec("INSERT IGNORE INTO `settings` (`key`, `value`, `updated_by`) VALUES ('{$k}', '', 'system')");
            }
        } catch (Throwable $migrationErr) {}

        // Seed Google API settings if not present
        try {
            foreach (['google_client_id','google_client_secret','google_refresh_token','google_developer_token'] as $k) {
                $pdo->exec("INSERT IGNORE INTO `settings` (`key`, `value`, `updated_by`) VALUES ('{$k}', '', 'system')");
            }
        } catch (Throwable $migrationErr) {}

        // Work Log tables, seed data and login columns (runs once per version)
        wlMigrate($pdo);

        // Run self-cleaning retention policy to delete reports older than 12 weeks
        try {
            $pdo->exec("DELETE FROM reports WHERE created_at < DATE_SUB(NOW(), INTERVAL 12 WEEK)");
        } catch (Throwable $cleaningErr) {}

        return $pdo;
    } catch (PDOException $e) {
        json_err('Database connection failed. Did you import install.sql into phpMyAdmin? ' . $e->getMessage(), 500);
    }
}

// Long-running requests (the monthly sync especially — Shopify pagination, Meta/Google/GA4/GSC
// calls, plus a per-order ledger write for the cohort matrix) can go quiet on the DB side for long
// enough that MySQL closes the connection as idle ("MySQL server has gone away" / error 2006, or
// "Lost connection to MySQL server" / error 2013). Reconnect once and retry rather than failing
// the whole sync outright when that happens.
function isDisconnectError(PDOException $e): bool {
    $msg = $e->getMessage();
    return str_contains($msg, 'server has gone away')
        || str_contains($msg, 'Lost connection')
        || str_contains($msg, 'Error while sending')
        || ($e->errorInfo[1] ?? null) === 2006
        || ($e->errorInfo[1] ?? null) === 2013;
}

function dbAll(string $sql, array $p = []): array {
    try {
        $s = db()->prepare($sql);
        $s->execute($p);
        return $s->fetchAll();
    } catch (PDOException $e) {
        if (isDisconnectError($e)) {
            try {
                $s = db(true)->prepare($sql);
                $s->execute($p);
                return $s->fetchAll();
            } catch (PDOException $e2) {
                json_err('Database error: ' . $e2->getMessage(), 500);
            }
        }
        json_err('Database error: ' . $e->getMessage(), 500);
    }
}
function dbGet(string $sql, array $p = []): ?array {
    try {
        $s = db()->prepare($sql);
        $s->execute($p);
        $r = $s->fetch();
        return $r ?: null;
    } catch (PDOException $e) {
        if (isDisconnectError($e)) {
            try {
                $s = db(true)->prepare($sql);
                $s->execute($p);
                $r = $s->fetch();
                return $r ?: null;
            } catch (PDOException $e2) {
                json_err('Database error: ' . $e2->getMessage(), 500);
            }
        }
        json_err('Database error: ' . $e->getMessage(), 500);
    }
}
function dbRun(string $sql, array $p = []): void {
    try {
        $s = db()->prepare($sql);
        $s->execute($p);
    } catch (PDOException $e) {
        if (isDisconnectError($e)) {
            try {
                $s = db(true)->prepare($sql);
                $s->execute($p);
                return;
            } catch (PDOException $e2) {
                json_err('Database error: ' . $e2->getMessage(), 500);
            }
        }
        json_err('Database error: ' . $e->getMessage(), 500);
    }
}
function dbLastId(): string { return db()->lastInsertId(); }

// ── Response helpers ─────────────────────────────────────────
function json_out(mixed $data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    $out = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    if ($out === false) {
        $out = json_encode(['error' => 'Response encoding failed: ' . json_last_error_msg()]);
    }
    echo $out;
    exit;
}
function json_err(string $msg, int $code = 400): never { json_out(['error' => $msg], $code); }

// ── Input ────────────────────────────────────────────────────
function body(): array {
    static $b = null;
    if ($b !== null) return $b;
    $raw = file_get_contents('php://input');
    $b   = json_decode($raw, true) ?? [];
    return $b;
}
function bodyGet(string $key, mixed $default = null): mixed {
    return body()[$key] ?? $default;
}

// ── Auth helpers ─────────────────────────────────────────────
function requireAuth(): array {
    if (empty($_SESSION['user_id'])) json_err('Unauthorized', 401);
    $u = dbGet('SELECT * FROM users WHERE id=? AND active=1', [$_SESSION['user_id']]);
    if (!$u || (int)($_SESSION['ver'] ?? 0) !== (int)($u['session_ver'] ?? 0)) { session_destroy(); json_err('Unauthorized', 401); }
    if (!empty($u['must_change_pw'])) json_err('Choose your own password first', 403);
    $u['pages']  = is_array($u['pages'])  ? $u['pages']  : json_decode($u['pages']  ?? '[]', true);
    $u['brands'] = $u['brands'] === '*'   ? '*'           : json_decode($u['brands'] ?? '[]', true);
    return $u;
}
function requirePage(array $user, string $page): void {
    if ($user['role'] === 'superadmin') return;
    $pages = is_array($user['pages']) ? $user['pages'] : json_decode($user['pages'] ?? '[]', true);
    if (!in_array($page, $pages)) json_err('Access denied', 403);
}
function canAccessBrand(array $user, string $slug): bool {
    if ($user['role'] === 'superadmin') return true;
    if ($user['brands'] === '*') return true;
    $brands = is_array($user['brands']) ? $user['brands'] : json_decode($user['brands'] ?? '[]', true);
    return in_array($slug, $brands);
}
/** A random one-time password; the person must replace it at first sign-in. */
function wlTempPassword(): string {
    $a = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789'; $p = '';
    for ($i = 0; $i < 12; $i++) $p .= $a[random_int(0, strlen($a) - 1)];
    return $p;
}
/** Is this client already in the app? Older clients can have a clipped internal name, so names are compared too. */
function brandNameTaken(string $name, string $slug): bool {
    $k = fn($n) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($n));
    foreach (dbAll('SELECT slug,name FROM brands') as $b) if ($b['slug'] === $slug || $k($b['name']) === $k($name)) return true;
    return false;
}
function canManage(array $user): bool { return in_array($user['role'], ['superadmin','manager']); }

// ── UUID ─────────────────────────────────────────────────────
function uuid4(): string {
    $d = random_bytes(16);
    $d[6] = chr(ord($d[6]) & 0x0f | 0x40);
    $d[8] = chr(ord($d[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}

// ── Settings ─────────────────────────────────────────────────
function getSetting(string $key, string $fallback = ''): string {
    $r = dbGet('SELECT value FROM settings WHERE `key`=?', [$key]);
    return $r ? $r['value'] : $fallback;
}
function setSetting(string $key, string $value, string $by = ''): void {
    dbRun('INSERT INTO settings (`key`,value,updated_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE value=VALUES(value),updated_by=VALUES(updated_by)', [$key,$value,$by]);
}

// ── Audit log ────────────────────────────────────────────────
function auditLog(string $userId, string $userName, string $action, string $detail = ''): void {
    try { dbRun('INSERT INTO audit_log (user_id,user_name,action,detail,ip) VALUES (?,?,?,?,?)', [$userId,$userName,$action,$detail,$_SERVER['REMOTE_ADDR']??'']); } catch (Throwable) {}
}

// ── CORS (restrict to same origin in production) ──────────────────
if (isset($_SERVER['HTTP_ORIGIN'])) {
    $parsed = parse_url(APP_URL);
    $allowedHost = isset($parsed['host']) ? ($parsed['scheme'] . '://' . $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '')) : '';
    $allowed = rtrim($allowedHost ?: 'https://' . ($_SERVER['SERVER_NAME'] ?? 'localhost'), '/');
    if ($_SERVER['HTTP_ORIGIN'] === $allowed || strpos($_SERVER['HTTP_ORIGIN'], 'localhost') !== false) {
        header('Access-Control-Allow-Origin: ' . $_SERVER['HTTP_ORIGIN']);
        header('Access-Control-Allow-Credentials: true');
    }
}
header('Access-Control-Allow-Methods: GET,POST,PUT,DELETE,OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }


// ── Numbers that come from the APIs ─────────────────────────
// Shopify, Meta and Google Ads numbers are pulled by api/sync.php and must never be typed over,
// in reports or in the daily budget grid.
/** The channels this brand pulls from the APIs: shopify (unless its website is custom), meta, google. */
function apiConnectedChannels(array $brand): array {
    $int = json_decode($brand['integrations_json'] ?? '{}', true) ?: [];
    $out = [];
    if (!empty($int['shopify_enabled']) && !empty($int['shopify_subdomain']) && ($int['website_source'] ?? '') !== 'custom') $out[] = 'shopify';
    if (!empty($int['meta_ad_account_ids'])) $out[] = 'meta';
    if (!empty($int['google_ads_enabled']) && !empty($int['google_ads_customer_id'])) $out[] = 'google';
    return $out;
}

// ── Daily totals ─────────────────────────────────────────────
// Shopify already holds every website order, whichever ad brought it. Meta and Google each report
// the sales they claim, so adding those to Shopify counts the same order two or three times.
// A day's total is therefore Shopify's gross sales plus the channels that sell outside the store.
// A day without a Shopify figure (no store connected, or typed by hand) adds up its channels.
const OUTSIDE_STORE_CHANNELS = ['mp','marketplace','amazon','flipkart','myntra','ajio','nykaa','meesho','blinkit','zepto','instamart','jiomart','firstcry','tatacliq','offline','retail','stores'];

function channelInTotal(string $ch, bool $hasStore, array $cfg = []): bool {
    return !$hasStore || $ch === 'shopify' || ($cfg['category'] ?? '') === 'marketplace' || in_array(strtolower($ch), OUTSIDE_STORE_CHANNELS, true);
}

/** Shopify's figure for the tracker: gross sales where the sync has it, else what is saved. */
function shopifyGross(array $channels): ?float {
    $v = $channels['shopify']['gross'] ?? $channels['shopify']['sales'] ?? null;
    return $v === null || $v === '' ? null : (float)$v;
}

/** One budget_days row => ['sales' => ?float, 'spend' => ?float], counting every order once. */
function budgetDayTotals(array $row, array $config = []): array {
    $ch = json_decode($row['channels_json'] ?? '', true) ?: [];
    // Old columns count only for a channel the day's channel data doesn't have.
    foreach (['meta'=>['meta'],'google'=>['google'],'mp'=>['amazon','flipkart','mp','marketplace'],'ret'=>['email','whatsapp','push_notifications','ret','retention']] as $col => $keys)
        if ((($row[$col.'_sales'] ?? null) !== null || ($row[$col.'_spend'] ?? null) !== null) && !array_intersect($keys, array_keys($ch)))
            $ch[$col] = ['sales'=>$row[$col.'_sales'], 'spend'=>$row[$col.'_spend']];
    $store = shopifyGross($ch); $sales = $spend = null;
    foreach ($ch as $k => $v) {
        if (!is_array($v)) continue;
        $s = $k === 'shopify' ? $store : ($v['sales'] ?? null);
        if ($s !== null && $s !== '' && channelInTotal((string)$k, $store !== null, $config[$k] ?? [])) $sales += (float)$s;
        if (($v['spend'] ?? null) !== null && $v['spend'] !== '') $spend += (float)$v['spend'];
    }
    return ['sales'=>$sales, 'spend'=>$spend];
}

/**
 * A day typed into the budget grid, merged with what is saved for that day: the brand's API
 * channels keep their synced numbers (whatever was typed), every other channel takes the typed
 * values, and saved channels the form didn't send are kept.
 */
function mergeTypedDayChannels(array $brand, array $typed, ?string $savedJson): array {
    $api = apiConnectedChannels($brand);
    $out = json_decode($savedJson ?? '{}', true) ?: [];
    foreach ($typed as $ch => $v) {
        if (in_array(strtolower((string)$ch), $api, true)) continue;
        $out[$ch] = $v;
    }
    return $out;
}
