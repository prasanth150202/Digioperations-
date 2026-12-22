<?php
// Work Log setup, superadmin only: access requests from the join page, and merging a client that was added twice.
// Included by worklog.php; blocked from direct access in .htaccess.

// ── Access requests ──────────────────────────────────────────
if ($action === 'requests') {
    wlNeed($perms['setup']);
    if ($method === 'GET') json_out(['on'=>getSetting('wl_join', '1') === '1','domains'=>getSetting('wl_join_domains', ''),
        'rows'=>dbAll("SELECT id,name,email,job_role,status,created_at,decided_by,decided_at FROM wl_requests ORDER BY status='pending' DESC,created_at DESC LIMIT 200")]);
    if ($method === 'PUT') {
        $d = array_values(array_unique(array_filter(array_map(fn($x) => ltrim(strtolower(trim($x)), '@'), explode(',', (string)bodyGet('domains', ''))))));
        foreach ($d as $x) if (!preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $x)) json_err("\"$x\" is not an email domain, like digifyce.com", 422);
        if (!$d) json_err('Add at least one email domain', 422);
        setSetting('wl_join', bodyGet('on') ? '1' : '0', $user['name']); setSetting('wl_join_domains', implode(', ', $d), $user['name']);
        auditLog($user['id'], $user['name'], 'JOIN_LINK', (bodyGet('on') ? 'on' : 'off').' '.implode(',', $d));
        json_out(['ok'=>true]);
    }
    if ($method === 'POST') {
        $do = bodyGet('do'); if (!in_array($do, ['approve','decline'], true)) json_err('Unknown action', 422);
        $rid = (string)bodyGet('id', ''); $r = dbGet('SELECT * FROM wl_requests WHERE id=?', [$rid]); if (!$r) json_err('Not found', 404);
        // The admin's choices decide the access, not what the person asked for.
        $c = $do === 'approve' ? wlCleanPeople([['name'=>bodyGet('name', $r['name']),'email'=>$r['email'],'job_role'=>bodyGet('job_role', ''),'pod'=>bodyGet('pod', ''),'brands'=>bodyGet('brands', '')]])[0] : null;
        wlTx(function () use ($rid, $do, $c, $user) {
            $r = dbGet('SELECT * FROM wl_requests WHERE id=? FOR UPDATE', [$rid]); if ($r['status'] !== 'pending') json_err('This request was already '.$r['status'], 409);
            if ($do === 'approve') {
                if (dbGet('SELECT id FROM users WHERE email=?', [$r['email']])) json_err('This email already has a login. Decline the request and edit that person instead', 409);
                wlMakePeople([$c + ['hash'=>$r['password']]]);
            }
            // The password is not kept here once the request is decided.
            dbRun("UPDATE wl_requests SET status=?,password='',decided_by=?,decided_at=? WHERE id=?", [$do === 'approve' ? 'approved' : 'declined', $user['name'], wlNow(), $rid]);
        });
        auditLog($user['id'], $user['name'], 'ACCESS_'.strtoupper($do), $r['email'].($c ? ' as '.$c['role'] : ''));
        json_out(['ok'=>true]);
    }
}

