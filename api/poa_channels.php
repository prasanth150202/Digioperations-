<?php
// How each ad channel has really done for a brand, and the most an order may cost. All of it is arithmetic on the
// Budget Tracker, the Pricing Calculator and the saved store data: the AI is told the verdict, it does not make it.

const POA_CH_MIN = 2000;   // rupees; a channel that spent less than this has no history to judge

/** One key for a channel, however the team or the AI writes its name. */
function poaChKey(string $n): string {
    $n = strtolower($n);
    return match (true) { (bool)preg_match('/meta|facebook|instagram/', $n) => 'meta', (bool)preg_match('/google|youtube/', $n) => 'google', (bool)preg_match('/whats\s?app/', $n) => 'whatsapp', default => preg_replace('/[^a-z0-9]+/', '', $n) ?? $n };
}

/** Six months before the plan, from the Budget Tracker: month => channel => [spend, sales, orders, days it ran]. 'store' holds all orders. */
function poaChMonths(string $brandId, string $month): array {
    $end = (int)date('Y', $t = strtotime("$month-01")) * 12 + (int)date('n', $t); $o = [];
    $rows = dbAll('SELECT d.*, m.year y, m.month mo, m.channels cfg FROM budget_days d JOIN budget_months m ON m.id=d.month_id WHERE m.brand_id=? AND m.year*12+m.month BETWEEN ? AND ? ORDER BY m.year, m.month, d.day_number', [$brandId, $end - 6, $end - 1]);
    foreach ($rows as $r) {
        $k = sprintf('%04d-%02d', $r['y'], $r['mo']); $ch = json_decode($r['channels_json'] ?? '', true) ?: [];
        foreach (['meta', 'google'] as $c) if (!isset($ch[$c]) && ($r["{$c}_spend"] !== null || $r["{$c}_sales"] !== null)) $ch[$c] = ['spend' => $r["{$c}_spend"], 'sales' => $r["{$c}_sales"]];
        foreach ($ch as $n => $v) {
            if (!is_array($v) || $n === 'shopify') continue;
            $c = poaChKey((string)$n); $x = $o[$k][$c] ?? [0.0, 0.0, 0.0, 0]; $s = (float)($v['spend'] ?? 0);
            $o[$k][$c] = [$x[0] + $s, $x[1] + (float)($v['sales'] ?? 0), $x[2] + (float)($v['conversions'] ?? $v['orders'] ?? 0), $x[3] + ($s >= 50 ? 1 : 0)];
        }
        $t = budgetDayTotals($r, json_decode($r['cfg'] ?? '', true) ?: []); $x = $o[$k]['store'] ?? [0.0, 0.0, 0.0, 0];
        $o[$k]['store'] = [$x[0] + (float)$t['spend'], $x[1] + (float)$t['sales'], $x[2] + (float)($ch['shopify']['conversions'] ?? 0), $x[3] + 1];
    }
    return $o;
}

/**
 * The record of every channel that has one: key => name, verdict, the figures, most it may get, and what to do.
 * main   the channel that carries the month      good  earns its money, may grow
 * weak   an order costs too much                 stopped  ran before, not in the last three months
 */
