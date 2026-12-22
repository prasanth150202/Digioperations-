<?php
// Work Log: roles, seed catalogue, tables and access rules. Loaded by config.php.
// Tables are created once (settings.wl_schema holds the version), never dropped or altered destructively.

const WL_SCHEMA_VERSION = '6';

// Job roles. `app` and `pages` are the defaults given to a new login; an admin can change them per person.
// `scope`: whose logs the role may see besides its own and the people it reviews.
const WL_ROLES = [
    'founder'        => ['label'=>'Founder',               'team'=>'Leadership',        'app'=>'superadmin','scope'=>'all',      'pages'=>['dashboard','strategy','poa','pricing','budget','reports','monthly_reports','admin','worklog'], 'kpis'=>[]],
    'growth_head'    => ['label'=>'Growth Head',           'team'=>'E-commerce Growth', 'app'=>'manager',   'scope'=>'delivery', 'pages'=>['dashboard','strategy','poa','pricing','budget','reports','monthly_reports','worklog'], 'kpis'=>['Revenue vs target (%)','Client retention (%)','Client satisfaction (1-10)','Team profitability (%)']],
    'digital_lead'   => ['label'=>'Digital Lead',          'team'=>'E-commerce Growth', 'app'=>'manager',   'scope'=>'pods',     'pages'=>['dashboard','strategy','poa','pricing','budget','reports','monthly_reports','worklog'], 'kpis'=>['Client satisfaction (1-10)','Approval turnaround (hours)','Client retention (%)']],
    'executionist'   => ['label'=>'Executionist / Pod Lead','team'=>'E-commerce Growth','app'=>'user',      'scope'=>'pod',     'pages'=>['dashboard','poa','budget','reports','monthly_reports','worklog'], 'kpis'=>['Budget pacing (within 5%)','CAC','Tests launched per week','On-time pod delivery (%)']],
    'content'        => ['label'=>'Content Strategist',    'team'=>'E-commerce Growth', 'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['Calendar adherence (%)','Script win rate (%)','Revisions per brief']],
    'graphic'        => ['label'=>'Graphic Designer',      'team'=>'E-commerce Growth', 'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['On-time delivery (%)','Revisions per asset','Static ad win rate (%)']],
    'video'          => ['label'=>'Video Editor',          'team'=>'E-commerce Growth', 'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['On-time delivery (%)','Revisions per asset','Video ad win rate (%)']],
    'tech'           => ['label'=>'Tech',                  'team'=>'E-commerce Growth', 'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['Conversion rate (%)','Tracking accuracy (%)','Retention revenue share (%)','P0 response (hours)']],
    'creator_scout'  => ['label'=>'Creator Scout',         'team'=>'E-commerce Growth', 'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['Requests filled on time (%)','Cost per creator vs budget (%)','Active creators']],
    'leadgen'        => ['label'=>'Lead Gen Specialist',   'team'=>'Lead Gen',          'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['Cost per qualified lead','Lead-to-qualified rate (%)','Leads vs target (%)','Client retention (%)']],
    'leadgen_video'  => ['label'=>'Lead Gen Video Editor', 'team'=>'Lead Gen',          'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['On-time delivery (%)','Revisions per asset','Video ad win rate (%)']],
    'marketplace'    => ['label'=>'Marketplace Specialist','team'=>'Marketplace',       'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['Marketplace revenue vs target (%)','ACoS (%)','Conversion rate (%)','Buy Box share (%)']],
    'sales'          => ['label'=>'Sales Executive',       'team'=>'Sales',             'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['New monthly retainer signed','Deals closed','Win rate (%)','Accounts past 3 months']],
    'shoot_lead'     => ['label'=>'Shoot Lead',            'team'=>'Shoot',             'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['PB posts vs plan (%)','PB client retention (%)','Shoots on schedule (%)','Reshoots']],
    'camera'         => ['label'=>'Camera Person',         'team'=>'Shoot',             'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['Footage uploaded in 24h (%)','Shot list completion (%)','Reshoots (technical)']],
    'pb_video'       => ['label'=>'PB Video Editor',       'team'=>'Shoot',             'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['On-time delivery (%)','Revisions per asset','Posts vs plan (%)']],
    'helper'         => ['label'=>'Helper',                'team'=>'Shoot',             'app'=>'user',      'scope'=>'self',     'pages'=>['worklog'], 'kpis'=>['Shoots started on time (%)','Equipment accounted for (%)']],
];
const WL_NEW_BUSINESS_ROLES = ['founder','growth_head','digital_lead','leadgen','sales'];
const WL_PAGES = ['dashboard','strategy','poa','pricing','budget','reports','monthly_reports','worklog'];
const WL_SERVICE_LINES = ['ecommerce'=>'E-commerce','leadgen'=>'Lead gen','marketplace'=>'Marketplace','personal_branding'=>'Personal branding'];

/** Role => [category => 'default unit|other unit']; '*' = every role, '' = time only. */
function wlSeedCatalogue(): array {
    $video = ['Ad Videos'=>'Videos|Hook variants','Organic Videos'=>'Videos','Website Videos'=>'Videos'];
    return [
        'growth_head'   => ['Strategy'=>'Plans','Commercial'=>'Decisions|Renewals','Client Management'=>'Issues resolved','Team Management'=>'Reviews|Actions','Review'=>'Reports|Business reviews'],
        'digital_lead'  => ['Research'=>'Analyses','Strategy'=>'Plans|Briefs','Client Management'=>'Requests resolved|Reviews','Task Management'=>'Milestones closed','Reporting'=>'Reports'],
        'executionist'  => ['Campaign Execution'=>'Campaigns|Ads','Optimisation'=>'Brand cycles','Testing'=>'Tests launched|Tests concluded','Analysis'=>'Analyses|Reports','Pod Management'=>'Blockers resolved|Plans'],
        'content'       => ['Research'=>'Analyses','Ideation'=>'Concepts','Copywriting'=>'Scripts|Copy sets|Calendars','Organic Social'=>'Posts|Conversations resolved','Creator Briefs'=>'Briefs','Quality Review'=>'Assets reviewed'],
        'graphic'       => ['Ad Creatives'=>'Designs','Organic Creatives'=>'Designs','Website Design'=>'Banners|Pages','Product Images'=>'Images','Email & WhatsApp Creatives'=>'Designs','Packaging'=>'Packaging files','Branding'=>'Assets'],
        'video'         => $video,
        'tech'          => ['Website'=>'Updates|Pages','CRO'=>'Tests|Improvements','Tracking'=>'Integrations|Checks','Retention'=>'Flows|Campaigns','Technical Support'=>'Issues resolved'],
        'creator_scout' => ['Research'=>'Qualified creators','Outreach'=>'Unique creators contacted','Onboarding'=>'Signed creators','Coordination'=>'Approved deliverables'],
        'leadgen'       => ['Strategy'=>'Plans','Creative'=>'Briefs|Assets','Campaign Execution'=>'Campaigns|Forms','Optimisation'=>'Brand cycles|Tests','Tracking & CRM'=>'Integrations|Checks','Client Management'=>'Requests resolved|Reports'],
        'leadgen_video' => $video,
        'marketplace'   => ['Listings'=>'SKUs updated','Advertising'=>'Campaigns|Optimisation cycles','Account Operations'=>'Issues resolved|Checks','Sale Events'=>'Plans','Reporting'=>'Reports'],
        'sales'         => ['Prospecting'=>'Qualified prospects','Outreach'=>'Unique contacts','Meetings'=>'Meetings','Conversion'=>'Proposals|Deals|Handoffs'],
        'shoot_lead'    => ['Content Planning'=>'Scripts|Plans','Shoot Planning'=>'Shoot plans','Shoot Execution'=>'Shoots','Client Management'=>'Requests resolved'],
        'camera'        => ['Photography'=>'Usable photos','Videography'=>'Concepts captured','Shoot Preparation'=>'Shoots prepared','Footage Delivery'=>'Shoot uploads'],
        'pb_video'      => array_merge($video, ['Organic Videos'=>'Videos|Long-form videos']),
        'helper'        => ['Preparation'=>'Setups','Logistics'=>'Requests fulfilled','Shoot Support'=>'Shoots supported'],
        '*'             => ['Helped a Teammate'=>'Tasks','Client Onboarding'=>'Onboarding steps','Internal Meeting'=>'','Training'=>'','Administration'=>'','Other Internal Work'=>''],
    ];
}
function wlSlug(string $s): string { return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($s)), '_'); }

function wlMigrate(PDO $pdo): void {
    try {
        $v = $pdo->query("SELECT `value` FROM settings WHERE `key`='wl_schema'")->fetchColumn();
        if ($v === WL_SCHEMA_VERSION) return;
        if (!(int)$pdo->query("SELECT GET_LOCK('wl_migrate',20)")->fetchColumn()) return;
        $cols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('session_ver', $cols))    $pdo->exec('ALTER TABLE users ADD COLUMN session_ver INT NOT NULL DEFAULT 0');
        if (!in_array('must_change_pw', $cols)) $pdo->exec('ALTER TABLE users ADD COLUMN must_change_pw TINYINT(1) NOT NULL DEFAULT 0');
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        foreach ([
            "wl_people (user_id VARCHAR(36) PRIMARY KEY, job_role VARCHAR(40) NOT NULL, team VARCHAR(60) NOT NULL, pod VARCHAR(40) NOT NULL DEFAULT '', reviewer_id VARCHAR(36) NULL, fallback_reviewer_id VARCHAR(36) NULL, daily_minutes INT NOT NULL DEFAULT 480, start_date DATE NOT NULL, cost_access TINYINT(1) NOT NULL DEFAULT 0, KEY idx_wlp_rev (reviewer_id))",
            "wl_clients (brand_id VARCHAR(36) PRIMARY KEY, service_line VARCHAR(30) NOT NULL DEFAULT 'ecommerce', pod VARCHAR(40) NOT NULL DEFAULT '', worklog_only TINYINT(1) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1, retainer DECIMAL(12,2) NULL)",
            "wl_units (id VARCHAR(60) PRIMARY KEY, label VARCHAR(80) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1)",
            "wl_categories (id VARCHAR(100) PRIMARY KEY, job_role VARCHAR(40) NOT NULL, name VARCHAR(80) NOT NULL, time_only TINYINT(1) NOT NULL DEFAULT 0, is_rework TINYINT(1) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1, sort_order INT NOT NULL DEFAULT 0, KEY idx_wlc_role (job_role))",
            "wl_category_units (category_id VARCHAR(100) NOT NULL, unit_id VARCHAR(60) NOT NULL, sort_order INT NOT NULL DEFAULT 0, PRIMARY KEY (category_id,unit_id))",
            "wl_days (id VARCHAR(36) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, work_date DATE NOT NULL, expected_minutes INT NOT NULL, state VARCHAR(12) NOT NULL DEFAULT 'draft', submitted_at DATETIME NULL, reviewed_at DATETIME NULL, reviewed_by VARCHAR(36) NULL, UNIQUE KEY uq_wld (user_id,work_date), KEY idx_wld_state (state,work_date))",
            "wl_logs (id VARCHAR(36) PRIMARY KEY, day_id VARCHAR(36) NOT NULL, user_id VARCHAR(36) NOT NULL, work_date DATE NOT NULL, context_type VARCHAR(15) NOT NULL, brand_id VARCHAR(36) NULL, brand_name VARCHAR(255) NOT NULL DEFAULT '', category_id VARCHAR(100) NOT NULL, category_name VARCHAR(80) NOT NULL, is_rework TINYINT(1) NOT NULL DEFAULT 0, unit_id VARCHAR(60) NULL, unit_label VARCHAR(80) NOT NULL DEFAULT '', description VARCHAR(250) NOT NULL, minutes INT NOT NULL, qty INT NULL, status VARCHAR(12) NOT NULL, evidence_url VARCHAR(500) NOT NULL DEFAULT '', job_role VARCHAR(40) NOT NULL, team VARCHAR(60) NOT NULL, pod VARCHAR(40) NOT NULL DEFAULT '', version INT NOT NULL DEFAULT 1, client_key VARCHAR(64) NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, deleted_at DATETIME NULL, UNIQUE KEY uq_wll_key (user_id,client_key), KEY idx_wll_user (user_id,work_date), KEY idx_wll_brand (brand_id,work_date), KEY idx_wll_team (team,work_date), KEY idx_wll_cat (category_id,unit_id,work_date), CONSTRAINT fk_wll_day FOREIGN KEY (day_id) REFERENCES wl_days(id))",
            "wl_reviews (id BIGINT AUTO_INCREMENT PRIMARY KEY, day_id VARCHAR(36) NOT NULL, actor_id VARCHAR(36) NOT NULL, actor_name VARCHAR(255) NOT NULL, action VARCHAR(12) NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '', prior_state VARCHAR(12) NOT NULL, new_state VARCHAR(12) NOT NULL, created_at DATETIME NOT NULL, KEY idx_wlr_day (day_id), CONSTRAINT fk_wlr_day FOREIGN KEY (day_id) REFERENCES wl_days(id))",
            "wl_calendar (id VARCHAR(36) PRIMARY KEY, off_date DATE NOT NULL, user_id VARCHAR(36) NOT NULL DEFAULT '', label VARCHAR(120) NOT NULL DEFAULT '', UNIQUE KEY uq_wlcal (off_date,user_id))",
            "wl_costs (id VARCHAR(36) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, effective_from DATE NOT NULL, hourly_cost DECIMAL(10,2) NOT NULL, UNIQUE KEY uq_wlcost (user_id,effective_from))",
            "wl_scorecards (id VARCHAR(36) PRIMARY KEY, subject VARCHAR(80) NOT NULL, period CHAR(7) NOT NULL, quality TINYINT NULL, results TINYINT NULL, teamwork TINYINT NULL, comments TEXT NOT NULL, kpi_json TEXT NOT NULL, decision VARCHAR(20) NOT NULL DEFAULT '', decision_note TEXT NOT NULL, updated_by VARCHAR(255) NOT NULL DEFAULT '', updated_at DATETIME NOT NULL, UNIQUE KEY uq_wls (subject,period))",
            // Weekly targets. subject: r:<role> for everyone in a role, u:<user id> for one person. metric: out:<category>|<unit> or kpi:<name>
            "wl_targets (subject VARCHAR(50) NOT NULL, metric VARCHAR(170) NOT NULL, target DECIMAL(14,2) NOT NULL, updated_by VARCHAR(255) NOT NULL DEFAULT '', updated_at DATETIME NOT NULL, PRIMARY KEY (subject,metric))",
            "wl_requests (id VARCHAR(36) PRIMARY KEY, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, password VARCHAR(255) NOT NULL DEFAULT '', job_role VARCHAR(40) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending', ip VARCHAR(64) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, decided_by VARCHAR(255) NOT NULL DEFAULT '', decided_at DATETIME NULL, KEY idx_wlrq (status,created_at), KEY idx_wlrq_email (email(100)))",
            "wl_merges (id VARCHAR(36) PRIMARY KEY, kept_id VARCHAR(36) NOT NULL, removed_id VARCHAR(36) NOT NULL, name VARCHAR(255) NOT NULL, backup_json LONGTEXT NOT NULL, done_by VARCHAR(255) NOT NULL DEFAULT '', done_at DATETIME NOT NULL)",
            // v6: when each brand's month was last filled from Shopify, Meta and Google
            "budget_sync (brand_id VARCHAR(36) NOT NULL, ym CHAR(7) NOT NULL, tried_at DATETIME NULL, done_at DATETIME NULL, note VARCHAR(1000) NOT NULL DEFAULT '', PRIMARY KEY (brand_id,ym))",
        ] as $def) $pdo->exec("CREATE TABLE IF NOT EXISTS $def $t");
        // v3: work and time approval per entry, weekly evaluations and the approval chain
        $add = function (string $table, array $defs) use ($pdo) {
            $have = $pdo->query("SHOW COLUMNS FROM $table")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($defs as $c => $d) if (!in_array($c, $have)) $pdo->exec("ALTER TABLE $table ADD COLUMN $c $d");
        };
        $add('wl_logs', ['verdict'=>"VARCHAR(10) NOT NULL DEFAULT ''",'on_time'=>'TINYINT(1) NULL','approved_minutes'=>'INT NULL','review_note'=>"VARCHAR(300) NOT NULL DEFAULT ''"]);
        $add('wl_scorecards', ['stage'=>"VARCHAR(12) NOT NULL DEFAULT 'draft'",'evidence_json'=>'TEXT NULL','rated_by'=>"VARCHAR(255) NOT NULL DEFAULT ''",'checked_by'=>"VARCHAR(255) NOT NULL DEFAULT ''",'check_note'=>"VARCHAR(500) NOT NULL DEFAULT ''"]);
        $pdo->exec('ALTER TABLE wl_scorecards MODIFY period VARCHAR(10) NOT NULL');
        // v4: every entry is new work, a variation or a redo, in any role. This replaces the separate Rework categories.
        // redo_own is set by the lead: 1 = our mistake, 0 = client or brief change.
        $add('wl_logs', ['kind'=>"VARCHAR(10) NOT NULL DEFAULT 'new'",'redo_own'=>'TINYINT(1) NULL']);
        $pdo->exec("UPDATE wl_logs SET kind='redo' WHERE is_rework=1 AND kind='new'");
        $pdo->exec('UPDATE wl_categories SET active=0 WHERE is_rework=1');

        $add('wl_clients', ['inactive_at'=>'DATETIME NULL','inactive_by'=>"VARCHAR(255) NOT NULL DEFAULT ''"]);

        $unit = $pdo->prepare('INSERT IGNORE INTO wl_units (id,label) VALUES (?,?)');
        $cat  = $pdo->prepare('INSERT IGNORE INTO wl_categories (id,job_role,name,time_only,is_rework,sort_order) VALUES (?,?,?,?,?,?)');
        $cu   = $pdo->prepare('INSERT IGNORE INTO wl_category_units (category_id,unit_id,sort_order) VALUES (?,?,?)');
        foreach (wlSeedCatalogue() as $role => $cats) {
            // On an update add only what is new, so categories an admin has edited stay as they are.
            if ($v !== false) $cats = $role === '*' ? ['Helped a Teammate' => 'Tasks'] : [];
            $i = $role === '*' ? 100 : 0;
            foreach ($cats as $name => $units) {
                $cid = ($role === '*' ? 'shared' : $role) . '-' . wlSlug($name);
                $cat->execute([$cid, $role, $name, $units === '' ? 1 : 0, 0, $i++]);
                foreach ($units === '' ? [] : explode('|', $units) as $n => $label) {
                    $unit->execute([wlSlug($label), $label]);
                    $cu->execute([$cid, wlSlug($label), $n]);
                }
            }
        }
        // POA used to show for everyone without a permission. It is now a real one, so logins that exist today keep it.
        if ($v === false) {
            $up = $pdo->prepare('UPDATE users SET pages=? WHERE id=?');
            foreach ($pdo->query('SELECT id,pages FROM users')->fetchAll(PDO::FETCH_ASSOC) as $u) {
                $p = json_decode($u['pages'], true) ?: [];
                $up->execute([json_encode(array_values(array_unique(array_merge($p, ['poa','worklog'])))), $u['id']]);
            }
        }
        $ins = $pdo->prepare("INSERT IGNORE INTO settings (`key`,`value`,updated_by) VALUES (?,?,'system')");
        $ins->execute(['wl_workdays', '1,2,3,4,5,6']);
        $ins->execute(['wl_edit_days', '6']); $ins->execute(['wl_join', '1']); $ins->execute(['wl_join_domains', 'digifyce.com, digifyce.in']);
        // v5: a client created from the Budget page with an all-capitals name got a blank internal name, so nobody could be given access to it.
        foreach ($pdo->query("SELECT id,name FROM brands WHERE slug=''")->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $s = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($b['name'])), '-') ?: 'client'; $q = $pdo->prepare('SELECT COUNT(*) FROM brands WHERE slug=?'); $q->execute([$s]);
            if ($q->fetchColumn()) $s .= '-'.substr($b['id'], 0, 6); $pdo->prepare('UPDATE brands SET slug=? WHERE id=?')->execute([$s, $b['id']]);
            foreach ($pdo->query("SELECT id,brands FROM users WHERE brands<>'*'")->fetchAll(PDO::FETCH_ASSOC) as $u) { $l = json_decode($u['brands'], true) ?: []; if (in_array('', $l, true)) $pdo->prepare('UPDATE users SET brands=? WHERE id=?')->execute([json_encode(array_map(fn($x) => $x === '' ? $s : $x, $l)), $u['id']]); }
        }
        $pdo->exec("UPDATE settings SET `value`='6' WHERE `key`='wl_edit_days' AND `value`='2' AND updated_by='system'");
        $pdo->prepare("INSERT INTO settings (`key`,`value`,updated_by) VALUES ('wl_schema',?,'system') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)")->execute([WL_SCHEMA_VERSION]);
        $pdo->query("SELECT RELEASE_LOCK('wl_migrate')")->fetchAll();
    } catch (Throwable $e) { error_log('Work Log migration: ' . $e->getMessage()); }
}

// ── Access rules ─────────────────────────────────────────────
/** Pod Leads look after everyone in their pod except other leads and management. */
function wlInPodOf(?array $me, array $p): bool {
    return $me && $me['job_role'] === 'executionist' && $me['pod'] !== '' && $p['pod'] === $me['pod'] && !in_array($p['job_role'], ['founder','growth_head','digital_lead','executionist'], true);
}
function wlPerson(string $uid): ?array { return dbGet('SELECT * FROM wl_people WHERE user_id=?', [$uid]); }

/** User ids whose logs $user may read (always includes their own). */
function wlVisibleIds(array $user): array {
    if ($user['role'] === 'superadmin') return array_column(dbAll('SELECT user_id FROM wl_people'), 'user_id');
    $me = wlPerson($user['id']);
    $scope = $me ? (WL_ROLES[$me['job_role']]['scope'] ?? 'self') : 'self';
    $ids = [$user['id']];
    foreach (dbAll('SELECT user_id,team,job_role,pod,reviewer_id,fallback_reviewer_id FROM wl_people') as $p) {
        if ($p['reviewer_id'] === $user['id'] || $p['fallback_reviewer_id'] === $user['id']
            || ($scope === 'all' && $p['job_role'] !== 'founder')
            || ($scope === 'delivery' && !in_array($p['job_role'], ['founder','sales']))
            || ($scope === 'pods' && $p['pod'] !== '' && !in_array($p['job_role'], ['founder','growth_head']))
            || wlInPodOf($me, $p)) $ids[] = $p['user_id'];
    }
    return array_values(array_unique($ids));
}
/** Who may approve work and rate: the reviewer or backup, the person's Pod Lead, the Growth Head for delivery teams, and superadmins. */
function wlCanReview(array $user, string $uid): bool {
    if ($uid === $user['id']) return false;
    if ($user['role'] === 'superadmin') return true;
    $p = wlPerson($uid);
    if (!$p) return false;
    if (in_array($user['id'], [$p['reviewer_id'], $p['fallback_reviewer_id']], true)) return true;
    $me = wlPerson($user['id']);
    return wlInPodOf($me, $p) || ($me && $me['job_role'] === 'growth_head' && !in_array($p['job_role'], ['founder','growth_head','sales'], true));
}
function wlPerms(array $user): array {
    $super = $user['role'] === 'superadmin';
    $me = wlPerson($user['id']);
    $scope = $me ? (WL_ROLES[$me['job_role']]['scope'] ?? 'self') : 'self';
    $reviews = (bool)dbGet('SELECT user_id FROM wl_people WHERE reviewer_id=? OR fallback_reviewer_id=? LIMIT 1', [$user['id'], $user['id']]);
    return ['log'=>(bool)$me, 'team'=>$super || $reviews || $scope !== 'self', 'clients'=>$super || $scope !== 'self' || ($me && $me['job_role'] === 'executionist'),
            'perf'=>$super || $reviews || $scope !== 'self', 'setup'=>$super, 'brands'=>$super || ($me && in_array($me['job_role'], ['growth_head','digital_lead'], true)), 'requests'=>$super ? (int)dbGet("SELECT COUNT(*) c FROM wl_requests WHERE status='pending'")['c'] : 0, 'cost'=>$super || ($me && $me['cost_access'])];
}
/** Slugs of clients that exist only for the Work Log; the marketing tools leave them out. */
function wlHiddenSlugs(): array {
    static $h = null;
    return $h ??= array_column(dbAll('SELECT b.slug FROM wl_clients c JOIN brands b ON b.id=c.brand_id WHERE c.worklog_only=1 OR c.active=0'), 'slug');
}
function wlToolBrands(array $brands): array {
    $h = wlHiddenSlugs();
    return $h ? array_values(array_filter($brands, fn($b) => !in_array($b['slug'], $h, true))) : $brands;
}
