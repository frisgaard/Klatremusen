<?php
declare(strict_types=1);

/*
 * Vagtplaner: frister, prioriteter og fordeling af vagter.
 *
 * Svarfristen og datoen for tildeling sættes på vagtplanen og gælder alle dens faste kurser.
 * Instruktørerne prioriterer kurserne i vagtplanen: 1 = primær, 2, 3 … Et kursus uden prioritet
 * betyder "kan ikke". Efter svarfristen fordeler en koordinator vagterne (schedule_allocation):
 *
 *   1. Flest muligt forskellige personer får deres primære kursus (1. prioritet).
 *   2. Resten fordeles i runder efter prioritet, så alle får én vagt, før nogen får to.
 *   3. Hovedregel: højst én vagt pr. kalendermåned (alle vagtplaner og afstemninger tæller med).
 *      Kun hvis en vagt ellers står ubesat, gives en ekstra vagt i en måned – det markeres som undtagelse.
 *
 * Desuden: aldrig to vagter på samme tid, aldrig igen en vagt man har meldt fra, højst kursets
 * antal føl, og et føl tager aldrig den sidste plads, så der altid er plads til et ikke-føl.
 * Ved lige vilkår går vagten til den, der har haft færrest vagter det seneste år.
 * Eksisterende tildelinger bevares; kun ledige pladser fordeles.
 */

/** Er vagtplanens svarfrist overskredet? */
function schedule_deadline_passed(array $s): bool
{
    return $s['deadline'] !== null && $s['deadline'] !== '' && $s['deadline'] <= date('Y-m-d\TH:i');
}

/** Valider vagtplanens frister. $future: svarfristen skal ligge i fremtiden (ved oprettelse) */
function parse_schedule_deadlines(array $in, bool $future): array
{
    $deadline = trim((string)($in['deadline'] ?? ''));
    $assign = trim((string)($in['assign_date'] ?? ''));
    if ($deadline === '') {
        throw new ApiError('Angiv vagtplanens svarfrist.', 422);
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $deadline);
    if ($d === false || $d->format('Y-m-d\TH:i') !== $deadline) {
        throw new ApiError('Svarfristen er ugyldig.', 422);
    }
    if ($future && $deadline <= date('Y-m-d\TH:i')) {
        throw new ApiError('Svarfristen skal ligge i fremtiden.', 422);
    }
    if ($assign === '') {
        throw new ApiError('Angiv en dato for tildeling af vagter.', 422);
    }
    if (!valid_date($assign)) {
        throw new ApiError('Datoen for tildeling af vagter er ugyldig.', 422);
    }
    if ($assign < substr($deadline, 0, 10)) {
        throw new ApiError('Vagterne kan ikke tildeles før svarfristen.', 422);
    }
    return ['deadline' => $deadline, 'assign_date' => $assign];
}

/** Sæt nye frister på vagtplanen og alle dens kurser */
function schedule_set_deadlines(array $s, array $d): void
{
    $st = db()->prepare('SELECT MIN(o.date) FROM options o JOIN polls p ON p.id = o.poll_id WHERE p.schedule_id = ? AND o.date >= ?');
    $st->execute([$s['id'], date('Y-m-d')]);
    $first = $st->fetchColumn();
    if ($first && $d['assign_date'] > $first) {
        throw new ApiError('Vagterne skal tildeles senest ' . option_label(['date' => $first, 'start_time' => null, 'category_id' => null], 'date')
            . ', hvor vagtplanens første kommende kursus holdes.', 422);
    }
    $db = db();
    $db->prepare('UPDATE schedules SET deadline = ?, assign_date = ? WHERE id = ?')->execute([$d['deadline'], $d['assign_date'], $s['id']]);
    $db->prepare('UPDATE polls SET deadline = ?, assign_date = ?, updated_at = ? WHERE schedule_id = ?')
       ->execute([$d['deadline'], $d['assign_date'], now(), $s['id']]);
}

/* ------------------------------------------------------------------ prioriteter */