function poaChannelHistory(array $months, array $saved, float $limit, float $adSpend, array $names, string $month): array {
    $sum = []; $was = []; $recent = array_map(fn($n) => date('Y-m', strtotime("$month-01 -$n month")), [3, 2, 1]);
    foreach ($months as $m => $list) foreach ($list as $c => $x) {
        if ($c === 'store') continue;
        foreach ([0, 1, 2, 3] as $i) { $was[$c][$i] = ($was[$c][$i] ?? 0) + $x[$i]; if (in_array($m, $recent, true)) $sum[$c][$i] = ($sum[$c][$i] ?? 0) + $x[$i]; }
    }
    $o = []; $label = ['meta' => 'Meta', 'google' => 'Google', 'whatsapp' => 'WhatsApp']; foreach ($names as $n) $label += [poaChKey($n) => $n];
    foreach ($was as $c => $all) {
        if ($all[0] < POA_CH_MIN) continue;
        $x = $sum[$c] ?? [0, 0, 0, 0]; $on = $x[0] >= POA_CH_MIN; $y = $on ? $x : $all; $last = $months[end($recent)][$c] ?? [0, 0, 0, 0]; $days = $months[end($recent)]['store'][3] ?? 0;
        $o[$c] = ['name' => $label[$c] ?? ucfirst($c), 'verdict' => $on ? '' : 'stopped', 'spend' => round($y[0]), 'sales' => round($y[1]), 'orders' => (int)round($y[2]), 'return' => round($y[1] / $y[0], 2),
            'order_cost' => $y[2] >= 1 ? (int)round($y[0] / $y[2]) : null, 'ran_days' => $last[3], 'of_days' => $days,
            'by_month' => array_filter(array_map(fn($l) => isset($l[$c]) && $l[$c][0] >= 1 ? pdRs($l[$c][0]) . ' spent, ' . round($l[$c][1] / $l[$c][0], 2) . 'x' : null, $months))];
    }
    $live = array_filter($o, fn($h) => $h['verdict'] === '');
    // The main channel is the one that sells the most among those within the limit; if none is, the one that sells the most.
    $ok = fn($h) => $limit > 0 && $h['order_cost'] !== null ? $h['order_cost'] <= $limit : null;
    $pool = array_filter($live, fn($h) => $ok($h) !== false) ?: $live; uasort($pool, fn($a, $b) => $b['sales'] <=> $a['sales'] ?: $b['spend'] <=> $a['spend']); $main = array_key_first($pool);
    foreach ($o as $c => &$h) {
        $fits = $ok($h) ?? ($main === null || $h['return'] >= $o[$main]['return'] * 0.8);
        if ($h['verdict'] === '') $h['verdict'] = $c === $main ? 'main' : ($fits ? 'good' : 'weak');
        $h['too_costly'] = $ok($h) === false;
        $share = ['main' => 1, 'good' => 0.3, 'weak' => 0.1, 'stopped' => $main === null ? 1 : 0.1][$h['verdict']]; $h['most'] = (int)(floor($adSpend * $share / 500) * 500);
        $h['stops'] = $h['verdict'] !== 'stopped' && $h['of_days'] >= 20 && $h['ran_days'] < $h['of_days'] * 0.7;
    }
    unset($h);
    if (isset($o['google']) && ($g = $saved['google']['data'] ?? null)) { $o['google']['kinds'] = $g['types']; $o['google']['never_ran'] = array_values(array_diff(['Search', 'Shopping', 'Performance Max', 'Demand Gen'], $g['ever'])); }
    foreach ($o as $c => &$h) $h['do'] = match ($h['verdict']) {
        'main' => 'Carries the month.' . ($h['too_costly'] ? ' An order costs more than the limit, so repair it before adding money.' : ''),
        'good' => 'Within the limit. It may grow step by step.',
        'weak' => 'An order costs too much. Do not repeat what ran: change the kind of campaign, the buyers or the ads, and start with a third of the money.',
        'stopped' => 'It ran before and stopped. Start again small, and change what did not work.' };
    return $o;
}

/** Rows of the Pricing Calculator for the chosen products. Its own settings, with its own standard figures where a cell is empty. */
function poaPrices(string $brandId, array $chosen): array {
    $o = []; $want = []; foreach ($chosen as $c) $want[mb_strtolower(trim($c['name']))] = $c['name']; if (!$want) return [];
    foreach (dbAll('SELECT name, mfg_per_pc, variant_type, extras_json, variants_json FROM pricing_products WHERE brand_id=? ORDER BY updated_at', [$brandId]) as $r) {
        if (!isset($want[$k = mb_strtolower(trim($r['name']))])) continue;
        $v = json_decode($r['variants_json'] ?: '[]', true) ?: []; $v = array_values(array_filter($v, 'is_array')); usort($v, fn($a, $b) => (float)($a['sellingO'] ?? $a['selling'] ?? 0) <=> (float)($b['sellingO'] ?? $b['selling'] ?? 0)); $v = $v[0] ?? [];
        $n = fn(string $f, float $std) => isset($v[$f]) && $v[$f] !== '' ? (float)$v[$f] : $std;
        $x = ['cost' => $n('mfgO', (float)$r['mfg_per_pc']) * ($r['variant_type'] === 'bundle' ? max(1, (float)($v['qty'] ?? 1)) : 1), 'pack' => $n('packO', 20), 'ship' => $n('shipO', 70), 'back' => $n('rtoO', 15), 'tax' => $n('taxO', 18), 'fee' => $n('pgO', 2), 'extra' => 0.0];
        foreach (json_decode($r['extras_json'] ?: '[]', true) ?: [] as $e) { $s = trim((string)($v['extraO'][$e['label'] ?? ''] ?? $e['amount'] ?? '0')); $x['extra'] += str_ends_with($s, '%') ? $x['cost'] * (float)$s / 100 : (float)$s; }
        if (!isset($o[$want[$k]]) || $x['cost'] > 0) $o[$want[$k]] = $x;
    }
    return $o;
}

