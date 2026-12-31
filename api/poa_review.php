<?php
// What a person approves before a plan is written: problems, languages, theme, special days, angles and creatives.
// Saved per brand and month in poa_data (part "review:2027-01"). Each approval keeps who, when, and what it was based on.

const POA_REVIEW = ['problems' => 'current problems', 'languages' => 'languages', 'theme' => 'monthly theme', 'days' => 'special days', 'channels' => 'channels and budget', 'angles' => 'angles', 'creatives' => 'creatives'];

// Days on the same date every year: month-day => [name, languages of the states that keep it (empty = everywhere)]
const POA_DAYS_FIXED = [
    '01-01' => ['New Year', []], '01-26' => ['Republic Day', []], '02-14' => ["Valentine's Day", []], '03-08' => ["Women's Day", []], '08-15' => ['Independence Day', []],
    '11-14' => ["Children's Day", []], '11-19' => ["International Men's Day", []], '12-25' => ['Christmas', []],
];
// Days that move each year, from published holiday lists. true = the lists disagree or the moon decides, so a person must check the date.
const POA_DAYS_MOVING = [
    '2027-01-14' => ['Makar Sankranti', ['Telugu', 'Kannada', 'Marathi', 'Gujarati', 'Hindi'], false], '2027-01-15' => ['Pongal', ['Tamil'], false],
    '2027-03-10' => ['Eid al-Fitr', [], true], '2027-03-22' => ['Holi', ['Hindi', 'Marathi', 'Gujarati', 'Punjabi', 'Bengali'], true], '2027-04-07' => ['Ugadi and Gudi Padwa', ['Telugu', 'Kannada', 'Marathi'], false],
    '2027-04-14' => ['Tamil New Year and Vishu', ['Tamil', 'Malayalam'], true], '2027-05-17' => ['Eid al-Adha', [], true], '2027-08-17' => ['Raksha Bandhan', ['Hindi', 'Marathi', 'Gujarati', 'Punjabi'], false],
    '2027-09-04' => ['Ganesh Chaturthi', ['Marathi', 'Tamil', 'Telugu', 'Kannada'], true], '2027-09-12' => ['Onam', ['Malayalam'], true], '2027-09-30' => ['Navratri begins', [], true],
    '2027-10-08' => ['Ayudha Puja', ['Tamil', 'Kannada', 'Malayalam'], true], '2027-10-09' => ['Dussehra', [], false], '2027-10-29' => ['Diwali', [], true],
];
/** Special days of one month: [name, date, languages, check] */
function poaCalendar(string $month): array {
    [$y, $m] = explode('-', $month); $o = [];
    foreach (POA_DAYS_FIXED as $d => [$n, $l]) if (str_starts_with($d, $m)) $o[] = ['name' => $n, 'date' => "$y-$d", 'languages' => $l, 'check' => false];
    foreach (POA_DAYS_MOVING as $d => [$n, $l, $c]) if (str_starts_with($d, $month)) $o[] = ['name' => $n, 'date' => $d, 'languages' => $l, 'check' => $c];
    foreach (['05' => ["Mother's Day", 'second sunday of'], '06' => ["Father's Day", 'third sunday of'], '11' => ['Black Friday', 'fourth thursday of']] as $k => [$n, $when])
        if ($m === $k) $o[] = ['name' => $n, 'date' => date('Y-m-d', strtotime("$when $month-01") + ($k === '11' ? 86400 : 0)), 'languages' => [], 'check' => false];
    usort($o, fn($a, $b) => $a['date'] <=> $b['date']);
    return $o;
}

