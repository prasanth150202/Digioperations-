<?php
// Performance: targets, weekly and monthly evaluations, and the approval chain
// Pod Lead rates -> Growth Head confirms -> Founder decides. Loaded by worklog.php only.
if (!isset($perms, $user, $method)) { http_response_code(403); exit; }

const WL_RATED = ['rated', 'confirmed'];

// ── Periods ──────────────────────────────────────────────────
/** '2026-W52', '2026-12' or '2026-Q4' => [from, to, type, previous period key]. */
function wlPeriodRange(string $p): array {
    if (preg_match('/^(\d{4})-W(\d{2})$/', $p, $m)) {
        $d = (new DateTime())->setISODate((int)$m[1], (int)$m[2])->setTime(0, 0);
        if ($d->format('o-\WW') !== $p) json_err('Invalid week', 422);
        return [$d->format('Y-m-d'), (clone $d)->modify('+6 days')->format('Y-m-d'), 'week', (clone $d)->modify('-7 days')->format('o-\WW')];
    }
    if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p)) return ["$p-01", date('Y-m-t', strtotime("$p-01")), 'month', date('Y-m', strtotime("$p-01 -1 month"))];
    if (preg_match('/^(\d{4})-Q([1-4])$/', $p, $m)) {
        $f = sprintf('%s-%02d-01', $m[1], $m[2] * 3 - 2); $b = strtotime("$f -3 months");
        return [$f, date('Y-m-t', strtotime("$f +2 months")), 'quarter', date('Y', $b).'-Q'.ceil(date('n', $b) / 3)];
    }
    json_err('Invalid period', 422);
}
/** Period from the request, or any from/to dates (those can be viewed but not rated). */
function wlEvalRange(): array {
    if (($_GET['period'] ?? '') !== '') { [$f, $t, $type, $prev] = wlPeriodRange((string)$_GET['period']); [$pf, $pt] = wlPeriodRange($prev); return [$f, $t, $type, $pf, $pt]; }
    [$f, $t] = wlRange(); $n = (int)((strtotime($t) - strtotime($f)) / 86400) + 1;
    return [$f, $t, 'custom', date('Y-m-d', strtotime("$f -$n days")), date('Y-m-d', strtotime("$f -1 day"))];
}
/** A period can be rated once its last working day has arrived. */
function wlPeriodDone(string $f, string $t): bool {
    $off = wlOff($f, $t); $last = $f;
    foreach (wlDays($f, $t) as $d) if (wlIsWorkday($d) && !isset($off["$d|"])) $last = $d;
    return wlToday() >= $last;
}

// ── Who sees what ────────────────────────────────────────────
function wlTeamOf(array $p): string { return $p['pod'] !== '' ? $p['pod'] : $p['team']; }
function wlTeamPeople(): array {   // management is not part of a team's numbers
    static $x = null;
    return $x ??= array_values(array_filter(wlPeople(array_column(dbAll('SELECT user_id FROM wl_people'), 'user_id')), fn($p) => $p['active'] && !in_array($p['job_role'], ['founder','growth_head'], true)));
}
/** Teams $user may open as a team. Reviewing one person in a team does not open the team. */
function wlMyTeams(array $user): array {
    $me = wlPerson($user['id']); $role = $me['job_role'] ?? ''; $super = $user['role'] === 'superadmin'; $o = [];
    foreach (wlTeamPeople() as $p) {
        $ok = $super || ($role === 'growth_head' && $p['job_role'] !== 'sales') || ($role === 'digital_lead' && $p['pod'] !== '') || ($role === 'executionist' && $me['pod'] !== '' && $p['pod'] === $me['pod']);
        if ($ok) $o[wlTeamOf($p)] = true;
    }
    return array_map('strval', array_keys($o));
}
function wlIsTop(array $user): bool { return $user['role'] === 'superadmin' || (wlPerson($user['id'])['job_role'] ?? '') === 'growth_head'; }
function wlCanRate(array $user, string $sub): bool {
    return str_starts_with($sub, 'u:') ? wlCanReview($user, substr($sub, 2)) : wlIsTop($user) && in_array(substr($sub, 2), wlMyTeams($user), true);
}
function wlCanOpen(array $user, string $sub): bool {
    if (str_starts_with($sub, 't:')) return in_array(substr($sub, 2), wlMyTeams($user), true);
    $uid = substr($sub, 2); return str_starts_with($sub, 'u:') && $uid !== $user['id'] && in_array($uid, wlVisibleIds($user), true);
}
/** Remove what this viewer may not see: unfinished ratings of others, and pay decisions for everyone but superadmins. */
function wlCardFor(array $user, ?array $c): ?array {
    if (!$c) return null;
    if (!in_array($c['stage'], WL_RATED, true) && !wlCanRate($user, $c['subject'])) return null;
    if (str_starts_with($c['subject'], 't:') && $c['stage'] !== 'confirmed' && !wlIsTop($user)) return null;
    $c['kpis'] = json_decode($c['kpi_json'], true) ?: []; $c['evidence'] = json_decode($c['evidence_json'] ?? '', true) ?: null; unset($c['kpi_json'], $c['evidence_json'], $c['id']);
    if ($user['role'] !== 'superadmin') unset($c['decision'], $c['decision_note']);
    return $c;
}

