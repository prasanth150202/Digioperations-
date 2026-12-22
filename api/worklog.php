<?php
// Work Log API: daily time + output, reviews, team/client reports, scorecards, setup.
require_once __DIR__ . '/config.php';
$user   = requireAuth();
requirePage($user, 'worklog');
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$id     = $_GET['id'] ?? '';
$perms  = wlPerms($user);

// ── Helpers ──────────────────────────────────────────────────
function wlToday(): string { return (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d'); }
function wlNow(): string { return gmdate('Y-m-d H:i:s'); }
function wlDate(mixed $d): string {
    $x = is_string($d) ? DateTime::createFromFormat('!Y-m-d', $d) : false;
    if (!$x || $x->format('Y-m-d') !== $d) json_err('Invalid date', 422);
    return $d;
}
function wlRange(): array {
    $f = wlDate($_GET['from'] ?? ''); $t = wlDate($_GET['to'] ?? '');
    if ($f > $t) json_err('The start date is after the end date', 422);
    if ((strtotime($t) - strtotime($f)) / 86400 > 370) json_err('Choose a range of one year or less', 422);
    return [$f, $t];
}
function wlIn(array $ids): string { return $ids ? implode(',', array_fill(0, count($ids), '?')) : "''"; }
function wlDays(string $f, string $t): array {
    $o = []; for ($d = new DateTime($f), $e = new DateTime($t); $d <= $e; $d->modify('+1 day')) $o[] = $d->format('Y-m-d');
    return $o;
}
function wlIsWorkday(string $d): bool {
    static $w = null; $w ??= explode(',', getSetting('wl_workdays', '1,2,3,4,5,6'));
    return in_array((new DateTime($d))->format('N'), $w, true);
}
/** [date|user_id => true]; a company holiday has an empty user_id. */
function wlCalendar(string $f, string $t): array {
    $o = []; foreach (dbAll('SELECT off_date,user_id FROM wl_calendar WHERE off_date BETWEEN ? AND ?', [$f, $t]) as $r) $o[$r['off_date'].'|'.$r['user_id']] = true;
    return $o;
}
/**
 * Working days on which most of the team logged nothing: treated as a day off for everyone.
 * Decided only once the logging window has closed, and only with 5 or more people expected that day.
 * A calendar row for '*work' means an admin said it was a normal working day.
 * Returns [date => ['logged'=>n,'expected'=>n]].
 */
function wlDetectedOff(string $f, string $t, array $cal): array {
    $t = min($t, wlToday()); if ($f > $t) return [];
    $people = dbAll("SELECT p.user_id,p.start_date,p.daily_minutes FROM wl_people p JOIN users u ON u.id=p.user_id WHERE u.active=1 AND p.job_role<>'founder'");
    if (count($people) < 5) return [];
    $n = array_column(dbAll("SELECT l.work_date,COUNT(DISTINCT l.user_id) n FROM wl_logs l JOIN wl_people p ON p.user_id=l.user_id JOIN users u ON u.id=l.user_id WHERE u.active=1 AND p.job_role<>'founder' AND l.deleted_at IS NULL AND l.work_date BETWEEN ? AND ? GROUP BY l.work_date", [$f, $t]), 'n', 'work_date');
    $o = [];
    foreach (wlDays($f, $t) as $d) {
        if (isset($cal["$d|*work"]) || !wlIsWorkday($d) || wlWindowOpen($d)) continue;
        $e = count(array_filter($people, fn($p) => wlExpected($p, $d, $cal) > 0)); $l = (int)($n[$d] ?? 0);
        if ($e >= 5 && $l * 2 < $e) $o[$d] = ['logged'=>$l,'expected'=>$e];
    }
    return $o;
}
function wlOff(string $f, string $t): array {
    $c = wlCalendar($f, $t);
    foreach (wlDetectedOff($f, $t, $c) as $d => $x) $c["$d|"] = true;
    return $c;
}
function wlDetectedList(string $f, string $t): array {
    $o = []; foreach (wlDetectedOff($f, $t, wlCalendar($f, $t)) as $d => $x) $o[] = ['date'=>$d] + $x;
    return $o;
}
function wlExpected(array $p, string $d, array $off): int {
    if ($d < $p['start_date'] || !wlIsWorkday($d) || isset($off["$d|"]) || isset($off["$d|{$p['user_id']}"])) return 0;
    return (int)$p['daily_minutes'];
}
/** Can this date still be started or edited by its owner? Counts back working days. */
function wlWindowOpen(string $d): bool {
    $today = wlToday();
    if ($d > $today) return false;
    $left = max(0, (int)getSetting('wl_edit_days', '2'));
    for ($x = new DateTime($today); $x->format('Y-m-d') > $d; ) {
        if ($left <= 0) return false;
        $x->modify('-1 day');
        if (wlIsWorkday($x->format('Y-m-d'))) $left--;
    }
    return true;
}
function wlEditable(?array $day, string $d): bool {
    if ($day && $day['state'] === 'returned') return true;
    return (!$day || $day['state'] === 'draft') && wlWindowOpen($d);
}
/** Working days in the last two weeks this person has not submitted but still can. Leave and holidays never count. */
function wlPending(array $p): array {
    $t = wlToday(); $f = date('Y-m-d', strtotime("$t -14 days")); $y = date('Y-m-d', strtotime("$t -1 day")); $off = wlOff($f, $y);
    $days = []; foreach (dbAll('SELECT * FROM wl_days WHERE user_id=? AND work_date BETWEEN ? AND ?', [$p['user_id'], $f, $t]) as $d) $days[$d['work_date']] = $d;
    return array_values(array_filter(wlDays($f, $t), fn($d) => ($days[$d]['state'] ?? '') === 'returned' || ($d < $t && wlExpected($p, $d, $off) && wlEditable($days[$d] ?? null, $d))));
}
function wlTx(callable $fn): mixed {   // json_err() exits, and closing the connection rolls back
    $pdo = db(); $pdo->beginTransaction();
    try { $r = $fn($pdo); $pdo->commit(); return $r; }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('Work Log: '.$e->getMessage()); json_err('Could not save. Try again.', 500); }
}
/** The person's day row, created if missing, locked until the transaction ends. */
function wlLockDay(array $p, string $d): array {
    dbRun('INSERT IGNORE INTO wl_days (id,user_id,work_date,expected_minutes) VALUES (?,?,?,?)', [uuid4(), $p['user_id'], $d, wlExpected($p, $d, wlOff($d, $d))]);
    return dbGet('SELECT * FROM wl_days WHERE user_id=? AND work_date=? FOR UPDATE', [$p['user_id'], $d]);
}
function wlEvent(array $day, array $user, string $act, string $reason, string $new): void {
    dbRun('INSERT INTO wl_reviews (day_id,actor_id,actor_name,action,reason,prior_state,new_state,created_at) VALUES (?,?,?,?,?,?,?,?)',
        [$day['id'], $user['id'], $user['name'], $act, $reason, $day['state'], $new, wlNow()]);
}
/** Every active client, by name only: people help outside their own pod. `mine` marks the assigned ones. */
function wlMyClients(array $user): array {
    $rows = dbAll("SELECT b.id,b.slug,b.name,COALESCE(c.service_line,'ecommerce') service_line FROM brands b LEFT JOIN wl_clients c ON c.brand_id=b.id WHERE COALESCE(c.active,1)=1 ORDER BY b.name");
    return array_map(fn($b) => ['id'=>$b['id'],'name'=>$b['name'],'mine'=>canAccessBrand($user, $b['slug'])], $rows);
}
/** Growth Heads look after every brand; a Digital Lead switches only the brands they handle. */
function wlCanSwitch(array $user, string $slug): bool {
    return $user['role'] === 'superadmin' || (wlPerson($user['id'])['job_role'] ?? '') === 'growth_head' || canAccessBrand($user, $slug);
}
function wlSetActive(string $id, array $b, bool $on, array $user): void {
    dbRun('INSERT IGNORE INTO wl_clients (brand_id) VALUES (?)', [$id]);
    if ((int)dbGet('SELECT active FROM wl_clients WHERE brand_id=?', [$id])['active'] === (int)$on) return;
    dbRun('UPDATE wl_clients SET active=?,inactive_at=?,inactive_by=? WHERE brand_id=?', [(int)$on, $on ? null : wlNow(), $on ? '' : $user['name'], $id]);
    auditLog($user['id'], $user['name'], $on ? 'BRAND_ACTIVE' : 'BRAND_INACTIVE', $b['name']);
}
function wlCategories(?string $role): array {
    $cats = dbAll('SELECT * FROM wl_categories WHERE active=1' . ($role === null ? '' : " AND job_role IN (?, '*')") . ' ORDER BY sort_order,name', $role === null ? [] : [$role]);
    $u = []; foreach (dbAll('SELECT cu.category_id,u.id,u.label FROM wl_category_units cu JOIN wl_units u ON u.id=cu.unit_id WHERE u.active=1 ORDER BY cu.sort_order') as $r) $u[$r['category_id']][] = ['id'=>$r['id'],'label'=>$r['label']];
    foreach ($cats as &$c) { $c['units'] = $u[$c['id']] ?? []; $c['time_only'] = (int)$c['time_only']; }
    return $cats;
}
/** Validate an entry; returns the columns to store. */
function wlEntry(array $user, array $p, ?array $old = null): array {
    $b = body();
    $ctx = $b['context'] ?? '';
    $brand = null;
    if ($ctx === 'client') {
        foreach (wlMyClients($user) as $x) if ($x['id'] === ($b['brand_id'] ?? '')) $brand = $x;
        // Fixing an entry made before the brand was switched off is fine; new work for it is not.
        if (!$brand && $old && $old['brand_id'] === ($b['brand_id'] ?? '')) $brand = ['id'=>$old['brand_id'],'name'=>$old['brand_name']];
        if (!$brand && dbGet('SELECT brand_id FROM wl_clients WHERE brand_id=? AND active=0', [(string)($b['brand_id'] ?? '')])) json_err('This brand is inactive, so work cannot be logged for it', 422);
        if (!$brand) json_err('Choose a client from the list', 422);
    } elseif ($ctx === 'new_business') {
        if (!in_array($p['job_role'], WL_NEW_BUSINESS_ROLES, true)) json_err('New Business is not available for your role', 422);
    } elseif ($ctx !== 'internal') json_err('Choose a client or Internal', 422);
    $cat = null; foreach (wlCategories($p['job_role']) as $c) if ($c['id'] === ($b['category_id'] ?? '')) $cat = $c;
    if (!$cat) json_err('Choose a work category for your role', 422);
    $desc = trim(preg_replace('/\s+/u', ' ', (string)($b['description'] ?? '')));
    if (mb_strlen($desc) < 3 || mb_strlen($desc) > 250) json_err('Describe the work in 3 to 250 characters', 422);
    $min = filter_var($b['minutes'] ?? null, FILTER_VALIDATE_INT);
    if ($min === false || $min < 1 || $min > 1440) json_err('Enter the time spent (1 minute to 24 hours)', 422);
    $status = $b['status'] ?? '';
    if (!in_array($status, ['completed','in_progress','blocked'], true)) json_err('Choose a status', 422);
    $unit = null; $qty = null;
    if (!$cat['time_only']) {
        foreach ($cat['units'] as $x) if ($x['id'] === ($b['unit_id'] ?? '')) $unit = $x;
        if (!$unit) json_err('Choose an output unit', 422);
        $qty = filter_var($b['qty'] ?? null, FILTER_VALIDATE_INT);
        if ($qty === false || $qty < 0 || $qty > 100000) json_err('Quantity must be a whole number, 0 or more', 422);
        if ($status === 'completed' && $qty === 0) json_err('Completed work needs a quantity. Use In progress if nothing is finished yet', 422);
    }
    $kind = $cat['time_only'] ? 'new' : (string)($b['kind'] ?? 'new');
    if (!in_array($kind, ['new','variation','redo'], true)) json_err('Choose New, Variation or Redo', 422);
    $url = trim((string)($b['evidence_url'] ?? ''));
    if ($url !== '' && (!preg_match('#^https?://#i', $url) || !filter_var($url, FILTER_VALIDATE_URL) || strlen($url) > 500)) json_err('The link must start with http:// or https://', 422);
    return ['context_type'=>$ctx,'brand_id'=>$brand['id'] ?? null,'brand_name'=>$brand['name'] ?? ($ctx === 'internal' ? 'Internal' : 'New Business'),
        'category_id'=>$cat['id'],'category_name'=>$cat['name'],'kind'=>$kind,'is_rework'=>$kind === 'redo' ? 1 : 0,'unit_id'=>$unit['id'] ?? null,'unit_label'=>$unit['label'] ?? '',
        'description'=>$desc,'minutes'=>$min,'qty'=>$qty,'status'=>$status,'evidence_url'=>$url];
}
function wlCheckTotal(string $dayId, int $add, string $except = ''): void {
    $t = (int)dbGet('SELECT COALESCE(SUM(minutes),0) t FROM wl_logs WHERE day_id=? AND deleted_at IS NULL AND id<>?', [$dayId, $except])['t'];
    if ($t + $add > 1440) json_err('A day cannot have more than 24 hours logged', 422);
}
function wlPeople(array $ids): array {
    return dbAll('SELECT p.*,u.name,u.email,u.active,u.brands FROM wl_people p JOIN users u ON u.id=p.user_id WHERE p.user_id IN ('.wlIn($ids).') ORDER BY p.team,p.pod,u.name', $ids);
}
/** Which client belongs to which pod, by brand id. */
function wlBrandPods(): array { static $b = null; return $b ??= array_column(dbAll("SELECT brand_id,pod FROM wl_clients WHERE pod<>''"), 'pod', 'brand_id'); }
/**
 * Time, capacity, compliance and output per person for a range. Today counts as due only once submitted.
 * $only: '' = everything logged, 'final' = submitted or approved days, 'approved' = days the lead approved.
 * Once approved, the lead's time replaces the logged time, and rejected work no longer counts as output.
 */
function wlStats(array $people, string $f, string $t, string $only = ''): array {
    $ids = array_column($people, 'user_id'); if (!$ids) return [];
    $today = wlToday(); $off = wlOff($f, $t); $in = wlIn($ids);
    $days = []; foreach (dbAll("SELECT * FROM wl_days WHERE work_date BETWEEN ? AND ? AND user_id IN ($in)", array_merge([$f,$t], $ids)) as $d) $days[$d['user_id']][$d['work_date']] = $d;
    $logs = []; foreach (dbAll("SELECT l.*,d.state FROM wl_logs l JOIN wl_days d ON d.id=l.day_id WHERE l.deleted_at IS NULL AND l.work_date BETWEEN ? AND ? AND l.user_id IN ($in)" . ['' => '', 'final' => " AND d.state IN ('submitted','reviewed')", 'approved' => " AND d.state='reviewed'"][$only], array_merge([$f,$t], $ids)) as $l) $logs[$l['user_id']][] = $l;
    $returns = array_column(dbAll("SELECT d.user_id,COUNT(*) n FROM wl_reviews r JOIN wl_days d ON d.id=r.day_id WHERE r.action='return' AND d.work_date BETWEEN ? AND ? AND d.user_id IN ($in) GROUP BY d.user_id", array_merge([$f,$t], $ids)), 'n', 'user_id');
    $out = [];
    foreach ($people as $p) {
        $u = $p['user_id'];
        $s = ['available'=>0,'logged'=>0,'client'=>0,'rework'=>0,'due_days'=>0,'submitted_days'=>0,'missing'=>[],'waiting'=>0,'returned_open'=>0,'offday'=>0,'by_client'=>[],'returns'=>(int)($returns[$u] ?? 0),'blocked'=>0,'completed'=>0,'output'=>[],'due_minutes'=>0,'approved_days'=>0,'accepted'=>0,'changes'=>0,'rejected'=>0,'on_time'=>0,'late'=>0,'trimmed'=>0,'helped'=>0,'variation'=>0,'redo_own'=>0,'credit'=>0]; $own = 0;
        $isOff = [];
        foreach (wlDays($f, min($t, $today)) as $d) {
            $day = $days[$u][$d] ?? null;
            $e = wlExpected($p, $d, $off); if ($e && $day) $e = (int)$day['expected_minutes'] ?: $e;
            $s['available'] += $e; $isOff[$d] = !$e;
            $done = $day && in_array($day['state'], ['submitted','reviewed']);
            if ($day && $day['state'] === 'submitted') $s['waiting']++;
            if ($day && $day['state'] === 'returned') $s['returned_open']++;
            if ($day && $day['state'] === 'reviewed') $s['approved_days']++;
            if ($e && ($d < $today || $done)) { $s['due_days']++; $s['due_minutes'] += $e; if ($done) $s['submitted_days']++; else $s['missing'][] = $d; }
        }
        foreach ($logs[$u] ?? [] as $l) {
            $m = (int)($l['approved_minutes'] ?? $l['minutes']); $s['logged'] += $m; $s['trimmed'] += (int)$l['minutes'] - $m;
            $redo = $l['kind'] === 'redo'; $mine = $redo && (int)$l['redo_own'] === 1;
            // Quality is about getting it right the first time, so accepting a redo adds nothing.
            if (!$redo && isset(['accepted'=>1,'changes'=>1,'rejected'=>1][$l['verdict']])) $s[$l['verdict']]++;
            if ($mine) { $s['redo_own'] += $m; if ($l['status'] === 'completed') $own++; }
            if ($l['kind'] === 'variation') $s['variation'] += $m;
            // Targets are for new work: time on variations and client changes makes the target smaller.
            if ($l['kind'] !== 'new' && !$mine && $l['verdict'] !== 'rejected') $s['credit'] += $m;
            if ($l['on_time'] !== null) $s[$l['on_time'] ? 'on_time' : 'late']++;
            if (($bp = wlBrandPods()[$l['brand_id'] ?? ''] ?? '') !== '' && $p['pod'] !== '' && $bp !== $p['pod']) $s['helped'] += $m; $s['by_client'][$l['brand_name']] = ($s['by_client'][$l['brand_name']] ?? 0) + $m;
            if (!empty($isOff[$l['work_date']])) $s['offday'] += $m;
            if ($l['context_type'] === 'client') $s['client'] += $m;
            if ($l['is_rework']) $s['rework'] += $m;
            if ($l['status'] === 'blocked') $s['blocked']++;
            if ($l['status'] === 'completed') $s['completed']++;
            if ($l['unit_id'] && $l['verdict'] !== 'rejected') {
                $k = $l['category_id'].'|'.$l['unit_id'];
                $s['output'][$k] ??= ['key'=>$k,'category'=>$l['category_name'],'unit'=>$l['unit_label'],'qty'=>0,'minutes'=>0,'variations'=>0,'redos'=>0];
                if ($l['kind'] === 'new') { $s['output'][$k]['qty'] += (int)$l['qty']; $s['output'][$k]['minutes'] += $m; }
                else $s['output'][$k][$redo ? 'redos' : 'variations'] += (int)$l['qty'];
            }
        }
        // A redo for our own mistake means an earlier piece was not right first time, unless the lead already marked it.
        $fix = min($s['accepted'], max(0, $own - $s['changes'] - $s['rejected'])); $s['accepted'] -= $fix; $s['changes'] += $fix;
        $s['output'] = array_values($s['output']); arsort($s['by_client']); $s['by_client'] = (object)$s['by_client'];
        $out[$u] = $s;
    }
    return $out;
}
function wlRates(): array { $r = []; foreach (dbAll('SELECT * FROM wl_costs ORDER BY effective_from') as $c) $r[$c['user_id']][] = $c; return $r; }
function wlRateOn(array $rates, string $uid, string $d): ?float {
    $x = null; foreach ($rates[$uid] ?? [] as $c) if ($c['effective_from'] <= $d) $x = (float)$c['hourly_cost'];
    return $x;
}
function wlNeed(bool $ok): void { if (!$ok) json_err('Access denied', 403); }

/** The person's latest pieces of work, so continuing or redoing one takes a tap instead of typing. */
function wlRecent(string $uid, string $d): array {
    $o = [];
    foreach (dbAll('SELECT context_type,brand_id,brand_name,category_id,unit_id,description,status,kind FROM wl_logs WHERE user_id=? AND deleted_at IS NULL AND work_date BETWEEN ? AND ? ORDER BY work_date DESC,created_at DESC LIMIT 60', [$uid, date('Y-m-d', strtotime("$d -14 days")), $d]) as $l)
        $o[$l['context_type'].$l['brand_id'].'|'.$l['category_id'].'|'.mb_strtolower($l['description'])] ??= $l;
    return array_slice(array_values($o), 0, 6);
}
// ── Employee ─────────────────────────────────────────────────
if ($method === 'GET' && $action === 'config') {
    $p = wlPerson($user['id']);
    json_out(['perms'=>$perms, 'today'=>wlToday(), 'profile'=>$p ? ['job_role'=>$p['job_role'],'role_label'=>WL_ROLES[$p['job_role']]['label'] ?? $p['job_role'],'team'=>$p['team'],'pod'=>$p['pod']] : null,
        'clients'=>wlMyClients($user), 'new_business'=>$p && in_array($p['job_role'], WL_NEW_BUSINESS_ROLES, true), 'categories'=>$p ? wlCategories($p['job_role']) : []]);
}
if ($method === 'GET' && $action === 'day') {
    $d = wlDate($_GET['date'] ?? ''); $uid = ($_GET['user_id'] ?? '') ?: $user['id'];
    wlNeed(in_array($uid, wlVisibleIds($user), true));
    $p = wlPerson($uid); if (!$p) json_err('No work profile', 404);
    $day = dbGet('SELECT * FROM wl_days WHERE user_id=? AND work_date=?', [$uid, $d]);
    $e = wlExpected($p, $d, wlOff($d, $d));
    json_out(['date'=>$d, 'user_id'=>$uid, 'name'=>dbGet('SELECT name FROM users WHERE id=?', [$uid])['name'] ?? '', 'day'=>$day, 'state'=>$day['state'] ?? 'draft', 'expected'=>$e && $day ? ((int)$day['expected_minutes'] ?: $e) : $e,
        'pending'=>$uid === $user['id'] ? wlPending($p) : [], 'recent'=>$uid === $user['id'] && wlEditable($day, $d) ? wlRecent($uid, $d) : [],
        'editable'=>$uid === $user['id'] && wlEditable($day, $d), 'can_review'=>wlCanReview($user, $uid),
        'on_leave'=>(bool)dbGet('SELECT id FROM wl_calendar WHERE off_date=? AND user_id=?', [$d, $uid]),
        'logs'=>$day ? dbAll('SELECT * FROM wl_logs WHERE day_id=? AND deleted_at IS NULL ORDER BY created_at', [$day['id']]) : [],
        'events'=>$day ? dbAll('SELECT actor_name,action,reason,created_at FROM wl_reviews WHERE day_id=? ORDER BY id DESC', [$day['id']]) : []]);
}
if ($method === 'GET' && $action === 'range') {
    [$f, $t] = wlRange(); $uid = ($_GET['user_id'] ?? '') ?: $user['id'];
    wlNeed(in_array($uid, wlVisibleIds($user), true));
    $p = wlPeople([$uid]); if (!$p) json_err('No work profile', 404);
    $off = wlOff($f, $t); $m = [];
    foreach (dbAll('SELECT d.work_date,d.state,COALESCE(SUM(COALESCE(l.approved_minutes,l.minutes)),0) minutes,COUNT(l.id) entries FROM wl_days d LEFT JOIN wl_logs l ON l.day_id=d.id AND l.deleted_at IS NULL WHERE d.user_id=? AND d.work_date BETWEEN ? AND ? GROUP BY d.id,d.work_date,d.state', [$uid,$f,$t]) as $r) $m[$r['work_date']] = $r;
    $days = []; foreach (wlDays($f, $t) as $d) $days[] = ['date'=>$d,'expected'=>wlExpected($p[0], $d, $off),'minutes'=>(int)($m[$d]['minutes'] ?? 0),'entries'=>(int)($m[$d]['entries'] ?? 0),'state'=>$m[$d]['state'] ?? null];
    json_out(['days'=>$days, 'stats'=>wlStats($p, $f, $t)[$uid]]);
}
if ($action === 'log' && in_array($method, ['POST','PUT','DELETE'], true)) {
    $p = wlPerson($user['id']); if (!$p) json_err('Ask an admin to set up your work profile first', 403);
    if ($method === 'POST') {
        $d = wlDate(bodyGet('date')); if ($d > wlToday()) json_err('You cannot log work for a future date', 422);
        $e = wlEntry($user, $p); $key = substr((string)bodyGet('client_key', ''), 0, 64) ?: null;
        json_out(wlTx(function () use ($p, $d, $e, $key, $user) {
            $day = wlLockDay($p, $d);
            if ($key && ($x = dbGet('SELECT id FROM wl_logs WHERE user_id=? AND client_key=?', [$user['id'], $key]))) return ['ok'=>true,'id'=>$x['id']];
            if (!wlEditable($day, $d)) json_err('This day is locked. Ask your reviewer to reopen it', 409);
            wlCheckTotal($day['id'], $e['minutes']);
            $row = ['id'=>uuid4(),'day_id'=>$day['id'],'user_id'=>$user['id'],'work_date'=>$d] + $e + ['job_role'=>$p['job_role'],'team'=>$p['team'],'pod'=>$p['pod'],'client_key'=>$key,'created_at'=>wlNow(),'updated_at'=>wlNow()];
            dbRun('INSERT INTO wl_logs ('.implode(',', array_keys($row)).') VALUES ('.wlIn($row).')', array_values($row));
            return ['ok'=>true,'id'=>$row['id']];
        }));
    }
    $e = $method === 'PUT' ? wlEntry($user, $p, dbGet("SELECT brand_id,brand_name FROM wl_logs WHERE id=? AND user_id=? AND context_type='client'", [$id, $user['id']]) ?: null) : null;
    json_out(wlTx(function () use ($id, $e, $user) {
        $l = dbGet('SELECT * FROM wl_logs WHERE id=? AND user_id=? AND deleted_at IS NULL FOR UPDATE', [$id, $user['id']]);
        if (!$l) json_err('Entry not found', 404);
        $day = dbGet('SELECT * FROM wl_days WHERE id=? FOR UPDATE', [$l['day_id']]);
        if (!wlEditable($day, $l['work_date'])) json_err('This day is locked. Ask your reviewer to reopen it', 409);
        if ((int)($e ? bodyGet('version') : ($_GET['version'] ?? 0)) !== (int)$l['version']) json_err('This entry changed in another window. Reload and try again', 409);
        if ($e) {
            wlCheckTotal($day['id'], $e['minutes'], $id);
            dbRun('UPDATE wl_logs SET '.implode('=?,', array_keys($e)).'=?,version=version+1,updated_at=? WHERE id=?', [...array_values($e), wlNow(), $id]);
            auditLog($user['id'], $user['name'], 'WORKLOG_EDIT', json_encode(['id'=>$id,'before'=>array_intersect_key($l, $e),'after'=>$e], JSON_UNESCAPED_UNICODE));
        } else {
            dbRun('UPDATE wl_logs SET deleted_at=? WHERE id=?', [wlNow(), $id]);
            auditLog($user['id'], $user['name'], 'WORKLOG_DELETE', $l['work_date'].' '.$l['brand_name'].' '.$l['description']);
        }
        return ['ok'=>true];
    }));
}
if ($method === 'POST' && $action === 'submit') {
    $p = wlPerson($user['id']); if (!$p) json_err('No work profile', 403);
    $d = wlDate(bodyGet('date')); if ($d > wlToday()) json_err('You cannot submit a future date', 422);
    json_out(wlTx(function () use ($p, $d, $user) {
        $day = wlLockDay($p, $d);
        if (in_array($day['state'], ['submitted','reviewed'])) return ['ok'=>true,'state'=>$day['state']];
        if (!wlEditable($day, $d)) json_err('This day is locked. Ask your reviewer to reopen it', 409);
        if (!dbGet('SELECT id FROM wl_logs WHERE day_id=? AND deleted_at IS NULL LIMIT 1', [$day['id']])) json_err('Add at least one entry before submitting', 422);
        dbRun("UPDATE wl_days SET state='submitted',submitted_at=? WHERE id=?", [wlNow(), $day['id']]);
        wlEvent($day, $user, 'submit', '', 'submitted');
        return ['ok'=>true,'state'=>'submitted'];
    }));
}

// ── Reviewer ─────────────────────────────────────────────────
/** The lead checks every entry: was the work accepted, was it on time, and how much of the time is approved. */
function wlApproveEntries(array $day, array $items): void {
    $total = 0;
    foreach (dbAll('SELECT * FROM wl_logs WHERE day_id=? AND deleted_at IS NULL FOR UPDATE', [$day['id']]) as $l) {
        $x = $items[$l['id']] ?? null; $what = '"'.mb_substr($l['description'], 0, 40).'"';
        if (!$x) json_err("Check $what before approving the day", 422);
        $v = (string)($x['verdict'] ?? '');
        if (!in_array($v, ['accepted','changes','rejected'], true) && !($v === '' && $l['status'] !== 'completed')) json_err("Choose a result for $what", 422);
        $ot = $x['on_time'] ?? null; $ot = $ot === null || $ot === '' ? null : ((int)$ot ? 1 : 0);
        $m = filter_var($x['approved_minutes'] ?? null, FILTER_VALIDATE_INT); if ($m === false || $m < 0 || $m > 1440) json_err("Enter the approved time for $what", 422);
        $note = mb_substr(trim((string)($x['note'] ?? '')), 0, 300);
        if ($note === '' && (in_array($v, ['changes','rejected'], true) || $m !== (int)$l['minutes'])) json_err("Add a note for $what, so the person knows why", 422);
        // The lead can correct the kind of work, and says why something was redone.
        $k = (string)($x['kind'] ?? $l['kind']); $own = ['redo_client'=>0,'redo_own'=>1][$k] ?? null; if ($own !== null) $k = 'redo';
        if (!in_array($k, ['new','variation','redo'], true)) json_err("Choose the type of work for $what", 422);
        if ($k === 'redo' && $own === null) json_err("Choose why $what was redone", 422);
        $total += $m;
        dbRun('UPDATE wl_logs SET verdict=?,on_time=?,approved_minutes=?,review_note=?,kind=?,is_rework=?,redo_own=? WHERE id=?', [$v, $ot, $m, $note, $k, $k === 'redo' ? 1 : 0, $own, $l['id']]);
    }
    if ($total > 1440) json_err('A day cannot have more than 24 hours approved', 422);
}
if ($method === 'POST' && $action === 'review') {
    $act = bodyGet('do', ''); $reason = mb_substr(trim((string)bodyGet('reason', '')), 0, 500);
    $uid = (string)bodyGet('user_id', ''); $d = wlDate(bodyGet('date'));
    if (!wlCanReview($user, $uid)) json_err('You are not this person\'s reviewer', 403);
    if ($act === 'leave' || $act === 'unleave') {
        if (!wlPerson($uid)) json_err('No work profile', 404);
        if ($act === 'leave') dbRun('INSERT INTO wl_calendar (id,off_date,user_id,label) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE label=VALUES(label)', [uuid4(), $d, $uid, $reason !== '' ? mb_substr($reason, 0, 120) : 'Leave']);
        else dbRun('DELETE FROM wl_calendar WHERE off_date=? AND user_id=?', [$d, $uid]);
        auditLog($user['id'], $user['name'], 'WORKLOG_'.strtoupper($act), "$uid $d $reason");
        json_out(['ok'=>true]);
    }
    if (!in_array($act, ['review','return','reopen'], true)) json_err('Unknown action', 422);
    $items = array_column(array_filter((array)bodyGet('items', []), 'is_array'), null, 'id');
    if ($act !== 'review' && $reason === '') json_err('Give a reason', 422);
    if ($d > wlToday()) json_err('That date is in the future', 422);
    $p = wlPerson($uid); if (!$p) json_err('No work profile', 404);
    json_out(wlTx(function () use ($p, $d, $act, $reason, $user, $items) {
        $day = wlLockDay($p, $d);
        // reopen also unlocks a missed day whose edit window has passed
        $ok = ['review'=>['submitted'],'return'=>['submitted'],'reopen'=>['reviewed','submitted','draft']][$act];
        if (!in_array($day['state'], $ok)) json_err('This day is already '.$day['state'], 409);
        $new = $act === 'review' ? 'reviewed' : 'returned';
        if ($act === 'review') wlApproveEntries($day, $items);
        else dbRun("UPDATE wl_logs SET verdict='',on_time=NULL,approved_minutes=NULL,review_note='',redo_own=NULL WHERE day_id=?", [$day['id']]);
        dbRun('UPDATE wl_days SET state=?,reviewed_at=?,reviewed_by=? WHERE id=?', [$new, $act === 'review' ? wlNow() : null, $act === 'review' ? $user['id'] : null, $day['id']]);
        wlEvent($day, $user, $act, $reason, $new);
        auditLog($user['id'], $user['name'], 'WORKLOG_'.strtoupper($act), $p['user_id']." $d $reason");
        return ['ok'=>true,'state'=>$new];
    }));
}
if ($method === 'GET' && $action === 'team') {
    wlNeed($perms['team']); [$f, $t] = wlRange();
    $people = array_values(array_filter(wlPeople(wlVisibleIds($user)), fn($p) => $p['active'] && $p['user_id'] !== $user['id']));
    $st = wlStats($people, $f, $t); $ids = array_column($people, 'user_id'); $in = wlIn($ids);
    $rows = array_map(fn($p) => ['user_id'=>$p['user_id'],'name'=>$p['name'],'job_role'=>$p['job_role'],'role_label'=>WL_ROLES[$p['job_role']]['label'] ?? $p['job_role'],'team'=>$p['team'],'pod'=>$p['pod'],'can_review'=>wlCanReview($user, $p['user_id'])] + $st[$p['user_id']], $people);
    $queue = $ids ? dbAll("SELECT d.user_id,d.work_date,d.expected_minutes,d.submitted_at,u.name,COALESCE(SUM(l.minutes),0) minutes,COUNT(l.id) entries,COALESCE(SUM(l.status='blocked'),0) blocked FROM wl_days d JOIN users u ON u.id=d.user_id LEFT JOIN wl_logs l ON l.day_id=d.id AND l.deleted_at IS NULL WHERE d.state='submitted' AND d.user_id IN ($in) GROUP BY d.id,d.user_id,d.work_date,d.expected_minutes,d.submitted_at,u.name ORDER BY d.work_date LIMIT 300", $ids) : [];
    // Your own people first. Days waiting more than 2 days, or with no active lead, move up to whoever is above.
    $byId = array_column($people, null, 'user_id'); $me = wlPerson($user['id']); $late = gmdate('Y-m-d H:i:s', time() - 2 * 86400);
    $active = array_flip(array_column(dbAll('SELECT id FROM users WHERE active=1'), 'id'));
    foreach ($queue as &$q) {
        $p = $byId[$q['user_id']]; $own = in_array($user['id'], [$p['reviewer_id'], $p['fallback_reviewer_id']], true) || wlInPodOf($me, $p);
        $q['show'] = wlCanReview($user, $q['user_id']) && ($own || $q['submitted_at'] < $late || !isset($active[$p['reviewer_id'] ?? '']));
        $q['escalated'] = !$own; unset($q['submitted_at']);
    } unset($q);
    $queue = array_values(array_filter($queue, fn($q) => $q['show']));
    $blocked = $ids ? dbAll("SELECT l.user_id,u.name,l.work_date,l.brand_name,l.category_name,l.description FROM wl_logs l JOIN users u ON u.id=l.user_id WHERE l.status='blocked' AND l.deleted_at IS NULL AND l.work_date BETWEEN ? AND ? AND l.user_id IN ($in) ORDER BY l.work_date DESC LIMIT 100", array_merge([$f,$t], $ids)) : [];
    json_out(['rows'=>$rows,'queue'=>$queue,'blocked'=>$blocked,'detected'=>wlDetectedList($f, $t)]);
}
if ($method === 'GET' && $action === 'clients') {
    wlNeed($perms['clients']); [$f, $t] = wlRange();
    $final = ($_GET['include'] ?? 'final') !== 'all';
    // Everyone's time on the clients you run, helpers from other teams included; internal work only for people you can see.
    $ids = array_column(dbAll('SELECT user_id FROM wl_people'), 'user_id'); $see = array_flip(wlVisibleIds($user)); $rates = $perms['cost'] ? wlRates() : [];
    $logs = $ids ? dbAll('SELECT l.*,u.name user_name FROM wl_logs l JOIN wl_days d ON d.id=l.day_id JOIN users u ON u.id=l.user_id WHERE l.deleted_at IS NULL AND l.work_date BETWEEN ? AND ? AND l.user_id IN ('.wlIn($ids).')'.($final ? " AND d.state IN ('submitted','reviewed')" : ''), array_merge([$f,$t], $ids)) : [];
    $meta = []; foreach (dbAll("SELECT b.id,b.slug,c.service_line,c.pod,c.retainer FROM brands b LEFT JOIN wl_clients c ON c.brand_id=b.id") as $b) $meta[$b['id']] = $b;
    $months = (function () use ($f, $t) { $m = 0.0; foreach (wlDays($f, $t) as $d) $m += 1 / (int)date('t', strtotime($d)); return $m; })();
    $out = [];
    foreach ($logs as $l) {
        $b = $l['brand_id'] ? ($meta[$l['brand_id']] ?? null) : null;
        if ($l['brand_id'] && !($b ? canAccessBrand($user, $b['slug']) : $user['role'] === 'superadmin')) continue;
        if (!$l['brand_id'] && !isset($see[$l['user_id']])) continue;
        $k = $l['brand_id'] ?: $l['context_type'];
        if (!isset($out[$k])) {
            $out[$k] = ['key'=>$k,'name'=>$l['brand_name'],'client'=>(bool)$l['brand_id'],'service_line'=>$b['service_line'] ?? ($b ? 'ecommerce' : ''),'pod'=>$b['pod'] ?? '','minutes'=>0,'rework'=>0,'redo_own'=>0,'variation'=>0,'people'=>[],'roles'=>[],'categories'=>[],'output'=>[],'weeks'=>[]];
            if ($perms['cost']) $out[$k] += ['cost'=>0.0,'uncosted'=>0,'retainer'=>isset($b['retainer']) ? round((float)$b['retainer'] * $months, 2) : null];
        }
        $o = &$out[$k]; $m = (int)($l['approved_minutes'] ?? $l['minutes']); $o['minutes'] += $m; if ($l['kind'] === 'redo') { $o['rework'] += $m; if ((int)$l['redo_own'] === 1) $o['redo_own'] += $m; } if ($l['kind'] === 'variation') $o['variation'] += $m;
        $rl = WL_ROLES[$l['job_role']]['label'] ?? $l['job_role'];
        foreach (['people'=>$l['user_name'],'roles'=>$rl,'categories'=>$l['category_name']] as $g => $n) $o[$g][$n] = ($o[$g][$n] ?? 0) + $m;
        $wk = date('Y-m-d', strtotime($l['work_date'].' -'.((int)date('N', strtotime($l['work_date'])) - 1).' days')); $o['weeks'][$wk] = ($o['weeks'][$wk] ?? 0) + $m;
        if ($l['unit_id'] && $l['verdict'] !== 'rejected') { $n = $l['category_name'].' · '.$l['unit_label'].(['variation'=>' (variations)','redo'=>' (redone)'][$l['kind']] ?? ''); $o['output'][$n] = ($o['output'][$n] ?? 0) + (int)$l['qty']; }
        if ($perms['cost']) { $r = wlRateOn($rates, $l['user_id'], $l['work_date']); if ($r === null) $o['uncosted'] += $m; else $o['cost'] += $m / 60 * $r; }
        unset($o);
    }
    usort($out, fn($a, $b) => [$b['client'], $b['minutes']] <=> [$a['client'], $a['minutes']]);
    foreach ($out as &$o) { foreach (['people','roles','categories','output'] as $g) { arsort($o[$g]); $o[$g] = (object)$o[$g]; } ksort($o['weeks']); $o['weeks'] = (object)$o['weeks']; if (isset($o['cost'])) $o['cost'] = round($o['cost'], 2); }
    // Brands this person can switch on and off.
    $sw = $perms['brands'] ? array_values(array_filter(dbAll('SELECT b.id,b.slug,b.name,COALESCE(c.active,1) active,c.inactive_at,c.inactive_by FROM brands b LEFT JOIN wl_clients c ON c.brand_id=b.id ORDER BY b.name'), fn($b) => wlCanSwitch($user, $b['slug']))) : null;
    json_out(['rows'=>$out,'cost'=>$perms['cost'],'final_only'=>$final,'brands'=>$sw]);
}
// A brand that left: nobody can log work for it and it leaves the tools. Everything saved stays.
if ($method === 'PUT' && $action === 'brand' && $id) {
    wlNeed($perms['brands']);
    $b = dbGet('SELECT slug,name FROM brands WHERE id=?', [$id]); if (!$b) json_err('Not found', 404);
    wlNeed(wlCanSwitch($user, $b['slug']));
    if (!is_bool(bodyGet('active'))) json_err('Choose active or inactive', 422);
    wlSetActive($id, $b, bodyGet('active'), $user);
    json_out(['ok'=>true]);
}

// ── Performance: targets, evaluations and the approval chain ──
require __DIR__ . '/worklog_eval.php';

// ── Setup (superadmin) ───────────────────────────────────────
wlNeed($perms['setup']);

/** Give everyone in a pod access to exactly that pod's clients, keeping any other client they were given. */
function wlSyncPod(array $slugsLeaving, string $oldPod, array $slugsJoining, string $newPod): void {
    foreach (dbAll("SELECT u.id,u.brands,p.pod FROM wl_people p JOIN users u ON u.id=p.user_id WHERE p.pod<>'' AND u.brands<>'*'") as $x) {
        $b = json_decode($x['brands'], true) ?: []; $n = $b;
        if ($oldPod !== '' && $x['pod'] === $oldPod) $n = array_diff($n, $slugsLeaving);
        if ($newPod !== '' && $x['pod'] === $newPod) $n = array_merge($n, $slugsJoining);
        $n = array_values(array_unique($n)); if ($n !== $b) dbRun('UPDATE users SET brands=? WHERE id=?', [json_encode($n), $x['id']]);
    }
}
function wlDefaultReviewer(array $p): ?string {
    $find = fn($role, $pod = null) => dbGet('SELECT p.user_id FROM wl_people p JOIN users u ON u.id=p.user_id WHERE u.active=1 AND p.job_role=? AND p.user_id<>?'.($pod === null ? '' : ' AND p.pod=?').' LIMIT 1', array_merge([$role, $p['user_id']], $pod === null ? [] : [$pod]))['user_id'] ?? null;
    if (in_array($p['job_role'], ['founder','growth_head','sales'])) return $find('founder');
    if ($p['pod'] !== '' && $p['job_role'] !== 'executionist' && ($r = $find('executionist', $p['pod']))) return $r;
    return $find('growth_head');
}
require __DIR__.'/worklog_admin.php';
if ($method === 'GET' && $action === 'setup') {
    $rates = []; foreach (wlRates() as $u => $r) $rates[$u] = end($r);
    $people = dbAll('SELECT u.id user_id,u.name,u.email,u.role,u.active,u.pages,u.brands,u.must_change_pw,p.job_role,p.team,p.pod,p.reviewer_id,p.fallback_reviewer_id,p.daily_minutes,p.start_date,p.cost_access FROM users u LEFT JOIN wl_people p ON p.user_id=u.id ORDER BY u.active DESC,p.team,p.pod,u.name');
    foreach ($people as &$p) { $p['pages'] = json_decode($p['pages'], true) ?: []; $p['brands'] = $p['brands'] === '*' ? '*' : (json_decode($p['brands'], true) ?: []); $p['rate'] = $rates[$p['user_id']] ?? null; }
    json_out(['people'=>$people,'duplicates'=>wlDuplicates(),'roles'=>WL_ROLES,'pages'=>WL_PAGES,'service_lines'=>WL_SERVICE_LINES,
        'clients'=>dbAll("SELECT b.id,b.slug,b.name,COALESCE(c.service_line,'ecommerce') service_line,COALESCE(c.pod,'') pod,COALESCE(c.worklog_only,0) worklog_only,COALESCE(c.active,1) active,c.retainer FROM brands b LEFT JOIN wl_clients c ON c.brand_id=b.id ORDER BY b.name"),
        'calendar'=>dbAll('SELECT c.*,u.name FROM wl_calendar c LEFT JOIN users u ON u.id=c.user_id ORDER BY off_date DESC LIMIT 400'),'categories'=>wlCategories(null),'detected'=>array_reverse(wlDetectedList(date('Y-m-d', strtotime(wlToday().' -90 days')), wlToday())),
        'archived'=>dbAll('SELECT id,job_role,name FROM wl_categories WHERE active=0'),'settings'=>['workdays'=>getSetting('wl_workdays'),'edit_days'=>getSetting('wl_edit_days')]]);
}
// Create or update many people at once. New logins get a one-time password, returned only in this response.
/** Check people to add; returns them ready to save, or stops with every problem listed. */
function wlCleanPeople(array $rows): array {
    $clean = []; $errs = []; $seen = [];
    $bySlug = []; $byName = []; foreach (dbAll('SELECT slug,name FROM brands') as $b) { $bySlug[$b['slug']] = $b['slug']; $byName[mb_strtolower($b['name'])] = $b['slug']; }
    foreach ($rows as $i => $r) {
        $n = $i + 1; $name = trim((string)($r['name'] ?? '')); $email = strtolower(trim((string)($r['email'] ?? ''))); $role = (string)($r['job_role'] ?? '');
        if (!isset(WL_ROLES[$role])) foreach (WL_ROLES as $k => $x) if (strcasecmp($x['label'], trim($role)) === 0) $role = $k;
        if ($name === '') $errs[] = "Row $n: name is missing";
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errs[] = "Row $n: invalid email";
        elseif (isset($seen[$email])) $errs[] = "Row $n: $email is listed twice";
        $seen[$email] = 1;
        if (!isset(WL_ROLES[$role])) { $errs[] = "Row $n: unknown role \"$role\""; continue; }
        $pod = trim((string)($r['pod'] ?? '')); $br = trim((string)($r['brands'] ?? '')); $brands = [];
        if ($br === '*' || strcasecmp($br, 'all') === 0) $brands = '*';
        elseif ($br !== '') foreach (preg_split('/\s*[;|]\s*/', $br, -1, PREG_SPLIT_NO_EMPTY) as $x) { $s = $bySlug[strtolower($x)] ?? $byName[mb_strtolower($x)] ?? null; if ($s) $brands[] = $s; else $errs[] = "Row $n: client \"$x\" is not in the app yet"; }
        elseif (in_array($role, ['founder','growth_head'])) $brands = '*';
        if (is_array($brands) && $pod !== '') $brands = array_values(array_unique(array_merge($brands, array_column(dbAll('SELECT b.slug FROM wl_clients c JOIN brands b ON b.id=c.brand_id WHERE c.pod=?', [$pod]), 'slug'))));
        $clean[] = compact('name','email','role','pod','brands');
    }
    if ($errs) json_err(implode("\n", array_slice($errs, 0, 12)), 422);
    if (!$clean) json_err('Add at least one person', 422);
    return $clean;
}
/** Create or update logins with their role's access. Run inside wlTx. A 'hash' is the password the person chose when asking for access. */
function wlMakePeople(array $clean): array {
        $made = []; $ids = [];
        foreach ($clean as $c) {
            $def = WL_ROLES[$c['role']]; $u = dbGet('SELECT id,role FROM users WHERE email=?', [$c['email']]); $bj = $c['brands'] === '*' ? '*' : json_encode($c['brands']);
            if ($u) {
                $uid = $u['id'];   // an existing superadmin is never downgraded by an import
                if ($u['role'] !== 'superadmin') dbRun('UPDATE users SET name=?,role=?,pages=?,brands=?,active=1 WHERE id=?', [$c['name'], $def['app'], json_encode($def['pages']), $bj, $uid]);
            } else {
                $uid = uuid4(); $own = $c['hash'] ?? ''; $pw = $own ? '' : wlTempPassword();
                dbRun('INSERT INTO users (id,name,email,password,role,pages,brands,must_change_pw) VALUES (?,?,?,?,?,?,?,?)', [$uid, $c['name'], $c['email'], $own ?: password_hash($pw, PASSWORD_BCRYPT), $def['app'], json_encode($def['pages']), $bj, $own ? 0 : 1]);
                $made[] = ['name'=>$c['name'],'email'=>$c['email'],'password'=>$pw];
            }
            dbRun('INSERT INTO wl_people (user_id,job_role,team,pod,start_date) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE job_role=VALUES(job_role),team=VALUES(team),pod=VALUES(pod)', [$uid, $c['role'], $def['team'], $c['pod'], wlToday()]);
            $ids[] = $uid;
        }
        foreach (dbAll('SELECT * FROM wl_people WHERE reviewer_id IS NULL OR user_id IN ('.wlIn($ids).')', $ids) as $p) dbRun('UPDATE wl_people SET reviewer_id=? WHERE user_id=?', [wlDefaultReviewer($p), $p['user_id']]);
        return $made;
}
if ($method === 'POST' && $action === 'people') {
    $clean = wlCleanPeople(array_slice((array)bodyGet('rows', []), 0, 200)); $made = wlTx(fn() => wlMakePeople($clean));
    auditLog($user['id'], $user['name'], 'WORKLOG_IMPORT_PEOPLE', count($clean).' people, '.count($made).' new logins');
    json_out(['ok'=>true,'created'=>$made,'updated'=>count($clean) - count($made)]);
}
if ($method === 'PUT' && $action === 'people' && $id) {
    $u = dbGet('SELECT id FROM users WHERE id=?', [$id]); if (!$u) json_err('Not found', 404);
    $role = (string)bodyGet('job_role', ''); if (!isset(WL_ROLES[$role])) json_err('Choose a role', 422);
    $rev = bodyGet('reviewer_id') ?: null; $fb = bodyGet('fallback_reviewer_id') ?: null;
    if ($rev === $id || $fb === $id) json_err('A person cannot review themselves', 422);
    foreach ([$rev, $fb] as $x) if ($x && !dbGet('SELECT id FROM users WHERE id=? AND active=1', [$x])) json_err('Reviewer not found', 422);
    $min = filter_var(bodyGet('daily_minutes', 480), FILTER_VALIDATE_INT); if ($min === false || $min < 30 || $min > 1440) json_err('Daily time must be between 30 minutes and 24 hours', 422);
    $was = wlPerson($id);
    dbRun('INSERT INTO wl_people (user_id,job_role,team,pod,reviewer_id,fallback_reviewer_id,daily_minutes,start_date,cost_access) VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE job_role=VALUES(job_role),team=VALUES(team),pod=VALUES(pod),reviewer_id=VALUES(reviewer_id),fallback_reviewer_id=VALUES(fallback_reviewer_id),daily_minutes=VALUES(daily_minutes),start_date=VALUES(start_date),cost_access=VALUES(cost_access)',
        [$id, $role, WL_ROLES[$role]['team'], trim((string)bodyGet('pod', '')), $rev, $fb, $min, bodyGet('start_date') ? wlDate(bodyGet('start_date')) : wlToday(), bodyGet('cost_access') ? 1 : 0]);
    // Moving to another pod swaps the pod's clients and, unless a new reviewer was picked, the reviewer.
    $new = wlPerson($id);
    if ($new['pod'] !== ($was['pod'] ?? '')) {
        $cur = dbGet('SELECT brands FROM users WHERE id=?', [$id])['brands'];
        $podSlugs = fn($pod) => $pod === '' ? [] : array_column(dbAll('SELECT b.slug FROM wl_clients c JOIN brands b ON b.id=c.brand_id WHERE c.pod=?', [$pod]), 'slug');
        if ($cur !== '*') dbRun('UPDATE users SET brands=? WHERE id=?', [json_encode(array_values(array_unique(array_merge(array_diff(json_decode($cur, true) ?: [], $podSlugs($was['pod'] ?? '')), $podSlugs($new['pod']))))), $id]);
    }
    if ((!$was && !$rev) || ($was && $new['pod'] !== $was['pod'] && $rev === $was['reviewer_id'])) dbRun('UPDATE wl_people SET reviewer_id=? WHERE user_id=?', [wlDefaultReviewer($new), $id]);
    auditLog($user['id'], $user['name'], 'WORKLOG_PERSON', $id.' '.json_encode(array_diff_key(body(), ['password'=>1])));
    json_out(['ok'=>true]);
}
if ($method === 'POST' && $action === 'cost') {
    $uid = (string)bodyGet('user_id', ''); if (!wlPerson($uid)) json_err('Not found', 404);
    $c = filter_var(bodyGet('hourly_cost'), FILTER_VALIDATE_FLOAT); if ($c === false || $c <= 0 || $c > 1000000) json_err('Enter an hourly cost above 0', 422);
    dbRun('INSERT INTO wl_costs (id,user_id,effective_from,hourly_cost) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE hourly_cost=VALUES(hourly_cost)', [uuid4(), $uid, wlDate(bodyGet('effective_from')), round($c, 2)]);
    auditLog($user['id'], $user['name'], 'WORKLOG_COST', $uid.' from '.bodyGet('effective_from'));   // the amount stays out of the general log
    json_out(['ok'=>true]);
}
if ($action === 'client' && in_array($method, ['POST','PUT'], true)) {
    $line = (string)bodyGet('service_line', 'ecommerce'); if (!isset(WL_SERVICE_LINES[$line])) json_err('Choose a service', 422);
    $pod = trim((string)bodyGet('pod', '')); $ret = bodyGet('retainer');
    if ($ret === '' || $ret === null) $ret = null; else { $ret = filter_var($ret, FILTER_VALIDATE_FLOAT); if ($ret === false || $ret < 0) json_err('Retainer must be 0 or more', 422); }
    if ($method === 'POST') {
        $name = trim((string)bodyGet('name', '')); $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        if ($slug === '') json_err('Client name required', 422);
        if (brandNameTaken($name, $slug)) json_err('A client with this name already exists', 409);
        $id = uuid4(); dbRun("INSERT INTO brands (id,slug,name,industry,platform,memory_json) VALUES (?,?,?,'','','{}')", [$id, $slug, $name]);
    }
    $b = dbGet('SELECT slug FROM brands WHERE id=?', [$id]); if (!$b) json_err('Not found', 404);
    $old = dbGet('SELECT pod FROM wl_clients WHERE brand_id=?', [$id])['pod'] ?? '';
    wlSetActive($id, dbGet('SELECT slug,name FROM brands WHERE id=?', [$id]), (bool)bodyGet('active', 1), $user);
    dbRun('INSERT INTO wl_clients (brand_id,service_line,pod,worklog_only,active,retainer) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE service_line=VALUES(service_line),pod=VALUES(pod),worklog_only=VALUES(worklog_only),active=VALUES(active),retainer=VALUES(retainer)',
        [$id, $line, $pod, bodyGet('worklog_only') ? 1 : 0, bodyGet('active', 1) ? 1 : 0, $ret]);
    if ($old !== $pod) wlSyncPod([$b['slug']], $old, [$b['slug']], $pod);
    auditLog($user['id'], $user['name'], 'WORKLOG_CLIENT', $b['slug']);
    json_out(['ok'=>true,'id'=>$id]);
}
if ($action === 'calendar' && $method === 'POST') {
    $f = wlDate(bodyGet('from')); $t = wlDate(bodyGet('to') ?: $f); $uid = (string)bodyGet('user_id', '');
    if ($t < $f || count(wlDays($f, $t)) > 60) json_err('Choose a range of up to 60 days', 422);
    if ($uid !== '' && $uid !== '*work' && !wlPerson($uid)) json_err('Not found', 404);
    foreach (wlDays($f, $t) as $d) dbRun('INSERT INTO wl_calendar (id,off_date,user_id,label) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE label=VALUES(label)', [uuid4(), $d, $uid, mb_substr(trim((string)bodyGet('label', '')), 0, 120)]);
    json_out(['ok'=>true]);
}
if ($action === 'calendar' && $method === 'DELETE' && $id) { dbRun('DELETE FROM wl_calendar WHERE id=?', [$id]); json_out(['ok'=>true]); }
if ($action === 'category' && $method === 'POST') {
    $role = (string)bodyGet('job_role', ''); if ($role !== '*' && !isset(WL_ROLES[$role])) json_err('Choose a role', 422);
    $name = trim((string)bodyGet('name', '')); if (mb_strlen($name) < 2 || mb_strlen($name) > 80) json_err('Category name required', 422);
    $units = array_values(array_filter(array_map('trim', explode(',', (string)bodyGet('units', '')))));
    $cid = ($role === '*' ? 'shared' : $role).'-'.wlSlug($name);
    if (strlen($cid) > 100) json_err('Name is too long', 422);
    foreach ($units as $x) if (wlSlug($x) === '' || strlen(wlSlug($x)) > 60) json_err('Check the unit names', 422);
    dbRun('INSERT INTO wl_categories (id,job_role,name,time_only,is_rework,sort_order) VALUES (?,?,?,?,0,50) ON DUPLICATE KEY UPDATE name=VALUES(name),time_only=VALUES(time_only),is_rework=0,active=1', [$cid, $role, $name, $units ? 0 : 1]);
    dbRun('DELETE FROM wl_category_units WHERE category_id=?', [$cid]);
    foreach ($units as $i => $x) { dbRun('INSERT IGNORE INTO wl_units (id,label) VALUES (?,?)', [wlSlug($x), $x]); dbRun('INSERT IGNORE INTO wl_category_units (category_id,unit_id,sort_order) VALUES (?,?,?)', [$cid, wlSlug($x), $i]); }
    json_out(['ok'=>true]);
}
if ($action === 'category' && $method === 'PUT' && $id) { dbRun('UPDATE wl_categories SET active=? WHERE id=?', [bodyGet('active') ? 1 : 0, $id]); json_out(['ok'=>true]); }
if ($action === 'settings' && $method === 'POST') {
    $w = array_values(array_unique(array_filter(array_map('intval', (array)bodyGet('workdays', [])), fn($x) => $x >= 1 && $x <= 7))); sort($w);
    $e = filter_var(bodyGet('edit_days'), FILTER_VALIDATE_INT);
    if (!$w || $e === false || $e < 0 || $e > 31) json_err('Choose working days and an edit window of 0 to 31 days', 422);
    setSetting('wl_workdays', implode(',', $w), $user['name']); setSetting('wl_edit_days', (string)$e, $user['name']);
    json_out(['ok'=>true]);
}
json_err('Not found', 404);