// Channels that are planned in the Retention tab, so they never get a tab of their own.
const POA_RETAIN = '/whats\s?app|e-?mail|sms|rcs|telegram/i';
/** One tab for each approved paid channel, the biggest first, three at most: the plan has to stay easy to read. */
function poaChannelTabs(?array $review): array {
    $l = array_values(array_filter($review['channels'] ?? [], fn($c) => $c['budget'] > 0 && !preg_match(POA_RETAIN, $c['name']))); usort($l, fn($a, $b) => $b['budget'] <=> $a['budget']); $o = [];
    foreach (array_slice($l, 0, 3) as $c) {
        $k = 'ch_' . (preg_replace('/[^a-z0-9]+/', '', strtolower($c['name'])) ?: substr(md5($c['name']), 0, 6));
        $taken = in_array(strtolower($c['name']), ['overview', 'communication', 'creative', 'website', 'retention', 'competitors', 'ugc', 'influencer', 'lists'], true);
        $o[$k] = ['label' => $c['name'] . ($taken ? ' ads' : ''), 'channel' => $c['name'], 'total' => $c['budget'], 'cols' => ['campaign' => ['Campaign', 'text'], 'who' => ['Product and buyer', 'long'], 'budget' => ['Budget (₹)', 'number'], 'runs' => ['What runs', 'long'], 'goal' => ['Goal', 'long'], 'rule' => ['Stop or scale rule', 'long']]];
    }
    return $o;
}
/** Make budgets add up to the approved total: to the nearest 500, with what is left on the biggest row. */
function poaFitBudget(array $rows, float $total): array {
    $sum = array_sum(array_map(fn($r) => (float)$r['budget'], $rows)); if (!$rows || $sum <= 0 || $sum == $total) return $rows;
    foreach ($rows as &$r) $r['budget'] = (int)(round((float)$r['budget'] / $sum * $total / 500) * 500);
    unset($r); $big = array_search(max(array_column($rows, 'budget')), array_column($rows, 'budget'), true); $rows[$big]['budget'] += (int)round($total - array_sum(array_column($rows, 'budget')));
    return $rows;
}
/** What the money can carry: the return on last month's extra spend, the most an order may cost, and break-even from product costs. */
function poaMoney(string $brandId, string $month, array $saved, array $in, array $chosen): array {
    $o = ['ad_spend' => array_sum($in['budgets']['ads'])]; $a = poaBudgetMonth($brandId, $p = poaPrevMonth($month)); $b = poaBudgetMonth($brandId, poaPrevMonth($p));
    if ($a && $b && $b['spend'] >= 1000 && $a['spend'] >= $b['spend'] * 1.2 && $a['sales'] > $b['sales'])
        $o += ['extra_spend' => $a['spend'] - $b['spend'], 'extra_sales' => $a['sales'] - $b['sales'], 'extra_return' => round(($a['sales'] - $b['sales']) / ($a['spend'] - $b['spend']), 2)];
    $real = pdReality($saved, $in['targets']['revenue'], $o['ad_spend']); if ($real) $o['order_value'] = $real['aov'];
    if (isset($o['extra_return'], $o['order_value'])) $o['most_an_order_may_cost'] = (int)round($o['order_value'] / $o['extra_return'], -1);
    $no = array_values(array_filter($chosen, fn($c) => $c['cost'] <= 0 || $c['price'] <= $c['cost']));
    if ($no) $o['cost_missing'] = array_column($no, 'name');
    elseif ($chosen) { $w = fn($c) => $c['budget'] ?: 1; $o['break_even_return'] = round(array_sum(array_map(fn($c) => $w($c) * $c['price'], $chosen)) / array_sum(array_map(fn($c) => $w($c) * ($c['price'] - $c['cost']), $chosen)), 2); }
    return $o;
}

function poaReviewLoad(string $brandId, string $month): array {
    $r = dbGet('SELECT data_json FROM poa_data WHERE brand_id=? AND part=?', [$brandId, "review:$month"]);
    $d = json_decode($r['data_json'] ?? '', true) ?: [];
    return $d + ['problems' => [], 'languages' => [], 'theme' => ['name' => '', 'why' => ''], 'days' => [], 'channels' => [], 'angles' => [], 'creatives' => [], 'ok' => []];
}
function poaReviewStore(string $brandId, string $month, array $r): void {
    dbRun('INSERT INTO poa_data (brand_id,part,data_json,pulled_at,tried_at) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE data_json=VALUES(data_json),pulled_at=VALUES(pulled_at)',
        [$brandId, "review:$month", json_encode(array_intersect_key($r, POA_REVIEW + ['ok' => 1]), JSON_UNESCAPED_UNICODE), time(), time()]);
}