// ── Merge a client that was added twice ──────────────────────
function wlSameName(string $n): string { return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($n)); }
/** Every table that ties rows to a client. */
function wlBrandTables(): array {
    return array_column(dbAll("SELECT c.TABLE_NAME t FROM information_schema.COLUMNS c JOIN information_schema.TABLES x ON x.TABLE_SCHEMA=c.TABLE_SCHEMA AND x.TABLE_NAME=c.TABLE_NAME WHERE c.TABLE_SCHEMA=DATABASE() AND c.COLUMN_NAME='brand_id' AND x.TABLE_TYPE='BASE TABLE'"), 't');
}
/** Clients whose names match, the one to keep first: a clean internal name wins, then the one with more budget days. */
function wlDuplicates(): array {
    $g = []; foreach (dbAll('SELECT b.id,b.name,b.slug,(SELECT COUNT(*) FROM budget_days d WHERE d.brand_id=b.id) days FROM brands b') as $b) if (($k = wlSameName($b['name'])) !== '') $g[$k][] = $b;
    $o = []; foreach ($g as $k => $l) if (count($l) > 1) {
        usort($l, fn($a, $b) => [preg_replace('/[^a-z0-9]/', '', $b['slug']) === $k, (int)$b['days']] <=> [preg_replace('/[^a-z0-9]/', '', $a['slug']) === $k, (int)$a['days']]);
        $o[] = ['name'=>$l[0]['name'],'keep'=>$l[0]['id'],'remove'=>$l[1]['id']];
    }
    return $o;
}
function wlMergePair(string $keep, string $drop): array {
    $a = dbGet('SELECT * FROM brands WHERE id=?', [$keep]); $b = dbGet('SELECT * FROM brands WHERE id=?', [$drop]);
    if (!$a || !$b || $keep === $drop) json_err('Choose two different clients', 422);
    if (wlSameName($a['name']) !== wlSameName($b['name'])) json_err('Only clients with the same name can be merged', 422);
    $ia = json_decode($a['integrations_json'] ?? '', true) ?: []; $ib = json_decode($b['integrations_json'] ?? '', true) ?: [];
    foreach (['shopify_subdomain'=>'Shopify stores','meta_ad_account_ids'=>'Meta ad accounts','google_ads_customer_id'=>'Google Ads accounts','ga4_property_id'=>'GA4 properties'] as $k => $n)
        if (!empty($ia[$k]) && !empty($ib[$k]) && $ia[$k] !== $ib[$k]) json_err("These two are connected to different $n, so they may not be the same client", 409);
    return [$a, $b, $ia, $ib];
}
/** Months both have: the budget with more days entered stays, and takes the days it is missing from the other. */
function wlMergeMonths(string $keep, string $drop): array {
    $q = fn($id) => dbAll('SELECT m.*,(SELECT COUNT(*) FROM budget_days d WHERE d.month_id=m.id) days FROM budget_months m WHERE m.brand_id=? ORDER BY m.year,m.month', [$id]);
    $mine = []; foreach ($q($keep) as $m) $mine[$m['year'].'-'.$m['month']] ??= $m;
    $o = []; foreach ($q($drop) as $m) if ($k = $mine[$m['year'].'-'.$m['month']] ?? null) {
        [$stay, $go] = (int)$k['days'] >= (int)$m['days'] ? [$k, $m] : [$m, $k];
        $o[] = ['label'=>$m['label'],'stay'=>$stay,'go'=>$go,'fill'=>array_column(dbAll('SELECT g.id FROM budget_days g LEFT JOIN budget_days s ON s.month_id=? AND s.day_number=g.day_number WHERE g.month_id=? AND s.id IS NULL', [$stay['id'], $go['id']]), 'id')];
        if ($stay === $m) $mine[$m['year'].'-'.$m['month']] = $m;
    }
    return $o;
}
if ($action === 'merge') {
    wlNeed($perms['setup']); $keep = (string)($_GET['keep'] ?? bodyGet('keep', '')); $drop = (string)($_GET['remove'] ?? bodyGet('remove', '')); [$a, $b, $ia, $ib] = wlMergePair($keep, $drop);
    if ($method === 'GET') {
        $n = ['budget_months'=>'Budget months','reports'=>'Reports','strategy_generations'=>'Strategies','poa_generations'=>'POAs','consultant_generations'=>'AI Consultant results','pricing_products'=>'Products','wl_logs'=>'Work Log entries']; $c = []; $t = wlBrandTables();
        foreach ($n as $k => $l) if (in_array($k, $t, true)) { $f = fn($id) => (int)dbGet("SELECT COUNT(*) c FROM `$k` WHERE brand_id=?", [$id])['c']; $c[] = [$l, $f($keep), $f($drop)]; }
        json_out(['name'=>$a['name'],'counts'=>$c,'months'=>array_map(fn($m) => ['label'=>$m['label'],'days'=>(int)$m['stay']['days'],'other'=>(int)$m['go']['days'],'added'=>count($m['fill'])], wlMergeMonths($keep, $drop))]);
    }
    if ($method === 'POST') {
        dbRun('DELETE FROM budget_sync WHERE brand_id=?', [$drop]);   // only says when it was last filled
        $tables = wlBrandTables();
        wlTx(function () use ($keep, $drop, $a, $b, $ia, $ib, $tables, $user) {
            foreach ([$keep, $drop] as $x) if (!dbGet('SELECT id FROM brands WHERE id=? FOR UPDATE', [$x])) json_err('This client was already merged', 409);
            $has = fn($t) => in_array($t, $tables, true); $gone = []; $empty = fn($v) => $v === null || $v === '' || $v === [] || $v === '[]' || $v === '{}';
            foreach (wlMergeMonths($keep, $drop) as $m) {
                foreach ($m['fill'] as $d) dbRun('UPDATE IGNORE budget_days SET month_id=?,brand_id=? WHERE id=?', [$m['stay']['id'], $keep, $d]);
                if ((float)$m['stay']['revenue_target'] <= 0 && (float)$m['go']['revenue_target'] > 0) dbRun('UPDATE budget_months SET revenue_target=?,overall_roas=? WHERE id=?', [$m['go']['revenue_target'], $m['go']['overall_roas'], $m['stay']['id']]);
                $gone['budget_months'][] = $m['go']; foreach (dbAll('SELECT * FROM budget_days WHERE month_id=?', [$m['go']['id']]) as $d) $gone['budget_days'][] = $d;
                dbRun('DELETE FROM budget_days WHERE month_id=?', [$m['go']['id']]); dbRun('DELETE FROM budget_months WHERE id=?', [$m['go']['id']]);
            }
            if ($has('report_manual_inputs')) foreach (dbAll('SELECT o.id oid,k.id kid,o.submitted_at os,k.submitted_at ks FROM report_manual_inputs o JOIN report_manual_inputs k ON k.brand_id=? AND k.period_month=o.period_month WHERE o.brand_id=?', [$keep, $drop]) as $r) {
                $x = $r['os'] && !$r['ks'] ? $r['kid'] : $r['oid']; $gone['report_manual_inputs'][] = dbGet('SELECT * FROM report_manual_inputs WHERE id=?', [$x]); dbRun('DELETE FROM report_manual_inputs WHERE id=?', [$x]);
            }
            // The same Shopify order saved under both names is one order.
            if ($has('shopify_customer_orders')) dbRun('DELETE o FROM shopify_customer_orders o JOIN shopify_customer_orders k ON k.brand_id=? AND k.shopify_order_id=o.shopify_order_id WHERE o.brand_id=?', [$keep, $drop]);
            foreach (['shopify_tokens','wl_clients'] as $t) if ($has($t) && dbGet("SELECT brand_id FROM `$t` WHERE brand_id=?", [$keep]) && ($o = dbGet("SELECT * FROM `$t` WHERE brand_id=?", [$drop]))) {
                if ($t === 'wl_clients') { $gone[$t][] = $o; dbRun("UPDATE wl_clients SET pod=IF(pod='',?,pod),retainer=COALESCE(retainer,?),worklog_only=LEAST(worklog_only,?),active=GREATEST(active,?) WHERE brand_id=?", [$o['pod'], $o['retainer'], $o['worklog_only'], $o['active'], $keep]); }
                dbRun("DELETE FROM `$t` WHERE brand_id=?", [$drop]);
            }
            foreach ($tables as $t) dbRun("UPDATE `$t` SET brand_id=? WHERE brand_id=?", [$keep, $drop]);
            dbRun('UPDATE wl_logs SET brand_name=? WHERE brand_id=?', [$a['name'], $keep]);
            foreach (dbAll("SELECT id,brands FROM users WHERE brands<>'*'") as $u) { $l = json_decode($u['brands'], true) ?: []; if (in_array($b['slug'], $l, true)) dbRun('UPDATE users SET brands=? WHERE id=?', [json_encode(array_values(array_unique(array_map(fn($s) => $s === $b['slug'] ? $a['slug'] : $s, $l)))), $u['id']]); }
            // Fill anything blank on the client that stays.
            foreach ($ib as $k => $v) if ($empty($ia[$k] ?? null)) $ia[$k] = $v;
            $ma = json_decode($a['memory_json'] ?? '', true) ?: []; foreach (json_decode($b['memory_json'] ?? '', true) ?: [] as $k => $v) if ($empty($ma[$k] ?? null)) $ma[$k] = $v;
            $f = fn($k) => $empty($a[$k] ?? null) ? ($b[$k] ?? null) : $a[$k];
            dbRun('UPDATE brands SET industry=?,platform=?,channels_config=?,logo=?,integrations_json=?,memory_json=? WHERE id=?', [(string)$f('industry'), (string)$f('platform'), $f('channels_config'), $f('logo'), json_encode($ia ?: new stdClass()), json_encode($ma ?: new stdClass()), $keep]);
            foreach ($tables as $t) if (dbGet("SELECT brand_id FROM `$t` WHERE brand_id=? LIMIT 1", [$drop])) throw new RuntimeException("rows left in $t");
            // What was dropped is kept, without passwords or keys, so it can be put back by hand.
            $b['integrations_json'] = json_encode(array_filter($ib, fn($k) => !preg_match('/token|secret|key/i', $k), ARRAY_FILTER_USE_KEY));
            dbRun('INSERT INTO wl_merges (id,kept_id,removed_id,name,backup_json,done_by,done_at) VALUES (?,?,?,?,?,?,?)', [uuid4(), $keep, $drop, $a['name'], json_encode(['brand'=>$b] + $gone, JSON_UNESCAPED_UNICODE), $user['name'], wlNow()]);
            dbRun('DELETE FROM brands WHERE id=?', [$drop]);
        });
        auditLog($user['id'], $user['name'], 'MERGE_CLIENT', $a['name'].': '.$b['slug'].' into '.$a['slug']);
        json_out(['ok'=>true]);
    }
}