/** What the money can carry: order value, what one order leaves for ads, the most an order may cost, and the record of each channel. */
function poaMoney(string $brandId, string $month, array $saved, array $in, array $chosen): array {
    $ads = array_sum($in['budgets']['ads']); $o = ['ad_spend' => $ads]; $months = poaChMonths($brandId, $month); $ms = array_values(array_map(fn($l) => $l['store'], $months)); $a = $ms[count($ms) - 1] ?? null; $b = $ms[count($ms) - 2] ?? null;
    if ($a && $b && $b[0] >= 1000 && $a[0] >= $b[0] * 1.2 && $a[1] > $b[1]) $o += ['extra_spend' => round($a[0] - $b[0]), 'extra_sales' => round($a[1] - $b[1]), 'extra_return' => round(($a[1] - $b[1]) / ($a[0] - $b[0]), 2)];
    $real = pdReality($saved, $in['targets']['revenue'], $ads); $price = array_filter(array_column($chosen, 'price')); $two = array_slice($ms, -2); $st = [array_sum(array_column($two, 0)), array_sum(array_column($two, 1)), array_sum(array_column($two, 2))];
    // The real average order comes first, then the target the team typed, then the product prices.
    $aov = $real['aov'] ?? ($st[2] >= 20 ? round($st[1] / $st[2]) : ($in['targets']['aov'] ?: ($price ? round(array_sum($price) / count($price)) : 0)));
    if ($aov > 0) $o['order_value'] = $aov;
    if (empty($real['likely']) && $st[0] >= POA_CH_MIN && $st[1] > 0) $o['tracker_return'] = round($st[1] / $st[0], 2);
    if ($aov > 0 && $chosen) {
        $sheet = poaPrices($brandId, $chosen); $left = $w = 0.0; $no = [];
        foreach ($chosen as $c) {
            $p = $sheet[$c['name']] ?? ['cost' => 0, 'pack' => 20, 'ship' => 70, 'back' => 15, 'tax' => 18, 'fee' => 2, 'extra' => 0]; $cost = $p['cost'] > 0 ? $p['cost'] : (float)$c['cost']; if ($cost <= 0) $no[] = $c['name'];
            $k = $c['budget'] ?: 1; $w += $k; $left += $k * ($aov * (1 - ($p['tax'] + $p['fee']) / 100) - ($cost * max(1, $c['price'] > 0 ? $aov / $c['price'] : 1) + $p['pack'] + $p['ship'] + $p['extra']) * (1 + $p['back'] / 100));
        }
        $left = (int)floor($left / $w); if ($no) $o['cost_missing'] = $no;
        $o[$no ? 'left_before_product_cost' : 'left_for_ads'] = $left; if (!$no && $left > 0) $o['break_even_return'] = round($aov / $left, 2);
        // The tightest limit wins: what an order leaves, the team's own target, and what more money on the same ads already brings.
        $may = []; if ($left > 0) $may[$no ? 'what an order leaves before the product cost' : 'what an order leaves after all costs'] = $left;
        if ($in['targets']['cpa'] > 0) $may['your cost per order target'] = $in['targets']['cpa'];
        if (isset($o['extra_return'])) $may["last month's extra spend"] = $aov / $o['extra_return'];
        // Without a cost or a target per order: what orders cost now, plus a tenth. The ROAS target is used only when there is no record, because it may be a wish.
        if ($no && $in['targets']['cpa'] <= 0) {
            $now = []; foreach (array_slice($months, -3, null, true) as $m => $l) if ($m >= date('Y-m', strtotime("$month-01 -3 month"))) foreach ($l as $c => $x) if ($c !== 'store') foreach ([0, 1, 2] as $i) $now[$c][$i] = ($now[$c][$i] ?? 0) + $x[$i];
            $now = array_filter($now, fn($x) => $x[0] >= POA_CH_MIN && $x[2] >= 20); uasort($now, fn($p, $q) => $q[1] <=> $p[1]);
            if ($now) { $x = reset($now); $may['what an order costs you now, plus 10%'] = $x[0] / $x[2] * 1.1; } elseif ($in['targets']['roas'] > 0) $may['your ROAS target'] = $aov / $in['targets']['roas'];
        }
        if ($may) { asort($may); $o['order_limit'] = max(10, (int)(floor(reset($may) / 10) * 10)); $o['order_limit_from'] = key($may); }
    }
    $o['channels'] = poaChannelHistory($months, $saved, (float)($o['order_limit'] ?? 0), $ads, array_keys($in['budgets']['ads']), $month);
    // Ads that stopped long ago are a lesson, not a record to plan on.
    $o['has_history'] = in_array('main', array_column($o['channels'], 'verdict'), true);
    $o['first_test'] = (int)(round($ads / 3 / 500) * 500); $o['most_new'] = (int)(floor($ads * 0.1 / 500) * 500);
    return $o;
}