/** Keep only known fields of one part. $r is the whole review, because creatives follow the angles. */
function poaReviewClean(string $part, mixed $v, array $r, string $month): array {
    $v = is_array($v) ? $v : []; $o = [];
    if ($part === 'languages') return array_values(array_intersect(POA_LANGS, poaWords($v)));
    if ($part === 'theme') return ['name' => poaStr($v['name'] ?? '', 120), 'why' => poaStr($v['why'] ?? '', 500)];
    if ($part === 'creatives') {
        // Always six pieces for each angle, in the order the plan needs.
        foreach ($r['angles'] as $n => $a) foreach (POA_PIECES as $type) {
            $x = array_values(array_filter($v, fn($c) => is_array($c) && (int)($c['n'] ?? 0) === $n + 1 && strcasecmp(poaStr($c['type'] ?? ''), $type) === 0))[0] ?? [];
            $l = poaStr($x['language'] ?? '', 40);
            $o[] = ['n' => $n + 1, 'type' => $type, 'language' => in_array($l, $r['languages'], true) ? $l : ($r['languages'][0] ?? ''), 'idea' => poaStr($x['idea'] ?? '', 400)];
        }
        return $o;
    }
    $cal = array_column(poaCalendar($month), null, 'name'); $seen = [];
    foreach (array_slice($v, 0, ['angles' => 6, 'channels' => 5][$part] ?? 10) as $x) {
        if (!is_array($x)) continue;
        if ($part === 'problems') $x = ['title' => poaStr($x['title'] ?? '', 160), 'number' => poaStr($x['number'] ?? '', 400), 'fix' => poaStr($x['fix'] ?? '', 400)];
        elseif ($part === 'channels') $x = ['name' => trim(preg_replace('/[^\p{L}\p{N} &-]+/u', ' ', poaStr($x['name'] ?? '', 24))), 'budget' => (int)poaNum($x['budget'] ?? 0), 'job' => poaStr($x['job'] ?? '', 400), 'rule' => poaStr($x['rule'] ?? '', 400)];
        elseif ($part === 'days') {
            $n = poaStr($x['name'] ?? '', 80); $d = poaStr($x['date'] ?? '', 10); $d = preg_match('/^\d{4}-\d\d-\d\d$/', $d) ? $d : '';
            $x = ['name' => $n, 'date' => $d !== '' ? $d : ($cal[$n]['date'] ?? ''), 'why' => poaStr($x['why'] ?? '', 300), 'campaign' => poaStr($x['campaign'] ?? '', 500)];
            $x['check'] = !isset($cal[$n]) || $cal[$n]['check'] || $cal[$n]['date'] !== $x['date'];
        } else $x = ['product' => poaStr($x['product'] ?? '', 255), 'persona' => poaStr($x['persona'] ?? '', 600), 'angle' => poaStr($x['angle'] ?? '', 120), 'day' => poaStr($x['day'] ?? '', 80), 'reason' => poaStr($x['reason'] ?? '', 500)];
        $k = mb_strtolower($part === 'angles' ? $x['product'] . '|' . $x['angle'] : ($x['title'] ?? $x['name']));
        if (trim($k, '| ') === '' || isset($seen[$k])) continue;
        $seen[$k] = 1; $o[] = $x;
    }
    return $o;
}

/** What an approval rests on besides its own rows. When this changes, it must be approved again. */
function poaReviewBasis(string $part, array $r, array $in): string {
    if ($part === 'channels') return (string)array_sum($in['budgets']['ads']);
    return $part === 'problems' ? md5($in['problems'] . '|' . $in['fixes']) : ($part === 'creatives' ? md5(json_encode([$r['angles'], $r['languages'], $r['theme']['name'], $r['days']])) : '');
}