// ── Targets ──────────────────────────────────────────────────
function wlTargetsFor(array $p): array {
    static $t = null; if ($t === null) { $t = []; foreach (dbAll('SELECT subject,metric,target FROM wl_targets') as $r) $t[$r['subject']][$r['metric']] = (float)$r['target']; }
    return array_filter(array_merge($t['r:'.$p['job_role']] ?? [], $t['u:'.$p['user_id']] ?? []), fn($v) => $v > 0);
}
function wlUnitNames(): array {
    static $n = null; if ($n !== null) return $n; $n = [];
    foreach (dbAll('SELECT cu.category_id,cu.unit_id,c.name,u.label,c.job_role FROM wl_category_units cu JOIN wl_categories c ON c.id=cu.category_id JOIN wl_units u ON u.id=cu.unit_id') as $r) $n[$r['category_id'].'|'.$r['unit_id']] = ['category'=>$r['name'],'unit'=>$r['label'],'role'=>$r['job_role']];
    return $n;
}

// ── Evidence ─────────────────────────────────────────────────
function wlLevel(?float $v, float $above, float $meets): string { return $v === null ? 'none' : ($v >= $above ? 'above' : ($v >= $meets ? 'meets' : 'below')); }
function wlArea(?float $v, float $above, float $meets, array $x = []): array { return ['status'=>wlLevel($v, $above, $meets),'value'=>$v === null ? null : round($v * 100)] + $x; }
function wlRatio(int $a, int $b): ?float { return $b > 0 ? $a / $b : null; }
function wlNum(mixed $s): ?float { $s = str_replace([',', ' ', '₹'], '', (string)$s); return preg_match('/^-?\d+(\.\d+)?/', $s, $m) ? (float)$m[0] : null; }
/** Actual against target, 1.0 = on target. For cost, revisions and hours, lower is better. */
function wlKpiValue(array $kpis): ?float {
    $v = [];
    foreach ($kpis as $k) {
        $t = wlNum($k['target'] ?? ''); $a = wlNum($k['actual'] ?? ''); if ($t === null || $a === null || $t <= 0 || $a < 0) continue;
        $v[] = preg_match('/pacing/i', $k['name']) ? max(0, 1 - abs($a / $t - 1))
            : min(1.5, preg_match('/\bCAC\b|cost per|ACoS|revisions|hours|reshoots/i', $k['name']) ? ($a > 0 ? $t / $a : 1.5) : $a / $t);
    }
    return $v ? array_sum($v) / count($v) : null;
}
/** Output against target. Targets are per full week, so they shrink with leave, holidays and part-time hours. */
function wlOutputs(array $p, array $s): array {
    $week = count(array_filter(explode(',', getSetting('wl_workdays', '1,2,3,4,5,6')))) * (int)$p['daily_minutes']; $made = array_column($s['output'], null, 'key'); $o = [];
    foreach (wlTargetsFor($p) as $m => $t) if (str_starts_with($m, 'out:') && $week > 0) {
        $k = substr($m, 4); $n = wlUnitNames()[$k] ?? null; if (!$n) continue; $e = $t * max(0, $s['due_minutes'] - $s['credit']) / $week;
        $o[] = ['category'=>$n['category'],'unit'=>$n['unit'],'qty'=>(int)($made[$k]['qty'] ?? 0),'expected'=>round($e, 1)];
    }
    return $o;
}
function wlAreas(array $p, array $s, array $kpis = []): array {
    $items = wlOutputs($p, $s); $r = array_map(fn($i) => min(1.5, $i['qty'] / $i['expected']), array_filter($items, fn($i) => $i['expected'] > 0));
    $judged = $s['accepted'] + $s['changes'] + $s['rejected'];
    $rel = array_filter([wlRatio($s['submitted_days'], $s['due_days']), wlRatio($s['on_time'], $s['on_time'] + $s['late'])], fn($x) => $x !== null);
    return ['output'=>wlArea($r ? array_sum($r) / count($r) : null, 1.1, .9, ['items'=>$items]),
        'quality'=>wlArea($judged >= 3 ? $s['accepted'] / $judged : null, .95, .85, ['judged'=>$judged]),
        'reliability'=>wlArea($rel ? min($rel) : null, .98, .9),
        'kpi'=>wlArea(wlKpiValue($kpis), 1.1, .9)];
}
/** Sales against target for the days with sales entered in the Budget Tracker. */
function wlClientResults(array $ids, string $f, string $t): array {
    if (!$ids) return []; $o = $seen = [];
    foreach (dbAll('SELECT m.id,m.brand_id,m.year,m.month,m.total_days,m.revenue_target,b.name FROM budget_months m JOIN brands b ON b.id=m.brand_id WHERE m.revenue_target>0 AND m.year*100+m.month BETWEEN ? AND ? AND m.brand_id IN ('.wlIn($ids).')', array_merge([(int)date('Ym', strtotime($f)), (int)date('Ym', strtotime($t))], $ids)) as $m) {
        $once = $m['brand_id'].$m['year'].'-'.$m['month']; if (isset($seen[$once])) continue; $seen[$once] = true;   // the same month entered twice counts once
        foreach (dbAll('SELECT * FROM budget_days WHERE month_id=?', [$m['id']]) as $d) {
            $date = sprintf('%04d-%02d-%02d', $m['year'], $m['month'], $d['day_number']); if ($date < $f || $date > $t) continue;
            $ch = json_decode($d['channels_json'] ?? '', true) ?: []; $sales = array_filter(array_map(fn($c) => is_array($c) ? ($c['sales'] ?? null) : null, $ch), fn($x) => $x !== null);
            foreach (['meta'=>['meta'],'google'=>['google'],'mp'=>['amazon','flipkart','mp'],'ret'=>['email','whatsapp','push_notifications','ret']] as $col => $keys) if ($d[$col.'_sales'] !== null && !array_intersect($keys, array_keys($ch))) $sales[] = $d[$col.'_sales'];
            if (!$sales) continue;
            $o[$m['brand_id']] ??= ['name'=>$m['name'],'sales'=>0.0,'target'=>0.0,'days'=>0];
            $o[$m['brand_id']]['sales'] += array_sum($sales); $o[$m['brand_id']]['target'] += $m['revenue_target'] / max(1, (int)$m['total_days']); $o[$m['brand_id']]['days']++;
        }
    }
    foreach ($o as &$x) { $x['pct'] = round($x['sales'] / $x['target'] * 100); $x['sales'] = round($x['sales']); $x['target'] = round($x['target']); }
    return $o;
}
/** Clients a team answers for: its pod's clients, or the service line of a team without pods. */
function wlTeamClients(string $team): array {
    $line = ['Lead Gen'=>'leadgen','Marketplace'=>'marketplace','Shoot'=>'personal_branding'][$team] ?? '';
    return array_column(dbAll('SELECT b.id,b.name FROM wl_clients c JOIN brands b ON b.id=c.brand_id WHERE c.active=1 AND ((c.pod<>\'\' AND c.pod=?) OR (c.pod=\'\' AND c.service_line=?)) ORDER BY b.name', [$team, $line]), 'name', 'id');
}
function wlLoad(array $s): ?float { return $s['due_days'] >= 3 && $s['available'] ? $s['logged'] / $s['available'] : null; }
function wlTeamAreas(array $rows, array $results, array $kpis): array {
    $sum = fn($k) => array_sum(array_map(fn($r) => $r['s'][$k], $rows)); $avg = fn($v) => ($v = array_filter($v, fn($x) => $x !== null)) ? array_sum($v) / count($v) : null;
    $out = $avg(array_map(fn($r) => $r['areas']['output']['value'] === null ? null : $r['areas']['output']['value'] / 100, $rows)); $ot = wlRatio($sum('on_time'), $sum('on_time') + $sum('late'));
    $judged = $sum('accepted') + $sum('changes') + $sum('rejected'); $load = array_filter(array_map(fn($r) => wlLoad($r['final']), $rows), fn($x) => $x !== null);
    $res = array_map(fn($x) => min(1.5, $x['pct'] / 100), array_values($results)); if (($k = wlKpiValue($kpis)) !== null) $res[] = $k;
    $odd = count(array_filter($load, fn($x) => $x > 1.1 || $x < .6));
    return ['results'=>wlArea($avg($res), 1.1, .9), 'delivery'=>wlArea($out !== null && $ot !== null ? min($out, $ot) : ($out ?? $ot), 1.1, .9),
        'quality'=>wlArea($judged >= 3 ? $sum('accepted') / $judged : null, .95, .85, ['judged'=>$judged]),
        'balance'=>['status'=>count($load) < 2 ? 'none' : ($odd ? 'below' : 'meets'),'value'=>count($load) < 2 ? null : round((count($load) - $odd) / count($load) * 100)]];
}
/** Everything needed to show or rate the given people: approved numbers, areas, trend against the last period, warnings. */
function wlEvidence(array $people, string $f, string $t, string $pf, string $pt, array $cards): array {
    $s = wlStats($people, $f, $t, 'approved'); $fin = wlStats($people, $f, $t, 'final'); $prev = wlStats($people, $pf, $pt, 'approved'); $o = [];
    foreach ($people as $p) {
        $u = $p['user_id']; $x = $s[$u]; $y = $fin[$u]; $a = wlAreas($p, $x, json_decode($cards["u:$u"]['kpi_json'] ?? '', true) ?: []); $b = wlAreas($p, $prev[$u]); $w = [];
        if ($n = count($x['missing'])) $w[] = "$n day".($n > 1 ? 's' : '').' not submitted';
        if ($x['waiting']) $w[] = $x['waiting'].' day'.($x['waiting'] > 1 ? 's' : '').' waiting for approval';
        if ($y['blocked']) $w[] = $y['blocked'].' blocked';
        if ($x['logged'] && $x['redo_own'] / $x['logged'] > .15) $w[] = round($x['redo_own'] / $x['logged'] * 100).'% of time fixing our mistakes';
        if ($a['quality']['status'] === 'below') $w[] = 'Low first-time acceptance';
        if ($a['output']['status'] === 'below' && !$x['waiting']) $w[] = 'Below output target';
        $l = wlLoad($y); if ($l !== null && $l > 1.1) $w[] = 'Overloaded: '.round($l * 100).'% of hours'; elseif ($l && $l < .6) $w[] = 'Only '.round($l * 100).'% of hours logged';
        $o[$u] = ['p'=>$p,'s'=>$x,'final'=>$y,'areas'=>$a,'flags'=>$w,'prev'=>['logged'=>$prev[$u]['logged'],'output'=>$b['output']['value'],'quality'=>$b['quality']['value']]];
    }
    return $o;
}
function wlCards(string $period): array { return $period === '' ? [] : array_column(dbAll('SELECT * FROM wl_scorecards WHERE period=?', [$period]), null, 'subject'); }
/** Where a rating contradicts the evidence, so the lead has to explain it. */
function wlMismatch(string $status, ?int $r): bool { return $r !== null && (($status === 'below' && $r >= 3) || ($status === 'meets' && ($r <= 2 || $r === 5)) || ($status === 'above' && $r <= 2)); }

