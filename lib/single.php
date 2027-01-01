<?php
declare(strict_types=1);

/*
 * Enkeltkurser (afstemninger med forslag til datoer): find de bedste datoer og fordel vagterne.
 *
 * Kurset holdes det antal gange, kursustypen er sat til, så der vælges lige så mange datoer.
 * Et "Ja" tæller som 1. prioritet (primær), og "Hvis nødvendigt" som 2. prioritet.
 * Vagterne på et sæt datoer fordeles efter samme regler som i vagtplanerne (se lib/schedule.php):
 *   1. Flest muligt forskellige personer får en dato, de har sagt ja til.
 *   2. Alle får én vagt, før nogen får to; ja før hvis nødvendigt.
 *   3. Højst én vagt pr. kalendermåned – undtagelser kun, hvis en vagt ellers står ubesat.
 * De bedste datoer er dem, der i rækkefølge: ikke overlapper et andet fastlagt kursus, har mindst én
 * instruktør på alle gange, mangler færrest, kræver færrest undtagelser, giver flest deres primære
 * ønske, har flest ja og hvis nødvendigt – og ellers ligger tidligst.
 */

const SINGLE_MAX_SETS = 3000;
const SINGLE_SUGGESTIONS = 5;

/** Alt, der skal bruges til at vurdere datoerne på ét enkeltkursus */
function single_context(array $poll): array
{
    $db = db();
    $today = date('Y-m-d');
    $cat = $poll['category_id'] !== null ? (categories_all()[(int)$poll['category_id']] ?? null) : null;
    $sessions = max(1, (int)($cat['sessions'] ?? 1));
    $options = [];
    foreach (fetch_options($poll) as $o) {
        if ((string)$o['date'] >= $today) {
            $options[(int)$o['id']] = $o;
        }
    }
    $trainees = trainee_user_ids();

    // Svar fra dem, der har niveau til kurset: ja = 1, hvis nødvendigt = 2
    $prio = [];
    $people = [];
    $st = $db->prepare('SELECT p.user_id, u.name, v.option_id, v.value FROM votes v JOIN participants p ON p.id = v.participant_id
                        JOIN users u ON u.id = p.user_id WHERE p.poll_id = ? AND v.value > 0');
    $st->execute([$poll['id']]);
    $skipped = [];
    foreach ($st->fetchAll() as $r) {
        $uid = (int)$r['user_id'];
        if (!can_cover_poll($poll, $uid)) {
            $skipped[$uid] = $r['name'];
            continue;
        }
        $people[$uid] = $r['name'];
        if (isset($options[(int)$r['option_id']])) {
            $prio[(int)$r['option_id']][$uid] = (int)$r['value'] === 2 ? 1 : 2;
        }
    }

    $assigned = [];
    $months = [];
    $slots = [];
    $history = [];
    $seen = [];
    $since = date('Y-m-d', strtotime('-365 days'));
    foreach ($db->query('SELECT a.user_id, a.option_id, u.name, o.poll_id, o.date, o.start_time, o.end_time, p.sessions, p.same_instructor
                         FROM assignments a JOIN users u ON u.id = a.user_id JOIN options o ON o.id = a.option_id
                         JOIN polls p ON p.id = o.poll_id WHERE o.date IS NOT NULL')->fetchAll() as $r) {
        $uid = (int)$r['user_id'];
        if ($r['poll_id'] === $poll['id']) {
            if (isset($options[(int)$r['option_id']])) {
                $assigned[(int)$r['option_id']][$uid] = true;
                $people[$uid] = $r['name'];
            }
            continue;
        }
        $slots[$uid][] = [$r['date'], $r['start_time'], $r['end_time']];
        $ym = substr((string)$r['date'], 0, 7);
        $vagt = same_instructor_poll($r) ? 'p' . $r['poll_id'] : 'o' . $r['option_id'];
        if (!isset($seen[$uid][$vagt][$ym])) {
            $seen[$uid][$vagt][$ym] = true;
            $months[$uid][$ym] = ($months[$uid][$ym] ?? 0) + 1;
        }
        if ($r['date'] >= $since) {
            $history[$uid] = ($history[$uid] ?? 0) + 1;
        }
    }
    // Man får ikke igen en vagt, man har meldt fra (eller er ved at melde fra)
    $blocked = [];
    $st = $db->prepare("SELECT c.option_id, c.user_id FROM assignment_cancellations c JOIN options o ON o.id = c.option_id
                        WHERE o.poll_id = ? AND c.status IN ('approved','pending')");
    $st->execute([$poll['id']]);
    foreach ($st->fetchAll() as $c) {
        $blocked[(int)$c['option_id']][(int)$c['user_id']] = true;
    }
    // Overlap med kurser, der ligger fast (faste kurser og valgte datoer) – ikke med andre forslag
    $booked = [];
    $ids = array_keys($options);
    $items = array_map(fn($o) => ['date' => $o['date'], 'start' => $o['start_time'], 'end' => $o['end_time']], array_values($options));
    foreach (find_conflicts($items, $poll['id']) as $c) {
        if ($c['kind'] === 'fixed' || $c['closed']) {
            $booked[$ids[$c['index']]] = $c['title'];
        }
    }
    $tie = [];
    foreach (array_keys($people) as $uid) {
        $tie[$uid] = crc32($poll['id'] . ':' . $uid);
    }
    return [
        'poll' => $poll, 'options' => $options, 'sessions' => $sessions,
        'same' => $sessions > 1 && (int)($cat['same_instructor'] ?? 0) === 1,
        'gap' => $cat ? category_gap($cat) : ['gap' => null, 'gap_unit' => null, 'gap_days' => null],
        'category' => (string)($cat['name'] ?? ''),
        'prio' => $prio, 'people' => $people, 'trainees' => $trainees, 'assigned' => $assigned, 'months' => $months,
        'slots' => $slots, 'history' => $history, 'blocked' => $blocked, 'booked' => $booked, 'tie' => $tie, 'skipped' => array_values($skipped),
    ];
}

/** Hvorfor kan datoerne ikke bruges som kursets gange? null = de kan. */
function single_set_error(array $c, array $set): ?string
{
    $n = $c['sessions'];
    if (count($set) !== $n || array_diff($set, array_keys($c['options']))) {
        return 'Kurset holdes over ' . $n . ($n === 1 ? ' gang' : ' gange') . ', så der skal vælges ' . $n . ($n === 1 ? ' kommende dato.' : ' kommende datoer.');
    }
    if (array_diff(array_keys($c['assigned']), $set)) {
        return 'Der er allerede tildelt vagter på en dato, som ikke er valgt. Fjern tildelingen først.';
    }
    $dates = array_map(fn($id) => $c['options'][$id]['date'], $set);
    sort($dates);
    if (count(array_unique($dates)) !== $n) {
        return 'Gangene skal ligge på forskellige datoer.';
    }
    if ($c['gap']['gap_days'] !== null) {
        foreach ($dates as $i => $d) {
            if ($d !== date('Y-m-d', strtotime($dates[0] . ' +' . ($i * $c['gap']['gap_days']) . ' days'))) {
                return $c['category'] . ' holdes ' . gap_text($c['gap']['gap'], $c['gap']['gap_unit']) . '.';
            }
        }
    }
    return null;
}

/** Fordel vagterne på et sæt datoer og giv sættet en score (mindst er bedst) */
function single_evaluate(array $c, array $set, bool $allowExtra, bool $wholeCourse = true): array
{
    usort($set, fn($a, $b) => strcmp($c['options'][$a]['date'] . $c['options'][$a]['start_time'], $c['options'][$b]['date'] . $c['options'][$b]['start_time']));
    $units = [];
    foreach ($c['same'] && $wholeCourse ? [$set] : array_map(fn($id) => [$id], $set) as $ids) {
        $wanted = null;
        $tmax = null;
        $members = [];
        $prio = null;
        foreach ($ids as $id) {
            $t = option_targets($c['options'][$id]);
            $w = $t['instructors_wanted'] ?? 1;
            $wanted = $wanted === null ? $w : min($wanted, $w);
            if ($t['trainees_max'] !== null) {
                $tmax = $tmax === null ? $t['trainees_max'] : min($tmax, $t['trainees_max']);
            }
            $members += $c['assigned'][$id] ?? [];
            // Samme instruktør: man skal kunne alle gangene; ét "hvis nødvendigt" gør det til 2. prioritet
            $p = $c['prio'][$id] ?? [];
            if ($prio === null) {
                $prio = $p;
            } else {
                $both = [];
                foreach (array_intersect_key($prio, $p) as $uid => $v) {
                    $both[$uid] = max($v, $p[$uid]);
                }
                $prio = $both;
            }
        }
        $months = array_values(array_unique(array_map(fn($id) => substr((string)$c['options'][$id]['date'], 0, 7), $ids)));
        $units[] = ['ids' => $ids, 'wanted' => max(1, (int)$wanted), 'tmax' => $tmax, 'months' => $months,
                    'prio' => $prio ?? [], 'assigned' => array_keys($members), 'proposed' => []];
    }

    $count = [];
    $load = $c['months'];
    $taken = [];
    $take = function (int $uid, int $k) use (&$units, &$count, &$load, &$taken): void {
        $count[$uid] = ($count[$uid] ?? 0) + 1;
        foreach ($units[$k]['months'] as $m) {
            $load[$uid][$m] = ($load[$uid][$m] ?? 0) + 1;
        }
        $taken[$uid] = array_merge($taken[$uid] ?? [], $units[$k]['ids']);
    };
    foreach ($units as $k => $u) {
        foreach ($u['assigned'] as $uid) {
            $take($uid, $k);
        }
    }
    $full = fn(array $u): bool => count($u['assigned']) + count($u['proposed']) >= $u['wanted'];
    $isT = fn(int $uid): bool => isset($c['trainees'][$uid]);
    $members = fn(array $u): array => array_merge($u['assigned'], array_keys($u['proposed']));
    $feasible = function (int $uid, array $u, bool $strict) use (&$load, &$taken, $c, $full, $isT, $members): bool {
        $in = $members($u);
        if ($full($u) || in_array($uid, $in, true)) {
            return false;
        }
        if ($isT($uid)) {
            $nT = count(array_filter($in, $isT));
            if (($u['tmax'] !== null && $nT >= $u['tmax']) || ($nT === count($in) && count($in) + 1 >= $u['wanted'])) {
                return false;   // den sidste plads holdes til et ikke-føl
            }
        }
        foreach ($u['ids'] as $id) {
            if (isset($c['blocked'][$id][$uid])) {
                return false;
            }
            $o = $c['options'][$id];
            $busy = $c['slots'][$uid] ?? [];
            foreach ($taken[$uid] ?? [] as $t) {
                $busy[] = [$c['options'][$t]['date'], $c['options'][$t]['start_time'], $c['options'][$t]['end_time']];
            }
            foreach ($busy as [$d, $a, $b]) {
                if ($d === $o['date'] && times_overlap($a, $b, $o['start_time'], $o['end_time'])) {
                    return false;
                }
            }
        }
        foreach ($strict ? $u['months'] : [] as $m) {
            if (($load[$uid][$m] ?? 0) > 0) {
                return false;
            }
        }
        return true;
    };
    $rank = function (int $uid) use (&$count, $c, $isT): array {
        return [(int)$isT($uid), $count[$uid] ?? 0, $c['history'][$uid] ?? 0, $c['tie'][$uid] ?? 0, $uid];
    };
    $give = function (int $uid, int $k, string $why) use (&$units, &$load, $take): void {
        $extra = array_values(array_filter($units[$k]['months'], fn($m) => ($load[$uid][$m] ?? 0) > 0));
        $units[$k]['proposed'][$uid] = ['user_id' => $uid, 'priority' => $units[$k]['prio'][$uid], 'why' => $why, 'extra_months' => $extra];
        $take($uid, $k);
    };

    // Runder: alle får én vagt, før nogen får to – i hver runde ja før hvis nødvendigt.
    // Den gang, der har færrest mulige personer pr. ledig plads, fyldes først.
    for ($round = 1; $round <= count($units); $round++) {
        foreach ([1, 2] as $p) {
            while (true) {
                $best = null;
                foreach ($units as $k => $u) {
                    $cands = array_values(array_filter(array_keys($u['prio']),
                        fn($uid) => $u['prio'][$uid] === $p && ($count[$uid] ?? 0) < $round && $feasible($uid, $u, true)));
                    if ($cands) {
                        $room = $u['wanted'] - count($members($u));
                        if ($best === null || count($cands) / $room < $best[0]) {
                            $best = [count($cands) / $room, $k, $cands];
                        }
                    }
                }
                if ($best === null) {
                    break;
                }
                usort($best[2], fn($a, $b) => $rank($a) <=> $rank($b));
                $give($best[2][0], $best[1], 'round');
            }
        }
    }
    $extra = 0;
    if ($allowExtra) {
        foreach (array_keys($units) as $k) {
            while (true) {
                $u = $units[$k];
                $cands = array_values(array_filter(array_keys($u['prio']), fn($uid) => $feasible($uid, $u, false)));
                if (!$cands) {
                    break;
                }
                $busy = fn(int $uid): int => max(array_map(fn($m) => $load[$uid][$m] ?? 0, $u['months']));
                $needFull = !array_filter($members($u), fn($uid) => !$isT($uid));
                usort($cands, fn($a, $b) => [$needFull ? (int)$isT($a) : 0, $busy($a), $count[$a] ?? 0, $u['prio'][$a], $rank($a)]
                                        <=> [$needFull ? (int)$isT($b) : 0, $busy($b), $count[$b] ?? 0, $u['prio'][$b], $rank($b)]);
                $give($cands[0], $k, 'extra');
                $extra++;
            }
        }
    }

    $missing = 0;
    $without = 0;
    $primary = [];
    $yes = 0;
    $maybe = 0;
    $hist = 0;
    $conflicts = [];
    $out = [];
    $person = fn(int $uid): array => ['user_id' => $uid, 'name' => $c['people'][$uid] ?? '?', 'trainee' => $isT($uid)];
    foreach ($units as $u) {
        $in = $members($u);
        $miss = max(0, $u['wanted'] - count($in));
        $missing += $miss;
        $noInstructor = !array_filter($in, fn($uid) => !$isT($uid));
        $without += $noInstructor ? 1 : 0;
        foreach ($in as $uid) {
            if (($u['prio'][$uid] ?? 0) === 1) {
                $primary[$uid] = true;
            }
        }
        foreach ($u['proposed'] as $uid => $p) {
            $hist += $c['history'][$uid] ?? 0;
        }
        $nYes = count(array_keys($u['prio'], 1, true));
        $yes += $nYes;
        $maybe += count($u['prio']) - $nYes;
        foreach ($u['ids'] as $id) {
            if (isset($c['booked'][$id])) {
                $conflicts[] = ['date' => $c['options'][$id]['date'], 'title' => $c['booked'][$id]];
            }
        }
        $out[] = [
            'options' => array_map(fn($id) => ['id' => $id, 'date' => $c['options'][$id]['date'], 'start' => $c['options'][$id]['start_time'],
                                               'end' => $c['options'][$id]['end_time']], $u['ids']),
            'wanted' => $u['wanted'], 'missing' => $miss, 'no_instructor' => $noInstructor, 'yes' => $nYes, 'maybe' => count($u['prio']) - $nYes,
            'existing' => array_map(fn($uid) => $person($uid) + ['priority' => $u['prio'][$uid] ?? null], $u['assigned']),
            'proposed' => array_values(array_map(fn($p) => $p + $person($p['user_id']), $u['proposed'])),
        ];
    }
    $proposed = array_sum(array_map(fn($u) => count($u['proposed']), $out));
    return [
        'score' => [count($conflicts), $without, $missing, $extra, -count($primary), -$yes, -$maybe, $hist,
                    implode(',', array_map(fn($id) => $c['options'][$id]['date'] . $c['options'][$id]['start_time'], $set))],
        'option_ids' => $set, 'units' => $out, 'conflicts' => $conflicts,
        'summary' => ['missing' => $missing, 'extra' => $extra, 'primary' => count($primary), 'proposed' => $proposed,
                      'staffed' => $proposed + array_sum(array_map(fn($u) => count($u['existing']), $out))],
    ];
}

/** De mulige sæt af datoer. Er der for mange, bruges kun de bedste enkeltdatoer. */
function single_sets(array $c): array
{
    $n = $c['sessions'];
    $ids = array_keys($c['options']);
    $byDate = [];
    foreach ($ids as $id) {
        $byDate[$c['options'][$id]['date']][] = $id;
    }
    $sets = [];
    if ($c['gap']['gap_days'] !== null) {
        foreach (array_keys($byDate) as $first) {
            $part = [[]];
            for ($i = 0; $i < $n && $part; $i++) {
                $d = date('Y-m-d', strtotime($first . ' +' . ($i * $c['gap']['gap_days']) . ' days'));
                $next = [];
                foreach ($part as $s) {
                    foreach ($byDate[$d] ?? [] as $id) {
                        if (count($next) < SINGLE_MAX_SETS) {
                            $next[] = array_merge($s, [$id]);
                        }
                    }
                }
                $part = $next;
            }
            $sets = array_merge($sets, $part);
            if (count($sets) >= SINGLE_MAX_SETS) {
                break;
            }
        }
    } else {
        // Datoer med tildelte vagter først, så den bedste tid på hver dag, så resten
        $score = [];
        foreach ($ids as $id) {
            $score[$id] = [isset($c['assigned'][$id]) ? 0 : 1, single_evaluate($c, [$id], true, false)['score']];
        }
        usort($ids, fn($a, $b) => $score[$a] <=> $score[$b]);
        $seen = [];
        $head = $tail = [];
        foreach ($ids as $id) {
            $d = $c['options'][$id]['date'];
            isset($seen[$d]) ? $tail[] = $id : $head[] = $id;
            $seen[$d] = true;
        }
        // Skift mellem månederne, så udvalget også rummer sæt, der spreder vagterne (højst én pr. måned)
        $byMonth = [];
        $fixed = [];
        foreach ($head as $id) {
            if (isset($c['assigned'][$id])) {
                $fixed[] = $id;
            } else {
                $byMonth[substr((string)$c['options'][$id]['date'], 0, 7)][] = $id;
            }
        }
        $mixed = [];
        while ($byMonth) {
            foreach (array_keys($byMonth) as $m) {
                $mixed[] = array_shift($byMonth[$m]);
                if (!$byMonth[$m]) {
                    unset($byMonth[$m]);
                }
            }
        }
        $ids = array_merge($fixed, $mixed, $tail);
        $k = $n;
        $comb = 1;
        while ($k < count($ids) && ($next = $comb * ($k + 1) / ($k + 1 - $n)) <= SINGLE_MAX_SETS) {
            $comb = $next;
            $k++;
        }
        $pool = array_slice($ids, 0, $k);
        $walk = function (int $from, array $s) use (&$walk, &$sets, $pool, $n): void {
            if (count($s) === $n) {
                $sets[] = $s;
                return;
            }
            for ($i = $from; $i <= count($pool) - ($n - count($s)); $i++) {
                $walk($i + 1, array_merge($s, [$pool[$i]]));
            }
        };
        $walk(0, []);
    }
    return array_values(array_filter($sets, fn($s) => single_set_error($c, $s) === null));
}

/** De bedste forslag til datoer og vagter på et enkeltkursus. Ændrer intet i databasen. */
function single_suggestions(array $poll, bool $allowExtra): array
{
    $c = single_context($poll);
    $all = array_map(fn($s) => single_evaluate($c, $s, $allowExtra), single_sets($c));
    usort($all, fn($a, $b) => $a['score'] <=> $b['score']);
    $why = null;
    if (!$all) {
        $why = count($c['options']) < $c['sessions']
            ? 'Kurset holdes over ' . $c['sessions'] . ($c['sessions'] === 1 ? ' gang' : ' gange') . ', men afstemningen har kun ' . count($c['options']) . ' kommende datoer.'
            : 'Ingen af datoerne passer sammen til ' . $c['sessions'] . ' gange'
                . ($c['gap']['gap'] !== null ? ' ' . gap_text($c['gap']['gap'], $c['gap']['gap_unit']) : '')
                . ($c['assigned'] ? ' med de datoer, der allerede er tildelt vagter på' : '') . '.';
    }
    return [
        'suggestions' => array_map(fn($s) => array_diff_key($s, ['score' => 1]), array_slice($all, 0, SINGLE_SUGGESTIONS)),
        'sessions' => $c['sessions'], 'same_instructor' => $c['same'], 'none' => $why, 'skipped' => $c['skipped'],
    ];
}

/** Vælg datoerne, gem vagterne, luk afstemningen og send hver person én mail med sine nye vagter */
function single_apply(array $poll, array $optionIds, array $by, bool $allowExtra): array
{
    $db = db();
    $trainees = trainee_user_ids();
    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT closed FROM polls WHERE id = ? FOR UPDATE');
        $st->execute([$poll['id']]);
        if ((int)$st->fetchColumn() === 1) {
            throw new ApiError('Afstemningen er allerede lukket.', 409);
        }
        $c = single_context($poll);
        if ($why = single_set_error($c, $optionIds)) {
            throw new ApiError($why, 422);
        }
        $res = single_evaluate($c, $optionIds, $allowExtra);
        if ($res['summary']['staffed'] === 0) {
            throw new ApiError('Ingen kan tage vagterne på de datoer.', 409);
        }
        $ins = $db->prepare('INSERT IGNORE INTO assignments (option_id, user_id, as_trainee, assigned_by, created_at) VALUES (?,?,?,?,?)');
        $mine = [];
        foreach ($res['units'] as $u) {
            foreach (array_merge($u['existing'], $u['proposed']) as $p) {
                foreach ($u['options'] as $o) {
                    $ins->execute([$o['id'], $p['user_id'], isset($trainees[$p['user_id']]) ? 1 : 0, $by['id'], now()]);
                }
            }
            foreach ($u['proposed'] as $p) {
                $mine[$p['user_id']][] = $u['options'];
            }
            foreach ($u['proposed'] ? $u['options'] : [] as $o) {
                reset_solo_approval($o['id']);
            }
        }
        set_final_options($poll, $res['option_ids'], $c['sessions'], $c['same']);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    $mailed = 0;
    $st = $db->prepare('SELECT * FROM users WHERE id = ?');
    foreach ($mine as $uid => $list) {
        $st->execute([$uid]);
        if (!($u = $st->fetch())) {
            continue;
        }
        $body = "Hej {$u['name']}\n\nDatoen for \"{$poll['title']}\" er fastlagt, og du har fået "
            . (count($list) === 1 && count($list[0]) === 1 ? 'denne vagt' : 'disse vagter') . (isset($trainees[$uid]) ? ' som føl' : '') . ":\n\n";
        foreach ($list as $options) {
            foreach ($options as $o) {
                $body .= '• ' . option_label(['date' => $o['date'], 'start_time' => $o['start'], 'end_time' => $o['end'], 'category_id' => null], 'date') . "\n";
            }
        }
        $body .= "\n" . app_url() . '/poll?id=' . rawurlencode($poll['id'])
            . "\n\nKan du alligevel ikke, så meld fra på kursets side hurtigst muligt.\n";
        send_mail($u['email'], 'Din vagt: ' . $poll['title'], $body);
        $mailed++;
    }
    return ['proposed' => $res['summary']['proposed'], 'mailed' => $mailed];
}

/** Luk afstemningen med de valgte datoer (tom liste = intet valgt) */
function set_final_options(array $poll, array $optionIds, ?int $sessions = null, bool $same = false): void
{
    $db = db();
    $db->prepare('UPDATE options SET is_final = 0 WHERE poll_id = ?')->execute([$poll['id']]);
    $st = $db->prepare('UPDATE options SET is_final = 1 WHERE id = ? AND poll_id = ?');
    foreach ($optionIds as $id) {
        $st->execute([$id, $poll['id']]);
    }
    $db->prepare('UPDATE polls SET closed = 1, final_option_id = ?, updated_at = ? WHERE id = ?')->execute([$optionIds[0] ?? null, now(), $poll['id']]);
    if ($sessions !== null) {
        $db->prepare('UPDATE polls SET sessions = ?, same_instructor = ? WHERE id = ?')->execute([$sessions, $same ? 1 : 0, $poll['id']]);
    }
}

/** Er datoen valgt som endelig? */
function option_is_final(array $poll, array $o): bool
{
    return (bool)$poll['closed'] && ((int)($o['is_final'] ?? 0) === 1 || (int)$poll['final_option_id'] === (int)$o['id']);
}