/** Why this part cannot be approved as it is, or ''. */
function poaReviewFault(string $part, array $r, string $month, array $chosen, array $in): string {
    $v = $r[$part];
    if ($part === 'problems') return !$v ? 'Add at least one current problem' : '';
    if ($part === 'languages') return !$v ? 'Choose at least one language' : '';
    if ($part === 'theme') return $v['name'] === '' ? 'Enter the monthly theme' : '';
    if ($part === 'days') {
        foreach ($v as $d) { if ($d['date'] === '') return "Enter the date of {$d['name']}"; if (!str_starts_with($d['date'], $month)) return "{$d['name']} is not in this month"; }
        return '';   // a month may have no day that suits the brand
    }
    if ($part === 'channels') {
        if (!$v) return 'Add at least one channel';
        foreach ($v as $c) if ($c['budget'] <= 0) return "Enter the budget of {$c['name']}, or remove it";
        $sum = array_sum(array_column($v, 'budget')); $ads = array_sum($in['budgets']['ads']);
        return abs($sum - $ads) >= 1 ? 'The channels add up to ' . pdRs($sum) . ', but the ad spend in Monthly inputs is ' . pdRs($ads) : '';
    }
    if ($part === 'angles') {
        if (!$v) return 'Add at least one angle';
        $per = array_map(fn($p) => array_column($p['personas'], 'name'), array_column($chosen, null, 'name')); $days = array_column($r['days'], 'name');
        foreach ($v as $a) {
            if ($a['angle'] === '') return 'Give every angle a name';
            if (!isset($per[$a['product']])) return "Choose one of this month's products for the angle \"{$a['angle']}\"";
            if (!in_array($a['persona'], $per[$a['product']], true)) return "Choose a persona for the angle \"{$a['angle']}\"";
            if ($a['day'] !== '' && !in_array($a['day'], $days, true)) return "{$a['day']} is no longer in the special days, but the angle \"{$a['angle']}\" uses it";
        }
        return '';
    }
    if (count($v) !== count($r['angles']) * count(POA_PIECES) || !$v) return 'The creatives do not match the angles. Suggest them again';
    foreach ($v as $c) { if ($c['idea'] === '') return "Write the idea for angle {$c['n']}, {$c['type']}"; if (!in_array($c['language'], $r['languages'], true)) return "Choose an approved language for angle {$c['n']}, {$c['type']}"; }
    return '';
}

/** What is still to approve: part => message. Empty means the plan may be written. */
function poaReviewGaps(array $r, array $in, string $month, array $chosen): array {
    $m = [];
    foreach (POA_REVIEW as $p => $label) {
        $ok = $r['ok'][$p] ?? null;
        if (!$ok) $m[$p] = "Approve the $label";
        elseif (($ok['basis'] ?? '') !== poaReviewBasis($p, $r, $in)) $m[$p] = $p === 'problems' ? 'Your notes on problems or fixes changed. Approve the current problems again' : ($p === 'channels' ? 'The ad spend in Monthly inputs changed. Approve the channels and budget again' : 'Something the creatives are based on changed. Check and approve the creatives again');
        elseif (($f = poaReviewFault($p, $r, $month, $chosen, $in)) !== '') $m[$p] = $f;
    }
    return $m;
}

/** The review the way the screen reads it. */
function poaReviewOut(array $r, array $in, string $month, array $chosen, array $saved, array $money = []): array {
    if (!$r['languages']) $r['languages'] = $in['languages'] ?: array_values(array_intersect(POA_LANGS, array_keys(array_filter(pdLanguages($saved), fn($x) => $x >= 10))));
    $known = json_encode([pdFacts($saved), pdReality($saved, $in['targets']['revenue'], array_sum($in['budgets']['ads'])) ?? [], $in, $chosen], JSON_UNESCAPED_UNICODE);
    foreach ($r['problems'] as &$x) if ($bad = poaUnknownNumbers($x['title'] . ' ' . $x['number'], $known)) $x['_flag'] = 'Not in the data: ' . implode(', ', array_slice($bad, 0, 3));
    unset($x);
    $gaps = poaReviewGaps($r, $in, $month, $chosen); $ok = array_diff_key($r['ok'], $gaps);
    return ['ok' => (object)$ok, 'gaps' => (object)$gaps, 'calendar' => poaCalendar($month), 'money' => (object)$money] + $r;
}

/** The approved problems as text: the plan reads this in place of the notes. */
function poaReviewProblems(array $r): string {
    return implode("\n", array_map(fn($x) => $x['title'] . ($x['number'] !== '' ? ': ' . $x['number'] : '') . ($x['fix'] !== '' ? ' Fix: ' . $x['fix'] : ''), $r['problems']));
}