// ── Dashboard ────────────────────────────────────────────────
if ($method === 'GET' && $action === 'overview') {
    wlNeed($perms['perf']); [$f, $t, $type, $pf, $pt] = wlEvalRange(); $key = in_array($type, ['week','month'], true) ? $_GET['period'] : '';
    $cards = wlCards($key); $teams = wlMyTeams($user); $see = array_flip(array_diff(wlVisibleIds($user), [$user['id']]));
    $all = array_values(array_filter(wlPeople(array_column(dbAll('SELECT user_id FROM wl_people'), 'user_id')), fn($p) => $p['active'] && $p['job_role'] !== 'founder'));
    $need = array_values(array_filter($all, fn($p) => isset($see[$p['user_id']]) || ($p['job_role'] !== 'growth_head' && in_array(wlTeamOf($p), $teams, true))));
    $ev = wlEvidence($need, $f, $t, $pf, $pt, $cards);
    // Same-role averages use everyone in the role and leave this endpoint only as an average.
    $peers = wlStats($all, $f, $t, 'approved'); $past = wlStats($need, date('Y-m-d', strtotime("$f -84 days")), date('Y-m-d', strtotime("$f -1 day")), 'approved');
    $rows = [];
    foreach ($ev as $u => $e) {
        if (!isset($see[$u])) continue; $p = $e['p']; $s = $e['s'];
        foreach ($s['output'] as &$o) {
            $q = $n = $c = 0;
            foreach ($all as $x) if ($x['job_role'] === $p['job_role'] && $x['user_id'] !== $u) foreach ($peers[$x['user_id']]['output'] as $y) if ($y['key'] === $o['key'] && $y['qty'] > 0) { $q += $y['qty']; $n += $y['minutes']; $c++; }
            $o['peers'] = $c; $o['peer_qty'] = $c ? round($q / $c, 1) : null; $o['peer_mpu'] = $q ? round($n / $q) : null; $o['mpu'] = $o['qty'] ? round($o['minutes'] / $o['qty']) : null; $o['past_mpu'] = null;
            foreach ($past[$u]['output'] as $y) if ($y['key'] === $o['key'] && $y['qty']) $o['past_mpu'] = round($y['minutes'] / $y['qty']);
        } unset($o);
        $kt = wlTargetsFor($p); $names = WL_ROLES[$p['job_role']]['kpis'] ?? [];
        $rows[] = ['subject'=>"u:$u",'user_id'=>$u,'name'=>$p['name'],'job_role'=>$p['job_role'],'role_label'=>WL_ROLES[$p['job_role']]['label'] ?? '','team'=>$p['job_role'] === 'growth_head' ? 'Management' : wlTeamOf($p),
            'kpi_names'=>array_map(fn($n) => ['name'=>$n,'target'=>isset($kt["kpi:$n"]) ? rtrim(rtrim(number_format($kt["kpi:$n"], 2, '.', ''), '0'), '.') : ''], $names),
            'can_rate'=>wlCanRate($user, "u:$u"),'areas'=>$e['areas'],'flags'=>$e['flags'],'prev'=>$e['prev'],'submitted_minutes'=>$e['final']['logged'],'card'=>wlCardFor($user, $cards["u:$u"] ?? null)]
            + array_diff_key($s, ['missing'=>1]) + ['missing'=>count($s['missing'])];
    }
    $trows = [];
    foreach ($teams as $name) {
        $m = array_values(array_filter($ev, fn($e) => $e['p']['job_role'] !== 'growth_head' && wlTeamOf($e['p']) === $name)); if (!$m) continue;
        $c = $cards["t:$name"] ?? null; $cl = wlTeamClients($name); $res = wlClientResults(array_keys($cl), $f, $t); $kp = json_decode($c['kpi_json'] ?? '', true) ?: [];
        $sum = fn($k, $w = 's') => array_sum(array_map(fn($e) => $e[$w][$k], $m)); $out = []; $by = [];
        foreach ($m as $e) { foreach ($e['s']['output'] as $o) { $out[$o['key']] ??= ['qty'=>0,'minutes'=>0,'variations'=>0,'redos'=>0] + $o; $out[$o['key']]['variations'] += $o['variations']; $out[$o['key']]['redos'] += $o['redos']; $out[$o['key']]['qty'] += $o['qty']; $out[$o['key']]['minutes'] += $o['minutes']; } foreach ($e['s']['by_client'] as $n => $v) $by[$n] = ($by[$n] ?? 0) + $v; }
        arsort($by);
        $trows[] = ['subject'=>"t:$name",'name'=>$name,'people'=>count($m),'areas'=>wlTeamAreas($m, $res, $kp),'results'=>array_values($res),
            'kpi_names'=>array_map(fn($n) => ['name'=>"$n: result",'target'=>''], array_values(array_diff_key($cl, $res))),'can_rate'=>wlCanRate($user, "t:$name"),'card'=>wlCardFor($user, $c),
            'prev'=>['logged'=>array_sum(array_map(fn($e) => $e['prev']['logged'], $m))],'attention'=>count(array_filter($m, fn($e) => $e['flags'])),'output'=>array_values($out),'by_client'=>(object)$by,'submitted_minutes'=>$sum('logged', 'final')]
            + array_combine($k = ['logged','available','client','rework','redo_own','variation','due_days','submitted_days','waiting','accepted','changes','rejected','on_time','late','helped','offday'], array_map($sum, $k));
    }
    json_out(['from'=>$f,'to'=>$t,'type'=>$type,'period'=>$key,'done'=>$key !== '' && wlPeriodDone($f, $t),'teams'=>$trows,'people'=>$rows,'can_confirm'=>wlIsTop($user),'can_decide'=>$user['role'] === 'superadmin']);
}
/** Eight weeks up to $t: hours, output and quality, for one person or a team. */
function wlTrend(array $people, string $t): array {
    $end = strtotime(min($t, wlToday())); $mon = strtotime('-'.((int)date('N', $end) - 1).' days', $end); $o = [];
    for ($i = 7; $i >= 0; $i--) {
        $f = date('Y-m-d', strtotime("-$i weeks", $mon)); $st = wlStats($people, $f, date('Y-m-d', strtotime("$f +6 days")), 'approved'); $v = []; $a = $j = $m = $av = 0;
        foreach ($people as $p) { $s = $st[$p['user_id']]; $m += $s['logged']; $av += $s['available']; $a += $s['accepted']; $j += $s['accepted'] + $s['changes'] + $s['rejected']; $x = wlAreas($p, $s)['output']['value']; if ($x !== null) $v[] = $x; }
        $o[] = ['week'=>$f,'minutes'=>$m,'available'=>$av,'output'=>$v ? round(array_sum($v) / count($v)) : null,'quality'=>$j >= 3 ? round($a / $j * 100) : null];
    }
    return $o;
}
if ($method === 'GET' && $action === 'evaldetail') {
    wlNeed($perms['perf']); [$f, $t] = wlEvalRange(); $sub = (string)($_GET['subject'] ?? ''); wlNeed(wlCanOpen($user, $sub)); $x = substr($sub, 2);
    $person = str_starts_with($sub, 'u:'); $people = $person ? wlPeople([$x]) : array_values(array_filter(wlTeamPeople(), fn($p) => wlTeamOf($p) === $x)); if (!$people) json_err('Not found', 404);
    $hist = array_values(array_filter(array_map(fn($c) => wlCardFor($user, $c), dbAll('SELECT * FROM wl_scorecards WHERE subject=? ORDER BY updated_at DESC LIMIT 60', [$sub]))));
    $work = $person ? dbAll("SELECT l.work_date,l.brand_name,l.category_name,l.unit_label,l.description,l.minutes,l.approved_minutes,l.qty,l.status,l.kind,l.redo_own,l.verdict,l.on_time,l.review_note,l.evidence_url,d.state FROM wl_logs l JOIN wl_days d ON d.id=l.day_id WHERE l.user_id=? AND l.deleted_at IS NULL AND d.state IN ('submitted','reviewed') AND l.work_date BETWEEN ? AND ? ORDER BY l.work_date DESC,l.created_at LIMIT 200", [$x, $f, $t]) : [];
    json_out(['trend'=>wlTrend($people, $t),'history'=>$hist,'work'=>$work]);
}

