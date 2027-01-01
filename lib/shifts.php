<?php
declare(strict_types=1);

/*
 * Vagter: afbud, afløsere og bemandingstjek.
 *
 * Alle afbud skal godkendes. Det kan ske på tre måder:
 *  1. En administrator eller koordinator godkender afbuddet.
 *  2. Afbud mindst CANCEL_NOTICE_DAYS dage før tilbydes alle, der kan overtage vagten
 *     (kan se afstemningen, ikke har svaret nej til datoen og ikke har vagten). Den første,
 *     der trykker "Tag vagten", overtager den, og afbuddet er dermed godkendt.
 *  3. Arrangøren fjerner personen fra vagten med "Tildel".
 *
 * bin/cron.php tjekker et antal dage (Indstillinger, standard STAFFING_ALERT_DAYS) før hvert event, om der er nok instruktører
 * (føl tæller ikke – de kan ikke stå alene) og efterlyser ellers hjælpere på Facebook eller
 * advarer administratorer og koordinatorer pr. mail.
 */

/** Fjern en tildeling og sæt brugerens svar på datoen til "nej" */
function remove_assignment(string $pollId, int $oid, int $userId): void
{
    db()->prepare('DELETE FROM assignments WHERE option_id = ? AND user_id = ?')->execute([$oid, $userId]);
    reset_solo_approval($oid);
    db()->prepare('UPDATE votes SET value = 0 WHERE option_id = ? AND participant_id IN
                  (SELECT id FROM participants WHERE poll_id = ? AND user_id = ?)')->execute([$oid, $pollId, $userId]);
}

/** Ændres bemandingen på en vagt, skal en godkendelse af føl/hjælpere alene gives igen */
function reset_solo_approval(int $oid): void
{
    db()->prepare('UPDATE options SET solo_approved_by = NULL, solo_approved_at = NULL WHERE id = ?')->execute([$oid]);
}

/** Dato i afbudsvarsel: er der mindst CANCEL_NOTICE_DAYS dage til? */
function cancellation_in_time(?string $date): bool
{
    return $date === null || $date >= date('Y-m-d', strtotime('+' . CANCEL_NOTICE_DAYS . ' days'));
}

/** Option + afstemning for et afbud */
function cancellation_row(int $id): ?array
{
    $st = db()->prepare('SELECT c.*, o.poll_id, o.date, o.start_time, o.end_time, o.label, o.category_id,
                                u.email, u.name AS user_name
                         FROM assignment_cancellations c JOIN options o ON o.id = c.option_id JOIN users u ON u.id = c.user_id
                         WHERE c.id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Kursus over flere gange, hvor det skal være samme instruktør på alle gangene */
function same_instructor_poll(array $poll): bool
{
    return (int)($poll['same_instructor'] ?? 0) === 1 && (int)($poll['sessions'] ?? 1) > 1;
}

/**
 * Afbud der hører sammen. På et kursus med samme instruktør på alle gange melder man fra hele
 * kurset på én gang: ét ventende afbud pr. gang, som overtages og godkendes samlet.
 * Sorteret efter dato; det første er "hovedafbuddet", som vises og tilbydes.
 */
function cancellation_group(array $c, array $poll): array
{
    if (!same_instructor_poll($poll) || $c['status'] !== 'pending') {
        return [$c];
    }
    $st = db()->prepare("SELECT c.id FROM assignment_cancellations c JOIN options o ON o.id = c.option_id
                         WHERE o.poll_id = ? AND c.user_id = ? AND c.status = 'pending' ORDER BY o.date, o.start_time, c.id");
    $st->execute([$poll['id'], $c['user_id']]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if ($r = cancellation_row((int)$id)) {
            $out[] = $r;
        }
    }
    return $out ?: [$c];
}

/** Er $c det første afbud i sin gruppe (det der vises og tilbydes)? */
function cancellation_is_leader(array $c, array $poll): bool
{
    return (int)cancellation_group($c, $poll)[0]['id'] === (int)$c['id'];
}

/**
 * Kan $user overtage vagten fra afbuddet $c? Returnerer null hvis ja, ellers en begrundelse.
 * På et kursus med samme instruktør skal man kunne overtage alle gangene.
 */
function takeover_block_reason(array $c, array $poll, array $user): ?string
{
    foreach (cancellation_group($c, $poll) as $g) {
        if ($why = takeover_block_one($g, $poll, $user)) {
            return $why;
        }
    }
    return null;
}

/**
 * Kan $user overtage én vagt? Et føl kan kun overtage en føl-plads; en instruktørplads kræver en instruktør.
 */
function takeover_block_one(array $c, array $poll, array $user): ?string
{
    if ($c['status'] !== 'pending' || !(int)$c['offered']) {
        return 'Vagten er ikke længere ledig.';
    }
    if ($c['date'] !== null && $c['date'] < date('Y-m-d')) {
        return 'Vagten er overstået.';
    }
    if ((int)$c['user_id'] === (int)$user['id']) {
        return 'Det er din egen vagt.';
    }
    if (!can_view_poll($poll, $user) || !can_cover_poll($poll, (int)$user['id'])) {
        return 'Du har ikke de instruktørniveauer, kurset kræver.';
    }
    $st = db()->prepare('SELECT 1 FROM assignments WHERE option_id = ? AND user_id = ?');
    $st->execute([$c['option_id'], $user['id']]);
    if ($st->fetchColumn()) {
        return 'Du har allerede vagten.';
    }
    if (!(int)$c['as_trainee'] && is_trainee((int)$user['id'])) {
        return 'Et føl kan ikke overtage en instruktørvagt.';
    }
    $st = db()->prepare('SELECT v.value FROM votes v JOIN participants p ON p.id = v.participant_id
                         WHERE v.option_id = ? AND p.user_id = ?');
    $st->execute([$c['option_id'], $user['id']]);
    $v = $st->fetchColumn();
    if ($v !== false && (int)$v === 0) {
        return 'Du har svaret, at du ikke kan.';
    }
    return null;
}

/** Alle brugere, der skal have besked om, at vagten søger en afløser */
function takeover_candidates(array $c, array $poll): array
{
    $out = [];
    foreach (db()->query('SELECT * FROM users ORDER BY name') as $u) {
        if (takeover_block_reason($c, $poll, $u) === null) {
            $out[] = $u;
        }
    }
    return $out;
}

/** Send besked om en ledig vagt til alle, der kan overtage den. Returnerer antal modtagere. */
function notify_takeover(array $c, array $poll): int
{
    $group = cancellation_group($c, $poll);
    $label = count($group) > 1
        ? 'hele kurset (' . count($group) . ' gange: ' . implode(', ', array_map(fn($g) => option_label($g, $poll['type']), $group)) . ')'
        : option_label($c, $poll['type']);
    $link = app_url() . '/poll?id=' . rawurlencode($poll['id']);
    $n = 0;
    foreach (takeover_candidates($c, $poll) as $u) {
        send_mail($u['email'], 'Ledig vagt: ' . $poll['title'] . ' ' . $label,
            "Hej {$u['name']}\n\n{$c['user_name']} har meldt fra vagten $label i \"{$poll['title']}\""
            . ((int)$c['as_trainee'] ? ' (føl-plads)' : '') . ".\n\n"
            . "Kan du tage vagten? Den første, der trykker \"Tag vagten\", får den:\n$link\n");
        $n++;
    }
    return $n;
}

/** Ledige vagter, som $user kan overtage (til forsiden) */
function open_takeovers_for(array $user): array
{
    $rows = db()->query("SELECT c.id FROM assignment_cancellations c JOIN options o ON o.id = c.option_id
                         WHERE c.status = 'pending' AND c.offered = 1 AND (o.date IS NULL OR o.date >= '" . date('Y-m-d') . "')
                         ORDER BY o.date, o.start_time")->fetchAll(PDO::FETCH_COLUMN);
    $out = [];
    foreach ($rows as $id) {
        $c = cancellation_row((int)$id);
        $poll = $c ? find_poll($c['poll_id']) : null;
        if ($c && $poll && cancellation_is_leader($c, $poll) && takeover_block_reason($c, $poll, $user) === null) {
            $out[] = $c + ['title' => $poll['title'], 'type' => $poll['type'], 'sessions' => count(cancellation_group($c, $poll))];
        }
    }
    return $out;
}

/** Afbud der venter på en administrator eller koordinator (til forsiden) */
function pending_cancellations(): array
{
    $rows = db()->query("SELECT c.id, c.user_id, c.reason, c.created_at, c.offered, u.name, p.id AS poll_id, p.title,
                                p.sessions, p.same_instructor, o.date, o.start_time, o.end_time
                        FROM assignment_cancellations c JOIN users u ON u.id = c.user_id
                        JOIN options o ON o.id = c.option_id JOIN polls p ON p.id = o.poll_id
                        WHERE c.status = 'pending' ORDER BY o.date, o.start_time")->fetchAll();
    // Et afbud fra hele kurset (samme instruktør på alle gange) vises én gang
    $out = [];
    foreach ($rows as $r) {
        $k = same_instructor_poll($r) ? $r['poll_id'] . '|' . $r['user_id'] : 'c' . $r['id'];
        if (isset($out[$k])) {
            $out[$k]['group']++;
        } else {
            $out[$k] = $r + ['group' => 1];
        }
    }
    return array_values($out);
}

/* ------------------------------------------------------------ bemandingstjek */

/** Administratorer og koordinatorer */
function staff_users(): array
{
    return db()->query("SELECT * FROM users WHERE role IN ('admin', 'coordinator') ORDER BY name")->fetchAll();
}

/**
 * Events inden for de næste staffing_alert_days() dage: faste kurser, valgte slutdatoer og datoer,
 * der har (eller har haft) tildelte vagter.
 */
function upcoming_events(): array
{
    $st = db()->prepare("SELECT o.*, p.title, p.location, p.type, p.kind, p.closed, p.final_option_id
        FROM options o JOIN polls p ON p.id = o.poll_id
        WHERE o.date BETWEEN ? AND ?
          AND (p.kind = 'fixed' OR p.final_option_id = o.id OR o.is_final = 1
               OR EXISTS (SELECT 1 FROM assignments a WHERE a.option_id = o.id)
               OR EXISTS (SELECT 1 FROM assignment_cancellations c WHERE c.option_id = o.id))
        ORDER BY o.date, o.start_time");
    $st->execute([date('Y-m-d'), date('Y-m-d', strtotime('+' . staffing_alert_days() . ' days'))]);
    return $st->fetchAll();
}

/**
 * Bemanding på en dato: tildelte, der ikke har et ventende afbud, plus registrerede hjælpere.
 * Føl og hjælpere tæller med, når der også er mindst én instruktør, der ikke er føl. Uden en
 * sådan må føl og hjælpere kun stå alene, hvis de er mindst 2, og en administrator eller
 * koordinator har godkendt det. Uden et ønsket antal kræves mindst én.
 */
function event_staffing(array $o): array
{
    $cat = $o['category_id'] !== null ? (categories_all()[(int)$o['category_id']] ?? null) : null;
    $required = option_targets($o)['instructors_wanted'] ?? 1;
    $st = db()->prepare("SELECT a.user_id FROM assignments a WHERE a.option_id = ? AND a.user_id NOT IN
        (SELECT c.user_id FROM assignment_cancellations c WHERE c.option_id = a.option_id AND c.status = 'pending')");
    $st->execute([$o['id']]);
    $trainees = trainee_user_ids();
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    $nTrainees = count(array_filter($ids, fn($id) => isset($trainees[(int)$id])));
    $nFull = count($ids) - $nTrainees;
    $helpers = $cat && (int)$cat['helpers_allowed'] === 1 ? (int)($o['helpers'] ?? 0) : 0;
    $soloPossible = $nFull === 0 && $nTrainees + $helpers >= 2;
    $soloOk = $soloPossible && !empty($o['solo_approved_at']);
    $instructors = $nFull > 0 || $soloOk ? $nFull + $nTrainees + $helpers : 0;
    return [
        'required' => $required, 'instructors' => $instructors, 'missing' => max(0, $required - $instructors),
        'trainees' => $nTrainees, 'full' => $nFull, 'helpers' => $helpers,
        'solo_possible' => $soloPossible, 'solo_ok' => $soloOk,
        'helpers_allowed' => $cat && (int)$cat['helpers_allowed'] === 1, 'category' => $cat['name'] ?? '',
    ];
}

/** Bemanding til visning for administratorer og koordinatorer */
function event_info(array $o): array
{
    $s = event_staffing($o);
    $by = null;
    if (!empty($o['solo_approved_by'])) {
        $st = db()->prepare('SELECT name FROM users WHERE id = ?');
        $st->execute([$o['solo_approved_by']]);
        $by = $st->fetchColumn() ?: null;
    }
    return $s + ['solo_approved_by' => $by, 'solo_approved_at' => $o['solo_approved_at'] ?? null];
}

/* --------------------------------------------------------------------- Facebook */

/** Standardtekst til efterlysning af hjælpere. Pladsholdere: se FACEBOOK_PLACEHOLDERS. */
const FACEBOOK_DEFAULT_MESSAGE = "🧗 Vi mangler hjælpere med sikringskursus!\n\nKursus {tidspunkt}{, sted}.\nVi mangler {antal_tekst}. "
    . "Har du sikringskursus og lyst til at give en hånd med, så skriv til os her på siden. Tak! 💪";

const FACEBOOK_PLACEHOLDERS = [
    '{titel}' => 'afstemningens titel', '{kursus}' => 'kursustypen, fx K1', '{tidspunkt}' => 'dato og tidsrum',
    '{sted}' => 'stedet', '{, sted}' => 'komma + stedet (intet, hvis der ikke er et sted)',
    '{antal}' => 'antal manglende', '{antal_tekst}' => '"1 hjælper" / "2 hjælpere"', '{klub}' => 'klubbens navn',
];

/** Antal dage før et kursus, bemandingen tjekkes (klubbens indstilling, ellers STAFFING_ALERT_DAYS) */
function staffing_alert_days(): int
{
    $d = (int)setting('staffing_alert_days', (string)STAFFING_ALERT_DAYS);
    return max(1, min(30, $d));
}

/** Klubbens Facebook-opsætning. Token og app-hemmelighed ligger krypteret i klubbens database. */
function fb_config(): array
{
    $dec = function (string $k): string {
        $v = setting($k);
        try {
            return $v !== '' ? decrypt_secret($v) : '';
        } catch (Throwable $e) {
            error_log('[klatremusen] kan ikke dekryptere ' . $k . ': ' . $e->getMessage());
            return '';
        }
    };
    $pageId = setting('facebook_page_id', FACEBOOK_PAGE_ID);
    $token = $dec('facebook_page_token_enc') ?: FACEBOOK_PAGE_TOKEN;
    $enabled = setting('facebook_enabled');
    return [
        // Ikke valgt endnu: slået til, hvis siden er sat op
        'enabled' => $enabled === '' ? ($pageId !== '' && $token !== '') : $enabled === '1',
        'page_id' => $pageId, 'token' => $token, 'page_name' => setting('facebook_page_name'),
        'app_id' => setting('facebook_app_id'), 'app_secret' => $dec('facebook_app_secret_enc'),
        'message' => setting('facebook_message') ?: FACEBOOK_DEFAULT_MESSAGE,
    ];
}

/** Kald Graph API. Returnerer [http-status, json|null]. Med app-hemmelighed signeres kaldet (appsecret_proof). */
function fb_graph(string $method, string $path, array $params, ?array $cfg = null): array
{
    $cfg ??= fb_config();
    if (isset($params['access_token']) && $cfg['app_secret'] !== '') {
        $params['appsecret_proof'] = hash_hmac('sha256', $params['access_token'], $cfg['app_secret']);
    }
    $url = rtrim(FACEBOOK_GRAPH_URL, '/') . '/' . ltrim($path, '/');
    $http = ['method' => $method, 'timeout' => 20, 'ignore_errors' => true];
    if ($method === 'GET') {
        $url .= '?' . http_build_query($params);
    } else {
        $http['header'] = "Content-Type: application/x-www-form-urlencoded\r\n";
        $http['content'] = http_build_query($params);
    }
    $res = @file_get_contents($url, false, stream_context_create(['http' => $http]));
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int)$m[1];
        }
    }
    $json = is_string($res) ? json_decode($res, true) : null;
    return [$status, is_array($json) ? $json : null];
}

function fb_error(?array $json): string
{
    return 'Facebook-fejl: ' . ($json['error']['message'] ?? 'Intet svar fra Facebook');
}

/** Teksten til en efterlysning ud fra klubbens skabelon */
function facebook_message(array $o, array $s, ?string $template = null): string
{
    $place = trim((string)($o['location'] ?? ''));
    $n = (int)$s['missing'];
    return strtr($template ?? fb_config()['message'], [
        '{titel}' => (string)$o['title'], '{kursus}' => (string)$s['category'], '{tidspunkt}' => event_when($o),
        '{sted}' => $place, '{, sted}' => $place !== '' ? ', ' . $place : '',
        '{antal}' => (string)$n, '{antal_tekst}' => $n . ($n === 1 ? ' hjælper' : ' hjælpere'), '{klub}' => club_name(),
    ]);
}

/** Opslag på klubbens Facebook-side. Returnerer [ok, detalje]. */
function facebook_post(string $message): array
{
    $cfg = fb_config();
    if ($cfg['page_id'] === '' || $cfg['token'] === '') {
        return [false, 'Facebook er ikke sat op (side-id og sideadgangstoken under Indstillinger).'];
    }
    [, $json] = fb_graph('POST', rawurlencode($cfg['page_id']) . '/feed', ['message' => $message, 'access_token' => $cfg['token']], $cfg);
    if (isset($json['id'])) {
        return [true, 'Opslag ' . $json['id']];
    }
    return [false, fb_error($json)];
}

/** Tjek at side-id og token virker. Returnerer [ok, sidens navn eller fejl]. */
function facebook_test(): array
{
    $cfg = fb_config();
    if ($cfg['page_id'] === '' || $cfg['token'] === '') {
        return [false, 'Udfyld side-id og sideadgangstoken først.'];
    }
    [, $json] = fb_graph('GET', rawurlencode($cfg['page_id']), ['fields' => 'id,name', 'access_token' => $cfg['token']], $cfg);
    if (isset($json['id'])) {
        $name = (string)($json['name'] ?? $json['id']);
        setting_set('facebook_page_name', $name);
        return [true, $name];
    }
    return [false, fb_error($json)];
}

/**
 * Lav et sideadgangstoken, der ikke udløber, ud fra et kortvarigt brugertoken (fx fra Graph API
 * Explorer). Kræver app-id og app-hemmelighed. Returnerer [ok, besked].
 */
function facebook_exchange_token(string $userToken): array
{
    $cfg = fb_config();
    if ($cfg['app_id'] === '' || $cfg['app_secret'] === '' || $cfg['page_id'] === '') {
        return [false, 'Udfyld side-id, app-id og app-hemmelighed først.'];
    }
    [, $json] = fb_graph('GET', 'oauth/access_token', ['grant_type' => 'fb_exchange_token', 'client_id' => $cfg['app_id'],
        'client_secret' => $cfg['app_secret'], 'fb_exchange_token' => $userToken], $cfg);
    if (empty($json['access_token'])) {
        return [false, fb_error($json)];
    }
    // Et sidetoken hentet med et langtidsbrugertoken udløber ikke
    [, $page] = fb_graph('GET', rawurlencode($cfg['page_id']), ['fields' => 'id,name,access_token', 'access_token' => $json['access_token']], $cfg);
    if (empty($page['access_token'])) {
        return [false, isset($page['error']) ? fb_error($page)
            : 'Brugeren er ikke administrator af siden, eller tokenet mangler tilladelsen pages_manage_posts.'];
    }
    setting_set('facebook_page_token_enc', encrypt_secret((string)$page['access_token']));
    setting_set('facebook_page_name', (string)($page['name'] ?? $cfg['page_id']));
    return [true, (string)($page['name'] ?? $cfg['page_id'])];
}

function event_when(array $o): string
{
    return option_label($o, $o['type'] ?? 'date');
}

/**
 * Tjek bemandingen på kommende events og send efterlysning/advarsel én gang pr. event.
 * Bliver et event fuldt bemandet igen, nulstilles det, så et nyt frafald giver en ny besked.
 * Returnerer en liste med, hvad der blev gjort.
 */
function check_staffing(): array
{
    expire_trainees();
    $fbOn = fb_config()['enabled'];
    $log = [];
    $alerted = [];
    foreach (db()->query('SELECT option_id FROM staffing_alerts') as $r) {
        $alerted[(int)$r['option_id']] = true;
    }
    foreach (upcoming_events() as $o) {
        $oid = (int)$o['id'];
        $s = event_staffing($o);
        if ($s['missing'] === 0) {
            if (isset($alerted[$oid])) {
                db()->prepare('DELETE FROM staffing_alerts WHERE option_id = ?')->execute([$oid]);
                $log[] = "OK igen: {$o['title']} " . event_when($o);
            }
            continue;
        }
        if (isset($alerted[$oid])) {
            continue;
        }
        $when = event_when($o);
        $link = app_url() . '/poll?id=' . rawurlencode($o['poll_id']);
        $channel = 'mail';
        $ok = false;
        $detail = '';
        $canPost = $s['helpers_allowed'] && $s['full'] > 0;
        if ($canPost && $fbOn) {
            $channel = 'facebook';
            $msg = facebook_message($o, $s);
            [$ok, $detail] = facebook_post($msg);
            $note = $ok ? "Der er lagt en efterlysning af hjælpere på klubbens Facebook-side.\n\n"
                : "Efterlysningen kunne IKKE lægges på Facebook ($detail).\nDel venligst denne tekst manuelt:\n\n---\n$msg\n---\n\n";
            foreach (staff_users() as $u) {
                send_mail($u['email'], ($ok ? 'Hjælpere efterlyst: ' : 'Mangler instruktører: ') . $o['title'] . ' ' . $when,
                    "Hej {$u['name']}\n\n\"{$o['title']}\" $when har kun {$s['instructors']} af {$s['required']} på vagten"
                    . ($s['full'] === 0 && $s['trainees'] > 0 ? ' – der er kun føl, og et føl kan ikke stå alene' : '') . ".\n\n"
                    . $note . "Afstemningen: $link\n");
            }
        } else {
            foreach (staff_users() as $u) {
                $ok = send_mail($u['email'], 'Advarsel – mangler instruktører: ' . $o['title'] . ' ' . $when,
                    "Hej {$u['name']}\n\nADVARSEL: \"{$o['title']}\" $when har kun {$s['instructors']} af {$s['required']} "
                    . "på vagten.\n"
                    . ($s['full'] === 0
                        ? "Der er ingen instruktør, der ikke er føl. Føl og hjælpere må kun stå alene, hvis de er mindst 2, og en "
                          . "administrator eller koordinator har godkendt det" . ($s['solo_possible'] ? ' – det kan gøres under Bemanding på afstemningen' : '')
                          . ".\n" . ($s['helpers_allowed'] ? "Der efterlyses derfor ikke hjælpere på Facebook, før der er en instruktør.\n" : '')
                        : ($canPost
                            ? "Facebook-opslag er slået fra under Indstillinger. Del evt. selv denne efterlysning:\n\n---\n" . facebook_message($o, $s) . "\n---\n"
                            : "Kurset tillader ikke hjælpere, så der skal findes instruktører.\n"))
                    . "\n"
                    . "Tildel vagter her: $link\n") || $ok;
            }
            $detail = $ok ? 'Advarsel sendt pr. mail' : (MAIL_FROM === '' ? 'Mail kunne ikke sendes (MAIL_FROM er ikke sat)' : 'Mail kunne ikke sendes: ' . mb_substr(mail_last_error() ?: 'se fejlloggen', 0, 200));
        }
        db()->prepare('REPLACE INTO staffing_alerts (option_id, channel, ok, missing, detail, sent_at) VALUES (?,?,?,?,?,?)')
            ->execute([$oid, $channel, $ok ? 1 : 0, $s['missing'], $detail, now()]);
        $log[] = ($channel === 'facebook' ? 'Facebook' : 'Mail') . ($ok ? '' : ' (fejl)') . ": {$o['title']} $when – mangler {$s['missing']} – $detail";
    }
    return $log;
}

/**
 * Bemandingstjekket for alle aktive klubber (eller kun én). Bruges af bin/cron.php og cron-URL'en.
 * @param callable(string):void $log
 */
function run_staffing_all(?string $only, callable $log): void
{
    each_installation(function (array $inst) use ($only, $log) {
        if ($only !== null && $inst['slug'] !== $only) {
            return;
        }
        foreach (check_staffing() as $line) {
            $log('[' . $inst['slug'] . '] ' . $line);
        }
    });
}