/** Brugerens prioriteter i en vagtplan: poll_id => prioritet (1 = primær) */
function user_priorities(int $scheduleId, int $userId): array
{
    $st = db()->prepare('SELECT poll_id, priority FROM priorities WHERE schedule_id = ? AND user_id = ? ORDER BY priority');
    $st->execute([$scheduleId, $userId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
}

/**
 * Vagtplanens kurser, som brugeren kan prioritere: færdigmeldte og ikke lukkede, og – for
 * almindelige brugere – kun dem, hvor brugeren har de krævede niveauer.
 */
function schedule_courses_for(array $s, array $user): array
{
    $sql = 'SELECT p.* FROM polls p WHERE p.schedule_id = ? AND p.published_at IS NOT NULL AND p.closed = 0';
    $args = [$s['id']];
    if ($user['role'] === 'user') {
        $sql .= ' AND ' . POLL_COVERABLE_SQL;
        $args[] = $user['id'];
    }
    $st = db()->prepare($sql);
    $st->execute($args);
    $polls = $st->fetchAll();
    $first = [];
    foreach ($polls as $p) {
        $first[$p['id']] = (string)(fetch_options($p)[0]['date'] ?? '');
    }
    usort($polls, fn($a, $b) => strcmp($first[$a['id']], $first[$b['id']]) ?: compare_titles($a['title'], $b['title']));
    return $polls;
}

/**
 * Gem brugerens prioriteter: $pollIds i prioriteret rækkefølge (første = 1 = primær).
 * Prioriterede kurser får et svar (ja til alle gangene), så arrangøren kan se og tildele personen;
 * fjernede kurser mister svaret, medmindre personen allerede er tildelt.
 */
function priorities_save(array $s, array $user, array $pollIds): void
{
    if (schedule_deadline_passed($s)) {
        throw new ApiError('Svarfristen for vagtplanen er overskredet.', 409);
    }
    $courses = [];
    foreach (schedule_courses_for($s, $user) as $p) {
        $courses[$p['id']] = $p;
    }
    $order = [];
    foreach ($pollIds as $id) {
        $id = (string)$id;
        if (!isset($courses[$id])) {
            throw new ApiError('Et af kurserne findes ikke i vagtplanen, eller du kan ikke tage det.', 422);
        }
        if (in_array($id, $order, true)) {
            throw new ApiError('Et kursus kan kun prioriteres én gang.', 422);
        }
        $order[] = $id;
    }
    $uid = (int)$user['id'];
    $before = user_priorities((int)$s['id'], $uid);
    if (can_elevate_further($user)) {
        // Prioriterede kurser, som først ses med udvidede rettigheder, må ikke forsvinde, uden at man har set dem
        foreach (schedule_courses_for($s, ['role' => real_role($user)] + $user) as $p) {
            if (isset($before[$p['id']]) && !isset($courses[$p['id']])) {
                throw new ApiError('Du har prioriteret kurser, som du kun kan se med udvidede rettigheder. Aktivér dem for at rette dine prioriteter.', 409);
            }
        }
    }
    $db = db();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM priorities WHERE schedule_id = ? AND user_id = ?')->execute([$s['id'], $uid]);
        $ins = $db->prepare('INSERT INTO priorities (poll_id, user_id, schedule_id, priority, updated_at) VALUES (?,?,?,?,?)');
        foreach ($order as $i => $id) {
            $ins->execute([$id, $uid, $s['id'], $i + 1, now()]);
            priority_participant($courses[$id], $user, true);
        }
        foreach (array_keys($before) as $id) {
            if (!in_array((string)$id, $order, true) && ($p = find_poll((string)$id))) {
                priority_participant($p, $user, false);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    foreach (array_unique(array_merge($order, array_map('strval', array_keys($before)))) as $id) {
        touch_poll($id);
    }
}

/** Svaret, der hører til en prioritet: ja til alle kursets gange – eller intet svar */
function priority_participant(array $poll, array $user, bool $on): void
{
    $db = db();
    $st = $db->prepare('SELECT id FROM participants WHERE poll_id = ? AND user_id = ?');
    $st->execute([$poll['id'], $user['id']]);
    $pid = $st->fetchColumn();
    if (!$on) {
        if ($pid !== false) {
            $st = $db->prepare('SELECT 1 FROM assignments a JOIN options o ON o.id = a.option_id WHERE o.poll_id = ? AND a.user_id = ?');
            $st->execute([$poll['id'], $user['id']]);
            if (!$st->fetchColumn()) {
                $db->prepare('DELETE FROM participants WHERE id = ?')->execute([$pid]);
            }
        }
        return;
    }
    if ($pid === false) {
        $db->prepare('INSERT INTO participants (poll_id, name, edit_token, created_at, updated_at, user_id) VALUES (?,?,?,?,?,?)')
           ->execute([$poll['id'], $user['name'], '', now(), now(), $user['id']]);
        $pid = (int)$db->lastInsertId();
    } else {
        $db->prepare('UPDATE participants SET updated_at = ? WHERE id = ?')->execute([now(), $pid]);
    }
    $db->prepare('DELETE FROM votes WHERE participant_id = ?')->execute([$pid]);
    $ins = $db->prepare('INSERT INTO votes (participant_id, option_id, value) VALUES (?,?,2)');
    foreach (fetch_options($poll) as $o) {
        $ins->execute([$pid, $o['id']]);
    }
}

/**
 * Svar via afstemningssiden på et fast kursus: ja/hvis nødvendigt til mindst én gang = kurset
 * sættes sidst i prioriteringen (hvis det ikke allerede er prioriteret); nej til alt = prioriteten fjernes.
 */
function priority_from_vote(array $poll, int $userId, bool $yes): void
{
    if ($poll['schedule_id'] === null) {
        return;
    }
    $sid = (int)$poll['schedule_id'];
    $mine = user_priorities($sid, $userId);
    if ($yes && !isset($mine[$poll['id']])) {
        db()->prepare('INSERT INTO priorities (poll_id, user_id, schedule_id, priority, updated_at) VALUES (?,?,?,?,?)')
            ->execute([$poll['id'], $userId, $sid, ($mine ? max($mine) : 0) + 1, now()]);
    } elseif (!$yes && isset($mine[$poll['id']])) {
        priority_remove($poll, $userId);
    }
}

/** Fjern en prioritet og ryk de efterfølgende op, så de stadig hedder 1, 2, 3 … */
function priority_remove(array $poll, int $userId): void
{
    if ($poll['schedule_id'] === null) {
        return;
    }
    $db = db();
    $db->prepare('DELETE FROM priorities WHERE poll_id = ? AND user_id = ?')->execute([$poll['id'], $userId]);
    $up = $db->prepare('UPDATE priorities SET priority = ? WHERE poll_id = ? AND user_id = ?');
    $n = 0;
    foreach (array_keys(user_priorities((int)$poll['schedule_id'], $userId)) as $pid) {
        $up->execute([++$n, $pid, $userId]);
    }
}

/** Prioriteterne på ét kursus: user_id => prioritet */
function poll_priorities(string $pollId): array
{
    $st = db()->prepare('SELECT user_id, priority FROM priorities WHERE poll_id = ?');
    $st->execute([$pollId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
}

/* ------------------------------------------------------------------ fordeling */

/**
 * Beregn en fordeling af vagtplanens ledige vagter. Ændrer intet i databasen.
 * $allowExtra: må en person få mere end én vagt i en måned, hvis en vagt ellers står ubesat?
 */
function schedule_allocation(array $s, bool $allowExtra = true): array
{
    $db = db();
    $sid = (int)$s['id'];
    $today = date('Y-m-d');
    $trainees = trainee_user_ids();

    $st = $db->prepare('SELECT * FROM polls WHERE schedule_id = ? AND published_at IS NOT NULL AND closed = 0');
    $st->execute([$sid]);
    $polls = [];
    foreach ($st->fetchAll() as $p) {
        $polls[$p['id']] = $p;
    }

    // Prioriteter: user_id => [poll_id => prioritet]
    $prio = [];
    $st = $db->prepare('SELECT r.user_id, r.poll_id, r.priority FROM priorities r JOIN users u ON u.id = r.user_id
                        WHERE r.schedule_id = ? ORDER BY r.user_id, r.priority');
    $st->execute([$sid]);
    foreach ($st->fetchAll() as $r) {
        if (isset($polls[$r['poll_id']])) {
            $prio[(int)$r['user_id']][$r['poll_id']] = (int)$r['priority'];
        }
    }

    // Vagterne: ét kursus med samme instruktør på alle gange er én vagt; ellers er hver gang en vagt
    $units = [];
    foreach ($polls as $p) {
        $opts = fetch_options($p);
        if (!$opts) {
            continue;
        }
        $groups = same_instructor_poll($p) ? [$opts] : array_map(fn($o) => [$o], $opts);
        foreach ($groups as $g) {
            if ((string)$g[0]['date'] < $today) {
                continue;   // overstået
            }
            $wanted = null;
            $tmax = null;
            foreach ($g as $o) {
                $tg = option_targets($o);
                $w = $tg['instructors_wanted'] ?? 1;
                $wanted = $wanted === null ? $w : min($wanted, $w);
                if ($tg['trainees_max'] !== null) {
                    $tmax = $tmax === null ? $tg['trainees_max'] : min($tmax, $tg['trainees_max']);
                }
            }
            $key = same_instructor_poll($p) ? 'p' . $p['id'] : 'o' . $g[0]['id'];
            $units[$key] = [
                'key' => $key, 'poll' => $p, 'options' => $g,
                'months' => array_values(array_unique(array_map(fn($o) => substr((string)$o['date'], 0, 7), $g))),
                'wanted' => max(1, (int)$wanted), 'tmax' => $tmax,
                'assigned' => [], 'proposed' => [], 'blocked' => [],
            ];
        }
    }
    $optUnit = [];
    foreach ($units as $k => $u) {
        foreach ($u['options'] as $o) {
            $optUnit[(int)$o['id']] = $k;
        }
    }

    // Alle eksisterende tildelinger (også i andre vagtplaner og afstemninger): måneder og tidspunkter
    $people = [];
    $person = function (int $uid) use (&$people, $trainees): void {
        $people[$uid] ??= ['id' => $uid, 'trainee' => isset($trainees[$uid]), 'months' => [], 'slots' => [], 'count' => 0,
                           'history' => 0, 'tie' => 0, 'primary' => false, 'units' => []];
    };
    $rows = $db->query('SELECT a.user_id, a.option_id, o.date, o.start_time, o.end_time, p.id AS poll_id, p.sessions, p.same_instructor,
                               p.schedule_id
                        FROM assignments a JOIN options o ON o.id = a.option_id JOIN polls p ON p.id = o.poll_id
                        WHERE o.date IS NOT NULL')->fetchAll();
    $seenVagt = [];
    foreach ($rows as $r) {
        $uid = (int)$r['user_id'];
        $person($uid);
        $people[$uid]['slots'][] = [$r['date'], $r['start_time'], $r['end_time']];
        $vagt = ((int)$r['sessions'] > 1 && (int)$r['same_instructor'] === 1) ? 'p' . $r['poll_id'] : 'o' . $r['option_id'];
        $ym = substr((string)$r['date'], 0, 7);
        if (!isset($seenVagt[$uid][$vagt][$ym])) {
            $seenVagt[$uid][$vagt][$ym] = true;
            $people[$uid]['months'][$ym] = ($people[$uid]['months'][$ym] ?? 0) + 1;
        }
        if (isset($optUnit[(int)$r['option_id']])) {
            $k = $optUnit[(int)$r['option_id']];
            if (!isset($units[$k]['assigned'][$uid])) {
                $units[$k]['assigned'][$uid] = $people[$uid]['trainee'];
                $people[$uid]['units'][$k] = true;
                $people[$uid]['count']++;
                if (($prio[$uid][$units[$k]['poll']['id']] ?? null) === 1) {
                    $people[$uid]['primary'] = true;
                }
            }
        }
    }
    foreach (array_keys($prio) as $uid) {
        $person($uid);
        $people[$uid]['tie'] = crc32($sid . ':' . $uid);
    }
    // Retfærdighed ved lige vilkår: færrest vagter det seneste år
    $st = $db->prepare('SELECT a.user_id, COUNT(*) FROM assignments a JOIN options o ON o.id = a.option_id
                        WHERE o.date >= ? AND o.date < ? GROUP BY a.user_id');
    $st->execute([date('Y-m-d', strtotime($s['start_date'] . ' -365 days')), $s['start_date']]);
    foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $uid => $n) {
        if (isset($people[(int)$uid])) {
            $people[(int)$uid]['history'] = (int)$n;
        }
    }
    // Afbud: man får ikke igen en vagt, man har meldt fra (eller er ved at melde fra)
    foreach ($db->query("SELECT option_id, user_id FROM assignment_cancellations WHERE status IN ('approved','pending')")->fetchAll() as $c) {
        if (isset($optUnit[(int)$c['option_id']])) {
            $units[$optUnit[(int)$c['option_id']]]['blocked'][(int)$c['user_id']] = true;
        }
    }

    $filled = fn(array $u): int => count($u['assigned']) + count($u['proposed']);
    $nonTrainees = function (array $u): int {
        $n = count(array_filter($u['assigned'], fn($t) => !$t));
        foreach ($u['proposed'] as $p) {
            $n += $p['trainee'] ? 0 : 1;
        }
        return $n;
    };
    $traineeCount = fn(array $u): int => count($u['assigned']) + count($u['proposed']) - $nonTrainees($u);

    $feasible = function (array $pp, array $u, bool $strict) use ($prio, $filled, $nonTrainees, $traineeCount): bool {
        $uid = $pp['id'];
        if (!isset($prio[$uid][$u['poll']['id']]) || isset($pp['units'][$u['key']]) || isset($u['blocked'][$uid])
            || isset($u['assigned'][$uid]) || $filled($u) >= $u['wanted']) {
            return false;
        }
        if ($pp['trainee']) {
            if ($u['tmax'] !== null && $traineeCount($u) >= $u['tmax']) {
                return false;
            }
            if ($nonTrainees($u) === 0 && $filled($u) + 1 >= $u['wanted']) {
                return false;   // den sidste plads holdes til et ikke-føl
            }
        }
        foreach ($u['options'] as $o) {
            foreach ($pp['slots'] as [$d, $a, $b]) {
                if ($d === $o['date'] && times_overlap($a, $b, $o['start_time'], $o['end_time'])) {
                    return false;
                }
            }
        }
        if ($strict) {
            foreach ($u['months'] as $m) {
                if (($pp['months'][$m] ?? 0) > 0) {
                    return false;
                }
            }
        }
        return true;
    };
    $assign = function (int $uid, string $k, string $why) use (&$people, &$units, $prio): void {
        $u = &$units[$k];
        $pp = &$people[$uid];
        $extra = [];
        foreach ($u['months'] as $m) {
            if (($pp['months'][$m] ?? 0) > 0) {
                $extra[] = $m;
            }
            $pp['months'][$m] = ($pp['months'][$m] ?? 0) + 1;
        }
        foreach ($u['options'] as $o) {
            $pp['slots'][] = [$o['date'], $o['start_time'], $o['end_time']];
        }
        $pr = $prio[$uid][$u['poll']['id']];
        $u['proposed'][$uid] = ['user_id' => $uid, 'trainee' => $pp['trainee'], 'priority' => $pr, 'why' => $why, 'extra_months' => $extra];
        $pp['units'][$k] = true;
        $pp['count']++;
        if ($pr === 1) {
            $pp['primary'] = true;
        }
    };
    $order = function (array $ids) use (&$people): array {
        usort($ids, fn($a, $b) => [$people[$a]['count'], $people[$a]['history'], $people[$a]['tie'], $a]
                                <=> [$people[$b]['count'], $people[$b]['history'], $people[$b]['tie'], $b]);
        return $ids;
    };
    $unitsByPoll = [];
    foreach ($units as $k => $u) {
        $unitsByPoll[$u['poll']['id']][] = $k;
    }
    $free = fn(string $k) => $units[$k]['wanted'] - $filled($units[$k]);

    // 1) Primære ønsker – flest muligt forskellige får deres 1. prioritet. Ikke-føl først (et føl kræver et ikke-føl).
    foreach ([false, true] as $wantTrainee) {
        $cands = array_values(array_filter(array_keys($prio), fn($uid) => $people[$uid]['trainee'] === $wantTrainee && !$people[$uid]['primary']));
        foreach ($order($cands) as $uid) {
            $first = array_search(1, $prio[$uid], true);
            $best = null;
            foreach ($unitsByPoll[$first] ?? [] as $k) {
                if ($feasible($people[$uid], $units[$k], true) && ($best === null || $free($k) > $free($best))) {
                    $best = $k;
                }
            }
            if ($best !== null) {
                $assign($uid, $best, 'primary');
            }
        }
    }

    // 2) Runder efter prioritet: alle får én vagt, før nogen får to – højst én vagt pr. måned
    for ($round = 1; $round <= 50; $round++) {
        $any = false;
        foreach ([false, true] as $wantTrainee) {
            $cands = array_values(array_filter(array_keys($prio), fn($uid) => $people[$uid]['trainee'] === $wantTrainee && $people[$uid]['count'] < $round));
            foreach ($order($cands) as $uid) {
                foreach (array_keys($prio[$uid]) as $pollId) {   // sorteret efter prioritet
                    $hit = null;
                    foreach ($unitsByPoll[$pollId] ?? [] as $k) {
                        if ($feasible($people[$uid], $units[$k], true) && ($hit === null || $free($k) > $free($hit))) {
                            $hit = $k;
                        }
                    }
                    if ($hit !== null) {
                        $assign($uid, $hit, 'round');
                        $any = true;
                        break;
                    }
                }
            }
        }
        if (!$any && $round > max(array_merge([0], array_column($people, 'count')))) {
            break;
        }
    }

    // 3) Undtagelse fra hovedreglen: ubesatte vagter gives til dem med færrest vagter i måneden
    if ($allowExtra) {
        $keys = array_keys($units);
        usort($keys, fn($a, $b) => strcmp((string)$units[$a]['options'][0]['date'], (string)$units[$b]['options'][0]['date']));
        foreach ($keys as $k) {
            while ($free($k) > 0) {
                $cands = array_values(array_filter(array_keys($prio), fn($uid) => $feasible($people[$uid], $units[$k], false)));
                if (!$cands) {
                    break;
                }
                $load = fn($uid) => max(array_map(fn($m) => $people[$uid]['months'][$m] ?? 0, $units[$k]['months']));
                $pid = $units[$k]['poll']['id'];
                usort($cands, fn($a, $b) => [$load($a), $people[$a]['count'], $prio[$a][$pid], $people[$a]['history'], $people[$a]['tie']]
                                         <=> [$load($b), $people[$b]['count'], $prio[$b][$pid], $people[$b]['history'], $people[$b]['tie']]);
                // Mangler der et ikke-føl, går de først
                if ($nonTrainees($units[$k]) === 0) {
                    usort($cands, fn($a, $b) => (int)$people[$a]['trainee'] <=> (int)$people[$b]['trainee']);
                }
                $assign($cands[0], $k, 'extra');
            }
        }
    }

    // Resultat
    $names = [];
    if ($people) {
        $ids = array_keys($people);
        $st = $db->prepare('SELECT id, name FROM users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        $names = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    $out = [];
    $missing = 0;
    $extraCount = 0;
    $keys = array_keys($units);
    usort($keys, fn($a, $b) => strcmp((string)$units[$a]['options'][0]['date'] . $units[$a]['options'][0]['start_time'],
                                      (string)$units[$b]['options'][0]['date'] . $units[$b]['options'][0]['start_time']));
    foreach ($keys as $k) {
        $u = $units[$k];
        $pid = $u['poll']['id'];
        $miss = max(0, $u['wanted'] - $filled($u));
        $missing += $miss;
        $proposed = array_values(array_map(function ($p) use ($names, &$extraCount) {
            $extraCount += $p['why'] === 'extra' ? 1 : 0;
            return $p + ['name' => $names[$p['user_id']] ?? '?'];
        }, $u['proposed']));
        usort($proposed, fn($a, $b) => $a['priority'] <=> $b['priority'] ?: strcmp($a['name'], $b['name']));
        $out[] = [
            'key' => $k, 'poll_id' => $pid, 'title' => $u['poll']['title'],
            'category' => category_label($u['poll']['category_id']), 'color' => category_color($u['poll']['category_id']),
            'options' => array_map(fn($o) => ['id' => (int)$o['id'], 'date' => $o['date'], 'start' => $o['start_time'], 'end' => $o['end_time']], $u['options']),
            'sessions' => count($u['options']), 'wanted' => $u['wanted'], 'trainees_max' => $u['tmax'],
            'existing' => array_values(array_map(fn($uid, $t) => ['user_id' => $uid, 'name' => $names[$uid] ?? '?', 'trainee' => $t,
                                                                 'priority' => $prio[$uid][$pid] ?? null],
                                                 array_keys($u['assigned']), $u['assigned'])),
            'proposed' => $proposed,
            'missing' => $miss,
            'no_instructor' => $nonTrainees($u) === 0 && $filled($u) > 0,
            'candidates' => count(array_filter(array_keys($prio), fn($uid) => isset($prio[$uid][$pid]))),
        ];
    }
    $withPrimary = array_filter(array_keys($prio), fn($uid) => in_array(1, $prio[$uid], true));
    $without = array_values(array_filter(array_keys($prio), fn($uid) => $people[$uid]['count'] === 0));
    $noPrimary = array_values(array_filter($withPrimary, fn($uid) => !$people[$uid]['primary']));
    $nameList = function (array $ids) use ($names): array {
        $l = array_map(fn($uid) => $names[$uid] ?? '?', $ids);
        sort($l);
        return $l;
    };
    return [
        'units' => $out,
        'summary' => [
            'people' => count($prio),
            'primary_wanted' => count($withPrimary),
            'primary_got' => count($withPrimary) - count($noPrimary),
            'no_primary' => $nameList($noPrimary),
            'without_shift' => $nameList($without),
            'proposed' => array_sum(array_map(fn($u) => count($u['proposed']), $out)),
            'missing' => $missing,
            'extra' => $extraCount,
        ],
    ];
}

/**
 * Gem fordelingen (beregnes igen, så den passer med de nyeste data) og send hver person én mail
 * med sine nye vagter. Returnerer forslaget plus antal mails.
 */
function schedule_allocation_apply(array $s, array $by, bool $allowExtra = true): array
{
    $res = schedule_allocation($s, $allowExtra);
    $trainees = trainee_user_ids();
    $db = db();
    $mine = [];
    $db->beginTransaction();
    try {
        $ins = $db->prepare('INSERT IGNORE INTO assignments (option_id, user_id, as_trainee, assigned_by, created_at) VALUES (?,?,?,?,?)');
        foreach ($res['units'] as $u) {
            if (!$u['proposed']) {
                continue;
            }
            foreach ($u['proposed'] as $p) {
                foreach ($u['options'] as $o) {
                    $ins->execute([$o['id'], $p['user_id'], isset($trainees[$p['user_id']]) ? 1 : 0, $by['id'], now()]);
                }
                $mine[$p['user_id']][] = $u + ['me' => $p];
            }
            foreach ($u['options'] as $o) {
                reset_solo_approval($o['id']);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    foreach (array_unique(array_column($res['units'], 'poll_id')) as $pid) {
        touch_poll((string)$pid);
    }
    $mailed = 0;
    if ($mine) {
        $st = $db->prepare('SELECT * FROM users WHERE id = ?');
        foreach ($mine as $uid => $list) {
            $st->execute([$uid]);
            if (!($u = $st->fetch())) {
                continue;
            }
            $body = "Hej {$u['name']}\n\nVagterne i vagtplanen {$s['name']} er fordelt, og du har fået "
                . (count($list) === 1 ? 'denne vagt' : 'disse ' . count($list) . ' vagter') . ":\n";
            foreach ($list as $x) {
                $body .= "\n• {$x['title']}" . ($x['category'] !== '' && !str_contains($x['title'], $x['category']) ? " ({$x['category']})" : '')
                    . ($x['me']['trainee'] ? ' – som føl' : '') . ' – din ' . $x['me']['priority'] . ". prioritet\n";
                foreach ($x['options'] as $o) {
                    $body .= '  ' . option_label(['date' => $o['date'], 'start_time' => $o['start'], 'end_time' => $o['end'], 'category_id' => null], 'date') . "\n";
                }
                $body .= '  ' . app_url() . '/poll?id=' . rawurlencode((string)$x['poll_id']) . "\n";
            }
            $body .= "\nKan du alligevel ikke, så meld fra på kursets side hurtigst muligt.\n";
            send_mail($u['email'], 'Dine vagter i ' . $s['name'], $body);
            $mailed++;
        }
    }
    return $res + ['mailed' => $mailed];
}