function poaReviewPrompt(array $facts, array $want, int $angles): string {
    $shape = []; $rules = [];
    if (in_array('problems', $want, true)) {
        $shape['problems'] = [['title' => 'the problem in 10 words or fewer', 'number' => 'one short sentence: the figure copied from the facts, with its unit and what it measures', 'fix' => 'what to do this month, in 20 words or fewer']];
        $rules[] = 'problems: 4 to 7 real problems of this brand now, the biggest effect on sales first. Use facts.data.findings and the team\'s own notes. Join two that say the same thing. When the team\'s note and the data disagree, use the data and say so. Copy figures exactly; never work out a new one. facts.what_the_target_needs.roas is all store sales for each rupee spent on Meta, not the return Meta reports: call it that.';
    }
    if (in_array('theme', $want, true)) {
        $shape['theme'] = ['name' => 'the theme in 2 to 6 words', 'why' => 'why this theme suits the brand, the month and the main problem, in 30 words or fewer'];
        $rules[] = 'theme: one idea that joins the whole month, in words a client understands. It comes from the products, the buyers and the month, and is not a slogan any brand could use.';
    }
    if (in_array('days', $want, true)) {
        $shape['days'] = [['name' => 'as in facts.calendar', 'date' => 'YYYY-MM-DD', 'why' => 'why it suits this product and the places that order', 'campaign' => 'what we run, for which product, and its start and end dates, written like 5 Jan']];
        $rules[] = 'days: only special days of this month that suit both the brand and its market. Compare the languages of each day in facts.calendar with facts.orders_by_language: leave out a regional festival of places that hardly order. Leave out a day when the product has no honest link to it. You may add a day that is not in the calendar only when you are sure of it. An empty list is a correct answer. A campaign starts 7 to 10 days before the day, or on the first of the month when the day comes sooner, so that orders arrive in time; it never starts on the day itself. Respect the discount limit.';
    }
    if (in_array('channels', $want, true)) {
        $shape['channels'] = [['name' => 'Meta, Google, WhatsApp or another ad channel', 'budget' => 'whole rupees, digits only', 'job' => 'what this money does, in 20 words or fewer', 'rule' => 'when to stop, move or add money, in 20 words or fewer']];
        $rules[] = 'channels: share facts.limits.ad_spend, exactly, between 1 and 4 channels. The channel with the best record keeps 80 to 90 percent, because splitting too much lowers the total return. Add others only as small tests, each with a reason in the facts: Google for people who already search for this kind of product, WhatsApp only when there are unfinished checkouts or buyers to bring back.'
            . ' Leave out a channel whose traffic hardly buys. A website is not a channel. In rule, a test spends about a third first, and goes on only when an order costs less than facts.limits.most_an_order_may_cost; when that figure is not given, compare it with the main channel. Google must count orders from searches for the brand name apart. Use no other thresholds.';
    }
    if (in_array('angles', $want, true)) {
        $names = implode(' | ', array_column($facts['products'], 'name'));
        $shape['angles'] = [['product' => "one of: $names", 'persona' => 'the exact name of one persona of that product', 'angle' => 'the reason to buy, in 2 to 5 words', 'day' => 'the name of a special day, or empty', 'reason' => 'why this angle, from the facts, in 25 words or fewer']];
        $rules[] = "angles: exactly $angles. An angle is one reason to buy, not a format. Choose from what buyers doubt or complain about, the best ads in the data, and each product's role. Give every product at least one angle when there are enough. Each angle is a clearly different reason. All suit the theme."
            . ' Link an angle to a special day only when that day is in the days list and gives this buyer a real reason to buy; most angles must also work on ordinary days.';
    }
    if (in_array('creatives', $want, true)) {
        $shape['creatives'] = [['n' => 'number of the angle, from 1', 'type' => 'one of: ' . implode(' | ', POA_PIECES), 'language' => 'one of: ' . implode(' | ', $facts['languages']), 'idea' => 'the hook and what we see, in 25 words or fewer, in English']];
        $rules[] = 'creatives: for each angle in facts.angles, in order, exactly 6 rows, one for each type: ' . implode(', ', POA_PIECES) . '. UGC, Influencer and Brand shoot are videos; the images are single pictures with few words. Each piece shows the same angle from another side. When the angle has a day, show that day in it.';
        $rules[] = 'language: share the pieces by facts.orders_by_language, most in the language of the state that orders most.';
    }
    $rules[] = 'Keep to what is in facts.already_approved. Reviews, results and certificates only when the facts contain them. Short, plain words.';
    return poaFacts($facts) . "Suggest these parts of the month's plan. The team will correct and approve them before anything is written: " . implode(', ', $want) . ".\n- " . implode("\n- ", $rules) . "\n\nReturn:\n" . json_encode($shape, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}