/** Keep a suggestion inside each channel's limit. What is over goes to the main channel, or to the biggest one that may take it. */
function poaCapBudget(array $rows, array $money): array {
    if (!$rows) return $rows; $h = $money['channels'] ?? []; $main = null; $over = 0;
    foreach ($rows as $i => $r) if (($h[poaChKey($r['name'])]['verdict'] ?? '') === 'main') $main = $i;
    $main ??= array_search(max($b = array_column($rows, 'budget')), $b, true);
    foreach ($rows as $i => &$r) if ($i !== $main) { $most = $h[poaChKey($r['name'])]['most'] ?? $money['most_new']; if ($most > 0 && $r['budget'] > $most) { $over += $r['budget'] - $most; $r['budget'] = $most; } }
    unset($r); $rows[$main]['budget'] += $over; return $rows;
}

/** The rules for sharing the budget, written for a brand with a record or for one without. */
function poaChannelRules(array $money): string {
    $x = 'channels: share facts.limits.ad_spend, exactly. A website is not a channel. WhatsApp or email only when there are unfinished checkouts or past buyers to bring back. ';
    $x .= $money['has_history']
        ? 'facts.limits.channels is the real record of each channel, already judged. Follow its verdict: "main" keeps most of the money, "good" may grow, "weak" and "stopped" get a small test or nothing. No channel gets more than its "most". A channel that is not in the record is new: at most facts.limits.most_new, and only with a reason in the facts. Three channels at most, one of them a test. '
            . 'For a weak or stopped channel, job names what changes from last time; never propose again the kind of campaign that failed. For Google, "kinds" shows what ran and "never_ran" what did not: when Search never ran and people search for this product, test Search first. When "stops" is true, job says to keep the ads running every day and to check the account balance. '
        : 'This brand has no ad record, so do not write as if one exists.' . ($money['channels'] ? ' facts.limits.channels shows what ran earlier and stopped: learn from it, and say what changes this time.' : '') . ' Choose one main channel by how people buy this product: Google Search when they already look for it by name or problem, Meta when they must see it first. At most one other channel, as a test, with at most facts.limits.most_new. In rule, the main channel spends facts.limits.first_test in the first 10 days, then grows only if an order costs less than facts.limits.order_limit. ';
    return $x . 'In rule, a test spends about a third first and goes on only when an order costs less than facts.limits.order_limit. That is the only cost limit for every channel; when it is missing, say that the limit is set after the first 10 days. Google counts orders from searches for the brand name apart. Use no other thresholds.';
}
/** The rules for one channel's tab. */
function poaChannelTabRule(string $t, array $tab, array $money): string {
    $h = $money['channels'][$k = poaChKey($tab['channel'])] ?? null; $new = !$h || $h['verdict'] === 'stopped';
    $x = "$t is the plan for {$tab['channel']}: " . ($tab['total'] < 20000 ? '1 or 2' : '2 to 4') . ' campaigns whose budgets add up to exactly ' . pdRs($tab['total']) . '. Follow its job and rule in facts.channel_budgets. Few campaigns with enough money each; never many small ones. Name the angles from facts.approved_angles that run in each. '
        . 'The only cost limit is facts.limits.order_limit: an ad or campaign above it stops. Thresholds come only from facts.limits and facts.data; do not make up others. A return goal must agree with that limit. ';
    if ($k === 'meta') $x .= $new ? 'There is no record here: one campaign that tests every approved angle, with no claim about past winners, and a small one for visitors who did not buy only when the store has visits. '
        : 'One campaign holds the past campaigns marked "strong" in facts.data.meta_campaigns, by name, and only those; when none is strong, use the best "average" one and call it that. One tests the new creatives, and may hold "average" campaigns worth another try. A small one is for people who visited but did not buy. Say which "weak" campaigns to stop. ';
    if ($k === 'google') $x .= 'Searches for the brand name go in their own campaign with at most 15 percent, because those buyers come anyway; leave it out when facts.data.google_searches shows nobody searching the name. The rest goes to people searching for this kind of product. Give the search words in runs. ';
    if ($h && $h['verdict'] === 'weak') $x .= 'This channel did badly (facts.limits.channels). Do not plan again the kinds of campaign that ran, name the running ones to pause first, and hold back two thirds of the money until the first third works. ';
    if ($new) $x .= 'It is a first try: say what is spent first and on which day the team decides. ';
    if (!empty($h['stops'])) $x .= 'Its ads did not run every day last month: one rule says to check the balance and limits each week. ';
    return trim($x);
}