// ── Rating and the approval chain ────────────────────────────
if ($method === 'PUT' && $action === 'scorecard') {
    wlNeed($perms['perf']); $key = (string)bodyGet('period', ''); [$f, $t, $type, $prev] = wlPeriodRange($key); if (!in_array($type, ['week','month'], true)) json_err('Rate a week or a month', 422);
    $sub = (string)bodyGet('subject', ''); wlNeed(wlCanRate($user, $sub)); $person = str_starts_with($sub, 'u:'); $top = wlIsTop($user); $submit = (bool)bodyGet('submit', false);
    if ($f > wlToday()) json_err('That period has not started', 422);
    $rate = function (string $k) { $v = bodyGet($k); if ($v === null || $v === '') return null; $v = filter_var($v, FILTER_VALIDATE_INT); if (!$v || $v < 1 || $v > 5) json_err('Ratings go from 1 to 5', 422); return $v; };
    $q = $rate('quality'); $r = $rate('results'); $w = $rate('teamwork'); $com = trim(mb_substr((string)bodyGet('comments', ''), 0, 4000));
    $kpis = []; foreach (array_slice((array)bodyGet('kpis', []), 0, 30) as $k) if (is_array($k)) $kpis[] = ['name'=>mb_substr((string)($k['name'] ?? ''), 0, 120),'target'=>mb_substr((string)($k['target'] ?? ''), 0, 40),'actual'=>mb_substr((string)($k['actual'] ?? ''), 0, 40)];
    $kj = json_encode($kpis, JSON_UNESCAPED_UNICODE); $snap = null;
    if ($submit) {
        if (!wlPeriodDone($f, $t)) json_err("This $type is not over yet. Save it as a draft for now", 422);
        if ($q === null || $r === null || $w === null) json_err('Give all three ratings', 422);
        $people = $person ? wlPeople([substr($sub, 2)]) : array_values(array_filter(wlTeamPeople(), fn($p) => wlTeamOf($p) === substr($sub, 2)));
        [$pf, $pt] = wlPeriodRange($prev); $ev = wlEvidence($people, $f, $t, $pf, $pt, $person ? [$sub => ['kpi_json'=>$kj]] : []);
        if ($n = array_sum(array_map(fn($e) => $e['s']['waiting'], $ev))) json_err("Approve the $n waiting day".($n > 1 ? 's' : '').' first, so the rating uses checked work', 422);
        if ($person) { $snap = reset($ev)['areas']; $res = $snap['kpi']['status'] !== 'none' ? $snap['kpi']['status'] : $snap['output']['status']; }
        else { $snap = wlTeamAreas(array_values($ev), wlClientResults(array_keys(wlTeamClients(substr($sub, 2))), $f, $t), $kpis); $res = $snap['results']['status'] !== 'none' ? $snap['results']['status'] : $snap['delivery']['status']; }
        if ((wlMismatch($snap['quality']['status'], $q) || wlMismatch($res, $r)) && mb_strlen($com) < 10) json_err('Your rating does not match the evidence. Explain why in the comments', 422);
        $snap = array_map(fn($a) => ['status'=>$a['status'],'value'=>$a['value']], $snap);
    }
    json_out(wlTx(function () use ($sub, $key, $q, $r, $w, $com, $kj, $snap, $submit, $top, $user) {
        dbRun("INSERT IGNORE INTO wl_scorecards (id,subject,period,comments,kpi_json,decision_note,updated_at) VALUES (?,?,?,'','[]','',?)", [uuid4(), $sub, $key, wlNow()]);
        $old = dbGet('SELECT * FROM wl_scorecards WHERE subject=? AND period=? FOR UPDATE', [$sub, $key]);
        if ($old['stage'] === 'confirmed' && !$top) json_err('This evaluation is confirmed. Ask the Growth Head to send it back', 409);
        if ($old['decision'] !== '' && $user['role'] !== 'superadmin') json_err('A decision is already recorded, so this cannot change', 409);
        $stage = $submit ? ($top ? 'confirmed' : 'rated') : ($old['stage'] === 'sent_back' ? 'sent_back' : 'draft');
        if (!$submit && $old['stage'] === 'confirmed') json_err('This evaluation is confirmed. Submit it again to change it', 409);
        dbRun('UPDATE wl_scorecards SET quality=?,results=?,teamwork=?,comments=?,kpi_json=?,stage=?,evidence_json=COALESCE(?,evidence_json),rated_by=?,checked_by=?,check_note=?,updated_by=?,updated_at=? WHERE id=?',
            [$q, $r, $w, $com, $kj, $stage, $snap ? json_encode($snap) : null, $old['rated_by'] !== '' && $top ? $old['rated_by'] : $user['name'], $stage === 'confirmed' ? $user['name'] : '', $stage === 'sent_back' ? $old['check_note'] : '', $user['name'], wlNow(), $old['id']]);
        auditLog($user['id'], $user['name'], 'WORKLOG_EVALUATION', "$sub $key $stage $q/$r/$w");
        return ['ok'=>true,'stage'=>$stage];
    }));
}
if ($method === 'POST' && $action === 'cardstage') {
    wlNeed($perms['perf']); $key = (string)bodyGet('period', ''); $type = wlPeriodRange($key)[2]; $sub = (string)bodyGet('subject', ''); $do = bodyGet('do', ''); $note = trim(mb_substr((string)bodyGet('note', ''), 0, 2000)); $super = $user['role'] === 'superadmin';
    wlNeed(wlIsTop($user) && wlCanRate($user, $sub));
    json_out(wlTx(function () use ($key, $type, $sub, $do, $note, $super, $user) {
        $c = dbGet('SELECT * FROM wl_scorecards WHERE subject=? AND period=? FOR UPDATE', [$sub, $key]); if (!$c) json_err('Nothing to check yet', 404);
        if ($do === 'confirm') {
            if ($c['stage'] !== 'rated') json_err('This evaluation is not waiting for you', 409);
            dbRun("UPDATE wl_scorecards SET stage='confirmed',checked_by=?,check_note='' WHERE id=?", [$user['name'], $c['id']]);
        } elseif ($do === 'send_back') {
            if (!in_array($c['stage'], WL_RATED, true)) json_err('This evaluation was not submitted', 409);
            if ($c['decision'] !== '' && !$super) json_err('A decision is already recorded, so this cannot change', 409);
            if ($note === '') json_err('Say what should change', 422);
            dbRun("UPDATE wl_scorecards SET stage='sent_back',checked_by=?,check_note=?,decision='',decision_note='' WHERE id=?", [$user['name'], mb_substr($note, 0, 500), $c['id']]);
        } elseif ($do === 'decide') {
            wlNeed($super); $d = (string)bodyGet('decision', '');
            if (!in_array($d, ['','incentive','raise','hold','support'], true)) json_err('Unknown decision', 422);
            if ($type !== 'month') json_err('Decisions are made on monthly evaluations', 422);
            if ($c['stage'] !== 'confirmed') json_err('Confirm the evaluation before deciding', 409);
            dbRun('UPDATE wl_scorecards SET decision=?,decision_note=? WHERE id=?', [$d, $note, $c['id']]);
        } else json_err('Unknown action', 422);
        auditLog($user['id'], $user['name'], 'WORKLOG_EVALUATION', "$sub $key $do".($do === 'send_back' ? " $note" : ''));   // the pay decision stays out of the general log
        return ['ok'=>true];
    }));
}
/** What an employee sees about themselves: finished ratings and progress, never pay decisions or who else was rated. */
if ($method === 'GET' && $action === 'myresults') {
    $p = wlPeople([$user['id']]); if (!$p) json_err('No work profile', 404); $p = $p[0]; $t0 = wlToday(); $wk = (new DateTime($t0))->format('o-\WW'); $o = [];
    foreach (dbAll("SELECT * FROM wl_scorecards WHERE subject=? AND stage IN ('rated','confirmed') ORDER BY updated_at DESC LIMIT 60", ['u:'.$user['id']]) as $c) {
        [$f, $t, $type] = wlPeriodRange($c['period']); if ($type === 'month' && ($c['stage'] !== 'confirmed' || $t >= $t0)) continue;
        $o[] = ['period'=>$c['period'],'type'=>$type,'from'=>$f,'to'=>$t,'quality'=>$c['quality'],'results'=>$c['results'],'teamwork'=>$c['teamwork'],'comments'=>$c['comments'],'rated_by'=>$c['rated_by'],'kpis'=>json_decode($c['kpi_json'], true) ?: [],'evidence'=>json_decode($c['evidence_json'] ?? '', true) ?: null];
    }
    usort($o, fn($a, $b) => [$b['to'], $b['type']] <=> [$a['to'], $a['type']]);
    $now = []; foreach (['This week'=>$wk, 'This month'=>substr($t0, 0, 7)] as $n => $k) { [$f, $t] = wlPeriodRange($k); $s = wlStats([$p], $f, $t, 'approved')[$user['id']]; $a = wlAreas($p, $s); unset($a['kpi']); $now[] = ['name'=>$n,'approved'=>$s['logged'],'waiting'=>$s['waiting'],'areas'=>$a]; }
    json_out(['now'=>$now,'results'=>$o]);
}
if ($action === 'targets') {
    wlNeed($perms['setup']);
    if ($method === 'GET') { $o = []; foreach (dbAll('SELECT subject,metric,target FROM wl_targets') as $r) $o[$r['subject']][$r['metric']] = (float)$r['target']; json_out(['targets'=>(object)$o]); }
    if ($method === 'PUT') {
        $sub = (string)bodyGet('subject', ''); $role = str_starts_with($sub, 'r:') ? substr($sub, 2) : (wlPerson(substr($sub, 2))['job_role'] ?? ''); if (!isset(WL_ROLES[$role]) || !preg_match('/^[ru]:/', $sub)) json_err('Unknown role or person', 422);
        $set = [];
        foreach ((array)bodyGet('targets', []) as $m => $v) {
            $m = (string)$m; $n = str_starts_with($m, 'out:') ? (wlUnitNames()[substr($m, 4)]['role'] ?? null) : null;
            if (!($n === $role || $n === '*' || (str_starts_with($m, 'kpi:') && in_array(substr($m, 4), WL_ROLES[$role]['kpis'], true)))) json_err('Unknown target', 422);
            if ($v === '' || $v === null) { $set[$m] = null; continue; }
            $v = filter_var($v, FILTER_VALIDATE_FLOAT); if ($v === false || $v <= 0 || $v > 1e10) json_err('Targets must be above 0', 422); $set[$m] = $v;
        }
        wlTx(function () use ($sub, $set, $user) { foreach ($set as $m => $v) if ($v === null) dbRun('DELETE FROM wl_targets WHERE subject=? AND metric=?', [$sub, $m]); else dbRun('INSERT INTO wl_targets (subject,metric,target,updated_by,updated_at) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE target=VALUES(target),updated_by=VALUES(updated_by),updated_at=VALUES(updated_at)', [$sub, $m, $v, $user['name'], wlNow()]); });
        auditLog($user['id'], $user['name'], 'WORKLOG_TARGETS', "$sub ".json_encode($set, JSON_UNESCAPED_UNICODE)); json_out(['ok'=>true]);
    }
}
