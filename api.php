<?php
declare(strict_types=1);

// Advarsler og fejl må aldrig blandes ind i JSON-svaret (så ville browseren vise
// "Kunne ikke kontakte serveren"). De skrives i fejlloggen – og med APP_DEBUG i feltet "debug".
const KM_JSON_API = true;
ini_set('display_errors', '0');
ob_start();
register_shutdown_function(static function (): void {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        $debug = defined('APP_DEBUG') && APP_DEBUG;
        echo json_encode(['ok' => false, 'error' => $debug ? 'Serverfejl: ' . $err['message'] . ' (' . basename($err['file']) . ':' . $err['line'] . ')'
            : 'Der opstod en serverfejl. Prøv igen.'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
});

require __DIR__ . '/lib/bootstrap.php';
ini_set('display_errors', '0');   // errors.php slår det til med APP_DEBUG – aldrig midt i JSON
km_collect_warnings();
require __DIR__ . '/lib/webauthn.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/*
 * Handling => krævet login-tilstand:
 *   ok      – fuldt logget ind (inkl. 2FA for administratorer/koordinatorer)
 *   verify  – adgangskode OK, mangler andet trin
 *   enroll  – fuldt logget ind ELLER mangler at registrere første sikkerhedsnøgle
 */
const ACTIONS = [
    'get_poll' => 'ok', 'create_poll' => 'ok', 'update_poll' => 'ok', 'add_options' => 'ok',
    'delete_option' => 'ok', 'update_option' => 'ok',
    // instruktørniveauer og kursuskategorier (læses af koordinatorer og administratorer, rettes kun af administratorer)
    'levels_list' => 'staff', 'level_save' => 'admin', 'level_delete' => 'admin',
    'categories_list' => 'staff', 'category_save' => 'admin', 'category_delete' => 'admin',
    'schedules_list' => 'staff', 'schedule_create' => 'staff', 'schedule_delete' => 'staff', 'check_conflicts' => 'staff',
    'poll_publish' => 'staff', 'schedule_publish' => 'staff', 'schedule_deadlines_set' => 'staff', 'schedule_allocate' => 'staff',
    'single_list' => 'staff', 'single_allocate' => 'staff',
    'schedule_priorities_get' => 'ok', 'schedule_priorities_save' => 'ok',
    'user_levels_set' => 'admin', 'user_trainee_set' => 'admin', 'assign_set' => 'ok', 'assign_cancel' => 'ok', 'cancel_decide' => 'staff', 'event_staff_set' => 'staff', 'cancel_takeover' => 'ok', 'save_vote' => 'ok', 'delete_participant' => 'ok', 'add_comment' => 'ok',
    'delete_comment' => 'ok', 'close_poll' => 'ok', 'reopen_poll' => 'ok', 'delete_poll' => 'ok',
    // konto
    'account_get' => 'enroll', 'account_update' => 'ok', 'account_password' => 'ok',
    'key_register_options' => 'enroll', 'key_register' => 'enroll', 'key_delete' => 'ok',
    'codes_regenerate' => 'ok',
    // andet login-trin
    'mfa_options' => 'verify', 'mfa_verify_key' => 'verify', 'mfa_verify_code' => 'verify',
    // login med passkey alene (uden adgangskode)
    'passkey_login_options' => 'guest', 'passkey_login' => 'guest',
    // brugeradministration (kun administratorer)
    'users_list' => 'admin', 'invite_user' => 'admin', 'invite_renew' => 'admin', 'invite_revoke' => 'admin',
    'signup_link_create' => 'admin', 'signup_link_revoke' => 'admin', 'signup_approve' => 'admin', 'signup_reject' => 'admin',
    'user_update' => 'admin', 'user_delete' => 'admin', 'user_reset_password' => 'admin', 'user_reset_mfa' => 'admin',
];

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = (string)($_GET['action'] ?? '');
    if (!isset(ACTIONS[$action])) {
        throw new ApiError('Ukendt handling', 400);
    }
    if ($action === 'get_poll') {
        $in = $_GET;
    } else {
        if ($method !== 'POST') {
            throw new ApiError('Metoden er ikke tilladt', 405);
        }
        $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!hash_equals(csrf_token(), $token)) {
            throw new ApiError('Din session er udløbet. Genindlæs siden og prøv igen.', 419);
        }
        $in = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($in)) {
            throw new ApiError('Ugyldige data', 400);
        }
    }

    $user = session_user();
    $state = auth_state($user);
    $need = ACTIONS[$action];
    $allowed = match ($need) {
        'ok'     => $state === 'ok',
        'admin'  => $state === 'ok' && is_site_admin($user),
        'staff'  => $state === 'ok' && is_staff($user),
        'verify' => $state === 'verify',
        'enroll' => $state === 'ok' || $state === 'enroll',
        'guest'  => true,
    };
    if (!$allowed) {
        if ($state === 'none') {
            throw new ApiError('Du er ikke logget ind. Genindlæs siden og log ind.', 401);
        }
        if ($state === 'verify') {
            throw new ApiError('Bekræft først dit login med sikkerhedsnøgle eller backup-kode.', 401);
        }
        if ($state === 'enroll') {
            throw new ApiError('Registrér først en sikkerhedsnøgle under "Min konto".', 403);
        }
        throw new ApiError('Du har ikke adgang til denne handling.', 403);
    }

    // Global administrator i support-session: læseadgang, og skriveadgang kun når klubben har godkendt det
    if (is_support($user)) {
        support_check_action($user, $action);
    }

    $result = ('action_' . $action)($in, $user);
    api_respond(['ok' => true] + $result);
} catch (ApiError $e) {
    http_response_code($e->getCode());
    $hint = $e->getCode() === 403 && ($state ?? '') === 'ok' && can_elevate_further($user ?? null)
        ? ' Dine udvidede rettigheder er ikke aktive. Aktivér dem (fx i en ny fane, så du ikke mister noget her), og prøv igen.' : '';
    api_respond(['ok' => false, 'error' => $e->getMessage() . $hint]);
} catch (Throwable $e) {
    error_log('[klatremusen] ' . $e);
    http_response_code(500);
    api_respond(['ok' => false, 'error' => km_server_error_message($e)] + km_debug_fields($e));
}

/**
 * Send JSON-svaret. Uønsket output (fx en PHP-advarsel) kasseres, og ugyldige tegn i ældre
 * data erstattes, så svaret altid kan læses af browseren.
 */
function api_respond(array $data): void
{
    $stray = '';
    while (ob_get_level() > 0) {
        $stray .= (string)ob_get_clean();
    }
    if (trim($stray) !== '') {
        error_log('[klatremusen] uventet output i API-svar: ' . substr($stray, 0, 500));
        if (APP_DEBUG) {
            $data['debug_output'] = mb_substr(trim($stray), 0, 4000);   // fx PHP-advarsler
        }
    }
    $data += km_debug_fields();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        error_log('[klatremusen] json_encode fejlede: ' . json_last_error_msg());
        http_response_code(500);
        $json = '{"ok":false,"error":"Der opstod en serverfejl. Prøv igen."}';
    }
    echo $json;
}

/* ---------------------------------------------------------------- helpers */

function in_str(array $in, string $key, int $max, string $label, bool $required = false): string
{
    $v = $in[$key] ?? '';
    $v = is_scalar($v) ? trim((string)$v) : '';
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    if ($required && $v === '') {
        throw new ApiError("$label skal udfyldes", 422);
    }
    if (mb_strlen($v) > $max) {
        throw new ApiError("$label er for lang (maks. $max tegn)", 422);
    }
    return $v;
}

function in_bool(array $in, string $key): int
{
    return !empty($in[$key]) && $in[$key] !== 'false' ? 1 : 0;
}

/** Hent afstemningen og tjek, at brugeren må se den (almindelige brugere skal kunne dække alle datoer) */
function load_poll_for(array $in, array $user, string $key = 'poll_id'): array
{
    $poll = load_poll($in, $key);
    if (!can_view_poll($poll, $user)) {
        throw new ApiError('Du har ikke de instruktørniveauer, som denne afstemning kræver.', 403);
    }
    return $poll;
}

function load_poll(array $in, string $key = 'poll_id'): array
{
    $poll = find_poll((string)($in[$key] ?? ''));
    if (!$poll) {
        throw new ApiError('Afstemningen findes ikke (længere).', 404);
    }
    return $poll;
}

function require_manage(array $poll, array $user): void
{
    if (!can_manage_poll($poll, $user)) {
        throw new ApiError('Kun arrangøren eller en administrator kan gøre dette.', 403);
    }
}

function user_name_by_id(?int $id): ?string
{
    if ($id === null) {
        return null;
    }
    $st = db()->prepare('SELECT name FROM users WHERE id = ?');
    $st->execute([$id]);
    return $st->fetchColumn() ?: null;
}

function find_user(int $id): array
{
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    $u = $st->fetch();
    if (!$u) {
        throw new ApiError('Brugeren findes ikke.', 404);
    }
    return $u;
}

function valid_date(string $d): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
        return false;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

function valid_time(string $t): bool
{
    return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
}

function parse_settings(array $in): array
{
    $limit = null;
    if (isset($in['limit_per_option']) && $in['limit_per_option'] !== '' && $in['limit_per_option'] !== null) {
        $limit = filter_var($in['limit_per_option'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        if ($limit === false) {
            throw new ApiError('Maks. antal pr. mulighed skal være et tal på mindst 1', 422);
        }
    }
    // Alle afstemninger skal have en svarfrist og en dato for tildeling af vagter
    $deadline = in_str($in, 'deadline', 16, 'Svarfrist');
    if ($deadline === '') {
        throw new ApiError('Angiv en sidste svarfrist.', 422);
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $deadline);
    if ($d === false || $d->format('Y-m-d\TH:i') !== $deadline) {
        throw new ApiError('Svarfristen er ugyldig', 422);
    }
    $assign = in_str($in, 'assign_date', 10, 'Tildelingsdato');
    if ($assign === '') {
        throw new ApiError('Angiv en dato for tildeling af vagter.', 422);
    }
    if (!valid_date($assign)) {
        throw new ApiError('Datoen for tildeling af vagter er ugyldig', 422);
    }
    if ($assign < substr($deadline, 0, 10)) {
        throw new ApiError('Vagterne kan ikke tildeles før svarfristen.', 422);
    }
    return [
        'allow_maybe'      => in_bool($in, 'allow_maybe'),
        'hide_results'     => in_bool($in, 'hide_results'),
        'limit_per_option' => $limit,
        'deadline'         => $deadline,
        'assign_date'      => $assign,
    ];
}

/** Validerer og normaliserer en liste af muligheder. */
function normalize_options(string $type, $raw, array $existing = []): array
{
    if (!is_array($raw)) {
        throw new ApiError('Ugyldige muligheder', 422);
    }
    $seen = [];
    foreach ($existing as $o) {
        $seen[$type === 'date'
            ? $o['date'] . '|' . $o['start_time'] . '|' . $o['end_time'] . '|' . $o['category_id']
            : mb_strtolower($o['label'])] = true;
    }
    $out = [];
    foreach ($raw as $o) {
        if (!is_array($o)) {
            continue;
        }
        if ($type === 'date') {
            $d = trim((string)($o['date'] ?? ''));
            $s = trim((string)($o['start'] ?? ''));
            $e = trim((string)($o['end'] ?? ''));
            if (!valid_date($d)) {
                throw new ApiError('Ugyldig dato: ' . mb_substr($d, 0, 20), 422);
            }
            if (($s !== '' && !valid_time($s)) || ($e !== '' && !valid_time($e))) {
                throw new ApiError('Ugyldigt tidspunkt (brug TT:MM)', 422);
            }
            if ($s !== '' && $e !== '' && $e <= $s) {
                throw new ApiError("Sluttidspunktet skal være efter starttidspunktet ({$s}–{$e})", 422);
            }
            $cat = in_category($o);
            // Tidsrum eller hele dagen (kun kursustyper uden standard); uden noget bruges standarden
            [$s, $e] = array_map('strval', course_times($cat, $s, $e, !empty($o['all_day']) && $o['all_day'] !== 'false'));
            $k = $d . '|' . $s . '|' . $e . '|' . $cat;
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = ['label' => '', 'date' => $d, 'start' => $s ?: null, 'end' => $e ?: null, 'category' => $cat];
        } else {
            $l = trim(preg_replace('/\s+/u', ' ', (string)($o['label'] ?? '')) ?? '');
            if ($l === '') {
                continue;
            }
            if (mb_strlen($l) > 200) {
                throw new ApiError('En mulighed er for lang (maks. 200 tegn)', 422);
            }
            $k = mb_strtolower($l);
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = ['label' => $l, 'date' => null, 'start' => null, 'end' => null, 'category' => null];
        }
    }
    if (count($existing) + count($out) > 150) {
        throw new ApiError('Der kan højst være 150 muligheder', 422);
    }
    return $out;
}

/** Hold for en dato: '' / null = intet hold, ellers id på en kursuskategori */
function in_category(array $o): ?int
{
    $c = (string)($o['category'] ?? '');
    if ($c === '') {
        return null;
    }
    if (!ctype_digit($c) || !isset(categories_all()[(int)$c])) {
        throw new ApiError('Ukendt kursuskategori', 422);
    }
    return (int)$c;
}

function insert_options(string $pollId, array $opts, int $startPos = 0): void
{
    $st = db()->prepare('INSERT INTO options (poll_id, position, label, date, start_time, end_time, category_id) VALUES (?,?,?,?,?,?,?)');
    foreach ($opts as $i => $o) {
        $st->execute([$pollId, $startPos + $i, $o['label'], $o['date'], $o['start'], $o['end'], $o['category']]);
    }
}

function touch_poll(string $id): void
{
    db()->prepare('UPDATE polls SET updated_at = ? WHERE id = ?')->execute([now(), $id]);
}

function own_participant(array $poll, array $user): ?array
{
    $st = db()->prepare('SELECT * FROM participants WHERE poll_id = ? AND user_id = ?');
    $st->execute([$poll['id'], $user['id']]);
    return $st->fetch() ?: null;
}

function str_email(array $in): string
{
    $email = mb_strtolower(in_str($in, 'email', 254, 'E-mail', true));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new ApiError('E-mailadressen er ugyldig', 422);
    }
    return $email;
}

function in_role(array $in): string
{
    $role = (string)($in['role'] ?? '');
    if (!isset(ROLES[$role])) {
        throw new ApiError('Ugyldig rolle', 422);
    }
    return $role;
}

/* ================================================================ afstemninger */

function action_get_poll(array $in, array $user): array
{
    $poll = load_poll_for($in, $user, 'id');
    $manage = can_manage_poll($poll, $user);
    $own = own_participant($poll, $user);
    $hidden = (bool)$poll['hide_results'] && !$manage && !can_assign_shifts($user);   // svarene skal ses for at kunne tildele
    $db = db();

    $options = fetch_options($poll);
    $trainees = trainee_user_ids();

    $st = $db->prepare('SELECT p.id, COALESCE(u.name, p.name) AS name, p.user_id, p.updated_at
                        FROM participants p LEFT JOIN users u ON u.id = p.user_id
                        WHERE p.poll_id = ? ORDER BY p.created_at, p.id');
    $st->execute([$poll['id']]);
    $participants = [];
    foreach ($st->fetchAll() as $p) {
        $participants[(int)$p['id']] = [
            'id' => (int)$p['id'], 'name' => $p['name'], 'user_id' => $p['user_id'] !== null ? (int)$p['user_id'] : null,
            'updated_at' => $p['updated_at'], 'votes' => new stdClass(),
            'trainee' => $p['user_id'] !== null && isset($trainees[(int)$p['user_id']]),
        ];
    }

    $st = $db->prepare('SELECT v.participant_id, v.option_id, v.value FROM votes v
                        JOIN participants p ON p.id = v.participant_id WHERE p.poll_id = ?');
    $st->execute([$poll['id']]);
    $yes = $maybe = $yesT = [];
    foreach ($st->fetchAll() as $v) {
        $oid = (int)$v['option_id'];
        $val = (int)$v['value'];
        $participants[(int)$v['participant_id']]['votes']->{$oid} = $val;
        if ($val === 2) {
            $yes[$oid] = ($yes[$oid] ?? 0) + 1;
            if ($participants[(int)$v['participant_id']]['trainee']) {
                $yesT[$oid] = ($yesT[$oid] ?? 0) + 1;
            }
        } elseif ($val === 1) {
            $maybe[$oid] = ($maybe[$oid] ?? 0) + 1;
        }
    }

    // Tildelte instruktører og føl pr. dato. Er resultaterne skjult, ser man kun sin egen tildeling.
    $assigned = [];
    $st = $db->prepare('SELECT a.option_id, a.user_id, u.name FROM assignments a
                        JOIN options o ON o.id = a.option_id JOIN users u ON u.id = a.user_id
                        WHERE o.poll_id = ? ORDER BY u.name');
    $st->execute([$poll['id']]);
    foreach ($st->fetchAll() as $a) {
        if ($hidden && (int)$a['user_id'] !== (int)$user['id']) {
            continue;
        }
        $assigned[(int)$a['option_id']][] = [
            'user_id' => (int)$a['user_id'], 'name' => $a['name'], 'trainee' => isset($trainees[(int)$a['user_id']]),
        ];
    }

    // Afbud: arrangøren og ansatte ser alle, den enkelte kun sine egne
    $cancelled = [];
    $staff = $manage || is_staff($user);
    $st = $db->prepare('SELECT c.id, c.option_id, c.user_id, c.reason, c.created_at, c.as_trainee, c.status, c.decided_at, u.name,
                               c.offered, d.name AS decided_by, r.name AS replaced_by FROM assignment_cancellations c
                        LEFT JOIN users d ON d.id = c.decided_by LEFT JOIN users r ON r.id = c.replaced_by
                        JOIN options o ON o.id = c.option_id JOIN users u ON u.id = c.user_id
                        WHERE o.poll_id = ? ORDER BY c.created_at');
    $st->execute([$poll['id']]);
    $takeovers = [];
    foreach ($st->fetchAll() as $c) {
        // Ledige vagter, som den indloggede kan overtage
        if ($c['status'] === 'pending' && (int)$c['offered']) {
            $full = cancellation_row((int)$c['id']);
            // Afbud fra hele kurset (samme instruktør) tilbydes samlet ved første gang
            if ($full && cancellation_is_leader($full, $poll) && takeover_block_reason($full, $poll, $user) === null) {
                $takeovers[(int)$c['option_id']][] = ['id' => (int)$c['id'], 'name' => $c['name'], 'trainee' => (bool)$c['as_trainee'],
                                                      'sessions' => count(cancellation_group($full, $poll))];
            }
        }
        if (!$staff && (int)$c['user_id'] !== (int)$user['id']) {
            continue;
        }
        $cancelled[(int)$c['option_id']][] = [
            'id' => (int)$c['id'], 'user_id' => (int)$c['user_id'], 'name' => $c['name'], 'reason' => $c['reason'],
            'created_at' => $c['created_at'], 'trainee' => (bool)$c['as_trainee'], 'status' => $c['status'],
            'decided_by' => $c['decided_by'], 'decided_at' => $c['decided_at'],
            'offered' => (bool)$c['offered'], 'replaced_by' => $c['replaced_by'],
        ];
    }

    $alerts = [];
    if ($staff) {
        $st = $db->prepare('SELECT a.* FROM staffing_alerts a JOIN options o ON o.id = a.option_id WHERE o.poll_id = ?');
        $st->execute([$poll['id']]);
        foreach ($st->fetchAll() as $a) {
            $alerts[(int)$a['option_id']] = ['channel' => $a['channel'], 'ok' => (bool)$a['ok'], 'missing' => (int)$a['missing'],
                                             'detail' => $a['detail'], 'sent_at' => $a['sent_at']];
        }
    }

    $limit = $poll['limit_per_option'] !== null ? (int)$poll['limit_per_option'] : null;
    $cats = categories_all();
    $optOut = [];
    foreach ($options as $o) {
        $oid = (int)$o['id'];
        $tg = option_targets($o);
        $tMax = $tg['trainees_max'];
        $optOut[] = [
            'id'    => $oid,
            'label' => $o['label'],
            'date'  => $o['date'],
            'start' => $o['start_time'],
            'end'   => $o['end_time'],
            'final' => option_is_final($poll, $o),
            'category'       => $o['category_id'] !== null ? (int)$o['category_id'] : null,
            'category_label' => category_label($o['category_id']),
            'category_color' => category_color($o['category_id']),
            'yes'   => $hidden ? null : ($yes[$oid] ?? 0),
            'maybe' => $hidden ? null : ($maybe[$oid] ?? 0),
            'full'  => $limit !== null && ($yes[$oid] ?? 0) >= $limit,
            'instructors_wanted' => $tg['instructors_wanted'],
            'trainees_max'       => $tMax,
            'own_wanted'         => $tg['own_wanted'],
            'own_max'            => $tg['own_max'],
            'cat_wanted'         => $tg['cat_wanted'],
            'cat_max'            => $tg['cat_max'],
            'yes_trainees'       => $hidden ? null : ($yesT[$oid] ?? 0),
            'trainees_full'      => $tMax !== null && ($yesT[$oid] ?? 0) >= $tMax,
            'assigned'           => $assigned[$oid] ?? [],
            'cancellations'      => $cancelled[$oid] ?? [],
            'takeovers'          => $takeovers[$oid] ?? [],
            'staffing_alert'     => $alerts[$oid] ?? null,
            'helpers'            => (int)$o['helpers'],
            'event'              => $staff ? event_info($o) : null,
            'past'               => $o['date'] !== null && $o['date'] < date('Y-m-d'),
        ];
    }

    // Faste kurser i en vagtplan: svaret er en prioritet (1 = primær)
    $prioMode = $poll['kind'] === 'fixed' && $poll['schedule_id'] !== null;
    $myPrio = null;
    $myCount = 0;
    if ($prioMode) {
        $pp = poll_priorities($poll['id']);
        foreach ($participants as &$pt) {
            $pt['priority'] = $pt['user_id'] !== null ? ($pp[$pt['user_id']] ?? null) : null;
        }
        unset($pt);
        $mine = user_priorities((int)$poll['schedule_id'], (int)$user['id']);
        $myPrio = $mine[$poll['id']] ?? null;
        $myCount = count($mine);
    }
    $participants = array_values($participants);
    if ($hidden) {
        $participants = array_values(array_filter($participants, fn($p) => $own && $p['id'] === (int)$own['id']));
    }

    $st = $db->prepare('SELECT c.id, COALESCE(u.name, c.name) AS name, c.body, c.created_at, c.user_id
                        FROM comments c LEFT JOIN users u ON u.id = c.user_id
                        WHERE c.poll_id = ? ORDER BY c.created_at, c.id');
    $st->execute([$poll['id']]);
    $comments = array_map(fn($c) => [
        'id' => (int)$c['id'], 'name' => $c['name'], 'body' => $c['body'], 'created_at' => $c['created_at'],
        'can_delete' => $manage || (int)$c['user_id'] === (int)$user['id'],
    ], $st->fetchAll());

    $owner = '';
    if ($poll['owner_id'] !== null) {
        $st = $db->prepare('SELECT name FROM users WHERE id = ?');
        $st->execute([$poll['owner_id']]);
        $owner = (string)$st->fetchColumn();
    }

    $schedule = null;
    if ($poll['schedule_id'] !== null) {
        $st = $db->prepare('SELECT id, name, deadline, assign_date, start_date, end_date FROM schedules WHERE id = ?');
        $st->execute([$poll['schedule_id']]);
        if ($r = $st->fetch()) {
            $schedule = ['id' => (int)$r['id'], 'name' => $r['name'], 'deadline' => $r['deadline'], 'assign_date' => $r['assign_date'],
                         'start' => $r['start_date'], 'end' => $r['end_date']];
        }
    }

    $passed = deadline_passed($poll);
    return [
        'poll' => [
            'id'               => $poll['id'],
            'title'            => $poll['title'],
            'description'      => $poll['description'],
            'location'         => $poll['location'],
            'author_name'      => $poll['author_name'] !== '' ? $poll['author_name'] : $owner,
            'type'             => $poll['type'],
            'kind'             => $poll['kind'],
            'kind_label'       => $poll['kind'] !== null ? (POLL_KINDS[$poll['kind']] ?? null) : null,
            'category_id'      => $poll['category_id'] !== null ? (int)$poll['category_id'] : null,
            'category_label'   => category_label($poll['category_id']),
            'category_color'   => category_color($poll['category_id']),
            'schedule'         => $schedule,
            'assign_date'      => $poll['assign_date'],
            'sessions'         => (int)$poll['sessions'],
            'same_instructor'  => same_instructor_poll($poll),
            'published_at'     => $poll['published_at'],
            'published_by'     => user_name_by_id($poll['published_by'] !== null ? (int)$poll['published_by'] : null),
            'allow_maybe'      => (bool)$poll['allow_maybe'],
            'hide_results'     => (bool)$poll['hide_results'],
            'limit_per_option' => $limit,
            'deadline'         => $poll['deadline'],
            'deadline_passed'  => $passed,
            'closed'           => (bool)$poll['closed'],
            'final_option_id'  => $poll['final_option_id'] !== null ? (int)$poll['final_option_id'] : null,
            'created_at'       => $poll['created_at'],
            'can_vote'         => !$poll['closed'] && !$passed,
        ],
        'me'             => ['id' => (int)$user['id'], 'name' => $user['name'], 'trainee' => isset($trainees[(int)$user['id']])],
        'can_answer'     => $covers = can_cover_poll($poll, (int)$user['id']),
        'missing_levels' => $covers ? [] : missing_level_names($poll, (int)$user['id']),
        'categories'     => categories_public(),
        'can_manage'     => $manage,
        'can_assign'     => can_assign_shifts($user),
        'can_approve'    => is_staff($user),
        'can_delete'     => is_staff($user) && poll_answer_count($poll['id']) === 0,
        'can_publish'    => is_staff($user) && $poll['published_at'] === null,
        'cancel_notice_days' => CANCEL_NOTICE_DAYS,
        'results_hidden' => $hidden,
        'priority_mode'  => $prioMode,
        'my_priority'    => $myPrio,
        'my_priority_count' => $myCount,
        'own'            => $own ? ['id' => (int)$own['id']] : null,
        'options'        => $optOut,
        'participants'   => $participants,
        'comments'       => $comments,
    ];
}

function action_create_poll(array $in, array $user): array
{
    if (!can_create_polls($user)) {
        throw new ApiError('Kun administratorer og koordinatorer kan oprette afstemninger.', 403);
    }
    $kind = (string)($in['kind'] ?? '');
    if (!isset(POLL_KINDS[$kind])) {
        throw new ApiError('Vælg om afstemningen er forslag til datoer eller et fast kursus i en vagtplan.', 422);
    }
    $title = in_str($in, 'title', 200, 'Titel', true);
    $description = in_str($in, 'description', 5000, 'Beskrivelse');
    $location = in_str($in, 'location', 300, 'Sted');
    $author = in_str($in, 'author_name', 80, 'Arrangør');
    $cat = in_category(['category' => $in['category_id'] ?? '']);
    if ($cat === null) {
        throw new ApiError('Vælg en kursuskategori.', 422);
    }
    if ($kind === 'fixed') {
        // Svarfrist og tildeling følger vagtplanen
        $in = schedule_deadline_input(find_schedule((int)($in['schedule_id'] ?? 0)), $in, true);
    }
    $settings = parse_settings($in);
    if ($settings['deadline'] <= date('Y-m-d\TH:i')) {
        throw new ApiError('Svarfristen skal ligge i fremtiden.', 422);
    }

    $scheduleId = null;
    $warnings = [];
    $catRow = categories_all()[$cat];
    $sessions = 1;
    $sameInstructor = 0;
    if ($kind === 'suggest') {
        $raw = is_array($in['options'] ?? null) ? $in['options'] : [];
        $options = normalize_options('date', array_map(fn($o) => (is_array($o) ? $o : []) + ['category' => $cat], $raw));
        if (!$options) {
            throw new ApiError('Vælg mindst én dato', 422);
        }
        $warnings = find_conflicts($options, null);
    } else {
        $schedule = find_schedule((int)($in['schedule_id'] ?? 0));
        $scheduleId = (int)$schedule['id'];
        // Kursustypen bestemmer, hvor mange gange kurset holdes – én dato og ét tidsrum pr. gang
        $sessions = max(1, (int)$catRow['sessions']);
        $sameInstructor = $sessions > 1 && (int)$catRow['same_instructor'] === 1 ? 1 : 0;
        $raw = is_array($in['sessions'] ?? null) ? array_values($in['sessions'])
            : [['date' => $in['date'] ?? '', 'start' => $in['start'] ?? '', 'end' => $in['end'] ?? '', 'all_day' => $in['all_day'] ?? '']];
        if (count($raw) !== $sessions) {
            throw new ApiError($catRow['name'] . ' holdes over ' . $sessions . ($sessions === 1 ? ' gang' : ' gange') . '. Angiv en dato for hver gang.', 422);
        }
        $options = [];
        foreach ($raw as $i => $r) {
            $r = is_array($r) ? $r : [];
            try {
                $o = normalize_options('date', [['category' => $cat] + $r]);
            } catch (ApiError $e) {
                throw new ApiError(($sessions > 1 ? 'Gang ' . ($i + 1) . ': ' : '') . $e->getMessage(), $e->getCode());
            }
            $options[] = $o[0];
        }
        usort($options, fn($a, $b) => strcmp($a['date'], $b['date']));
        check_session_dates($options, $catRow);
        foreach ($options as $o) {
            if ($o['date'] < $schedule['start_date'] || $o['date'] > $schedule['end_date']) {
                throw new ApiError('Datoen ' . $o['date'] . ' ligger uden for vagtplanen ' . $schedule['name'] . '.', 422);
            }
            if ($o['date'] < date('Y-m-d')) {
                throw new ApiError('Datoen ' . $o['date'] . ' er overstået.', 422);
            }
        }
        if ($settings['assign_date'] > $options[0]['date']) {
            throw new ApiError('Vagtplanens vagter tildeles ' . $settings['assign_date'] . ' – kurset skal ligge på eller efter den dato.', 422);
        }
    }

    $db = db();
    $db->beginTransaction();
    try {
        if ($kind === 'fixed' && ($c = find_conflicts($options, null))) {
            throw new ApiError('Tidspunktet er allerede booket: ' . conflict_text($c), 409);
        }
        do {
            $id = random_id(10);
        } while (find_poll($id));
        $ts = now();
        $db->prepare('INSERT INTO polls (id, admin_key, title, description, location, author_name, type,
                      allow_maybe, hide_results, limit_per_option, deadline, created_at, updated_at, owner_id,
                      kind, category_id, schedule_id, assign_date, sessions, same_instructor)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
           ->execute([$id, bin2hex(random_bytes(16)), $title, $description, $location, $author ?: $user['name'], 'date',
                      $settings['allow_maybe'], $settings['hide_results'], $settings['limit_per_option'],
                      $settings['deadline'], $ts, $ts, $user['id'], $kind, $cat, $scheduleId, $settings['assign_date'],
                      $sessions, $sameInstructor]);
        insert_options($id, $options);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return ['id' => $id, 'conflicts' => count($warnings)];
}

/** Gangene på et fast kursus (sorteret efter dato): forskellige datoer og kursustypens faste interval */
function check_session_dates(array $options, array $catRow): void
{
    $dates = array_column($options, 'date');
    if (count(array_unique($dates)) !== count($dates)) {
        throw new ApiError('Gangene skal ligge på forskellige datoer.', 422);
    }
    $g = category_gap($catRow);
    if ($g['gap_days'] === null || count($options) !== (int)$catRow['sessions']) {
        return;
    }
    $first = new DateTimeImmutable($options[0]['date']);
    foreach ($options as $i => $o) {
        $want = $first->modify('+' . ($i * $g['gap_days']) . ' days')->format('Y-m-d');
        if ($o['date'] !== $want) {
            throw new ApiError($catRow['name'] . ' holdes ' . gap_text($g['gap'], $g['gap_unit']) . ': gang ' . ($i + 1)
                . ' skal ligge ' . $want . ', når gang 1 ligger ' . $options[0]['date'] . '.', 422);
        }
    }
}

/** Faste kurser: svarfrist og tildelingsdato kommer fra vagtplanen */
function schedule_deadline_input(array $s, array $in, bool $creating): array
{
    if ($s['deadline'] === null || $s['assign_date'] === null) {
        throw new ApiError('Sæt først svarfrist og tildelingsdato på vagtplanen ' . $s['name'] . ' (under Vagtplaner).', 422);
    }
    if ($creating && schedule_deadline_passed($s)) {
        throw new ApiError('Svarfristen for vagtplanen ' . $s['name'] . ' er overskredet. Ryk fristen under Vagtplaner for at tilføje kurser.', 409);
    }
    $in['deadline'] = $s['deadline'];
    $in['assign_date'] = $s['assign_date'];
    return $in;
}

function find_schedule(int $id): array
{
    $st = db()->prepare('SELECT * FROM schedules WHERE id = ?');
    $st->execute([$id]);
    $s = $st->fetch();
    if (!$s) {
        throw new ApiError('Vælg en vagtplan.', 422);
    }
    return $s;
}

/** Overlapper to tidsrum? Intet tidspunkt = hele dagen; kun starttid = én time. */
function times_overlap(?string $s1, ?string $e1, ?string $s2, ?string $e2): bool
{
    $norm = function (?string $s, ?string $e): array {
        if (!$s) {
            return ['00:00', '24:00'];
        }
        if (!$e) {
            $h = (int)substr($s, 0, 2) + 1;
            $e = $h >= 24 ? '24:00' : sprintf('%02d', $h) . substr($s, 2);
        }
        return [$s, $e];
    };
    [$a1, $b1] = $norm($s1, $e1);
    [$a2, $b2] = $norm($s2, $e2);
    return $a1 < $b2 && $a2 < $b1;
}

/**
 * Datoer i andre afstemninger, der overlapper de givne (date, start, end).
 * Afsluttede afstemninger tæller kun med den dato, der blev valgt.
 * Returnerer en liste med index (i $items), poll_id, title, date, start, end, kind og schedule.
 */
function find_conflicts(array $items, ?string $excludePoll): array
{
    $dates = array_values(array_unique(array_filter(array_column($items, 'date'))));
    if (!$dates) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($dates), '?'));
    $st = db()->prepare("SELECT o.id, o.date, o.start_time, o.end_time, p.id AS poll_id, p.title, p.kind, p.closed,
                                p.final_option_id, o.is_final, s.name AS schedule
                         FROM options o JOIN polls p ON p.id = o.poll_id LEFT JOIN schedules s ON s.id = p.schedule_id
                         WHERE o.date IN ($ph) AND p.id != ? ORDER BY o.date, o.start_time");
    $st->execute(array_merge($dates, [$excludePoll ?? '']));
    $rows = $st->fetchAll();
    $out = [];
    foreach (array_values($items) as $i => $it) {
        foreach ($rows as $r) {
            if ($r['date'] !== $it['date'] || ($r['closed'] && !option_is_final($r, $r))) {
                continue;
            }
            if (times_overlap($it['start'] ?? null, $it['end'] ?? null, $r['start_time'], $r['end_time'])) {
                $out[] = [
                    'index' => $i, 'poll_id' => $r['poll_id'], 'title' => $r['title'], 'date' => $r['date'],
                    'start' => $r['start_time'], 'end' => $r['end_time'], 'kind' => $r['kind'], 'schedule' => $r['schedule'],
                    'closed' => (bool)$r['closed'],
                ];
            }
        }
    }
    return $out;
}

function conflict_text(array $conflicts): string
{
    return implode('; ', array_map(fn($c) => '«' . $c['title'] . '» ' . $c['date']
        . ($c['start'] ? ' ' . $c['start'] . ($c['end'] ? '–' . $c['end'] : '') : ' (hele dagen)')
        . ($c['schedule'] ? ' i vagtplanen ' . $c['schedule'] : ''), array_slice($conflicts, 0, 3)));
}

/** Tjek af overlap, mens arrangøren udfylder formularen */
function action_check_conflicts(array $in, array $user): array
{
    $cat = in_category(['category' => $in['category_id'] ?? '']);
    $items = [];
    foreach (array_slice(is_array($in['items'] ?? null) ? $in['items'] : [], 0, 200) as $o) {
        $d = (string)($o['date'] ?? '');
        $sT = (string)($o['start'] ?? '');
        $eT = (string)($o['end'] ?? '');
        if (!valid_date($d) || ($sT !== '' && !valid_time($sT)) || ($eT !== '' && !valid_time($eT))) {
            $items[] = ['date' => '', 'start' => null, 'end' => null];
            continue;
        }
        if ($sT === '' && $eT === '') {
            $allDay = !empty($o['all_day']) && $o['all_day'] !== 'false';
            [$sT, $eT] = $allDay ? ['', ''] : array_map('strval', category_default_times($cat));
        } elseif ($sT === '' || $eT === '') {
            $items[] = ['date' => '', 'start' => null, 'end' => null];   // ufuldstændigt tidsrum
            continue;
        }
        $items[] = ['date' => $d, 'start' => $sT ?: null, 'end' => $eT ?: null];
    }
    $exclude = (string)($in['exclude_poll'] ?? '');
    return ['conflicts' => find_conflicts($items, $exclude !== '' ? $exclude : null)];
}

/* ---------------------------------------------------------------- vagtplaner */

function action_schedules_list(array $in, array $user): array
{
    $schedules = db()->query('SELECT s.*, u.name AS created_by_name FROM schedules s LEFT JOIN users u ON u.id = s.created_by
                              ORDER BY s.start_date, s.period_type DESC, s.name')->fetchAll();
    $courses = [];
    $rows = db()->query("SELECT p.id, p.title, p.schedule_id, p.closed, p.deadline, p.assign_date, p.published_at, o.id AS option_id,
                o.date, o.start_time, o.end_time, p.category_id, p.sessions,
                (SELECT COUNT(*) FROM participants x WHERE x.poll_id = p.id) AS answers,
                (SELECT COUNT(*) FROM priorities r WHERE r.poll_id = p.id) AS prio,
                (SELECT COUNT(*) FROM priorities r WHERE r.poll_id = p.id AND r.priority = 1) AS prio1,
                (SELECT COUNT(*) FROM assignments a WHERE a.option_id = o.id) AS assigned,
                (SELECT COUNT(*) FROM assignment_cancellations c WHERE c.option_id = o.id AND c.status = 'approved') AS cancellations,
                (SELECT COUNT(*) FROM assignment_cancellations c WHERE c.option_id = o.id AND c.status = 'pending') AS pending,
                o.instructors_wanted AS wanted
            FROM polls p JOIN options o ON o.poll_id = p.id
            WHERE p.schedule_id IS NOT NULL ORDER BY o.date, o.start_time, p.title")->fetchAll();
    $gang = [];
    foreach ($rows as $r) {
        $gang[$r['id']] = ($gang[$r['id']] ?? 0) + 1;   // rækkerne er sorteret efter dato
        $courses[(int)$r['schedule_id']][] = [
            'session' => $gang[$r['id']], 'sessions' => (int)$r['sessions'],
            'poll_id' => $r['id'], 'title' => $r['title'], 'date' => $r['date'], 'start' => $r['start_time'], 'end' => $r['end_time'],
            'category' => category_label($r['category_id']), 'color' => category_color($r['category_id']),
            'answers' => (int)$r['answers'], 'assigned' => (int)$r['assigned'], 'closed' => (bool)$r['closed'],
            'prio' => (int)$r['prio'], 'prio1' => (int)$r['prio1'], 'wanted' => option_targets(['category_id' => $r['category_id'], 'instructors_wanted' => $r['wanted']])['instructors_wanted'],
            'cancellations' => (int)$r['cancellations'], 'pending' => (int)$r['pending'],
            'deadline' => $r['deadline'], 'assign_date' => $r['assign_date'], 'published' => $r['published_at'] !== null,
        ];
    }
    $y = (int)date('Y');
    return [
        'schedules' => array_map(fn($s) => [
            'id' => (int)$s['id'], 'name' => $s['name'], 'period_type' => $s['period_type'],
            'start' => $s['start_date'], 'end' => $s['end_date'], 'created_by' => $s['created_by_name'],
            'past' => $s['end_date'] < date('Y-m-d'), 'courses' => $courses[(int)$s['id']] ?? [],
            'published_at' => $s['published_at'], 'published_by' => user_name_by_id($s['published_by'] !== null ? (int)$s['published_by'] : null),
            'deadline' => $s['deadline'], 'assign_date' => $s['assign_date'], 'deadline_passed' => schedule_deadline_passed($s),
            'people' => schedule_people_count((int)$s['id']),
        ], $schedules),
        'years' => range($y - 1, $y + 3),
    ];
}

function action_schedule_create(array $in, array $user): array
{
    $type = (string)($in['period_type'] ?? '');
    $year = (int)($in['year'] ?? 0);
    $period = (int)($in['period'] ?? 0);
    $y = (int)date('Y');
    if (!in_array($type, ['month', 'half'], true) || $year < $y - 1 || $year > $y + 3
        || $period < 1 || $period > ($type === 'month' ? 12 : 2)) {
        throw new ApiError('Vælg en måned eller et halvår.', 422);
    }
    [$name, $start, $end] = schedule_period($type, $year, $period);
    $d = parse_schedule_deadlines($in, true);
    $st = db()->prepare('SELECT 1 FROM schedules WHERE name = ?');
    $st->execute([$name]);
    if ($st->fetchColumn()) {
        throw new ApiError('Der findes allerede en vagtplan for ' . $name . '.', 409);
    }
    db()->prepare('INSERT INTO schedules (name, period_type, year, period, start_date, end_date, created_by, created_at, deadline, assign_date)
                   VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$name, $type, $year, $period, $start, $end, $user['id'], now(), $d['deadline'], $d['assign_date']]);
    return ['id' => (int)db()->lastInsertId(), 'name' => $name];
}

/** Antal personer, der har prioriteret mindst ét kursus i vagtplanen */
function schedule_people_count(int $id): int
{
    $st = db()->prepare('SELECT COUNT(DISTINCT user_id) FROM priorities WHERE schedule_id = ?');
    $st->execute([$id]);
    return (int)$st->fetchColumn();
}

/** Ret vagtplanens svarfrist og tildelingsdato – gælder alle dens kurser */
function action_schedule_deadlines_set(array $in, array $user): array
{
    $s = find_schedule((int)($in['schedule_id'] ?? 0));
    schedule_set_deadlines($s, parse_schedule_deadlines($in, false));
    return [];
}

/** Kurserne i en vagtplan, som brugeren kan prioritere, og brugerens prioriteter */
function action_schedule_priorities_get(array $in, array $user): array
{
    $s = find_schedule((int)($in['schedule_id'] ?? 0));
    $mine = user_priorities((int)$s['id'], (int)$user['id']);
    $st = db()->prepare('SELECT o.poll_id FROM assignments a JOIN options o ON o.id = a.option_id WHERE a.user_id = ?');
    $st->execute([$user['id']]);
    $assigned = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    $courses = [];
    foreach (schedule_courses_for($s, $user) as $p) {
        $courses[] = [
            'poll_id' => $p['id'], 'title' => $p['title'], 'description' => $p['description'], 'location' => $p['location'],
            'category' => category_label($p['category_id']), 'color' => category_color($p['category_id']),
            'sessions' => (int)$p['sessions'], 'same_instructor' => same_instructor_poll($p),
            'dates' => array_map(fn($o) => ['date' => $o['date'], 'start' => $o['start_time'], 'end' => $o['end_time']], fetch_options($p)),
            'priority' => $mine[$p['id']] ?? null, 'assigned' => isset($assigned[$p['id']]),
        ];
    }
    return [
        'schedule' => ['id' => (int)$s['id'], 'name' => $s['name'], 'start' => $s['start_date'], 'end' => $s['end_date'],
                       'deadline' => $s['deadline'], 'assign_date' => $s['assign_date'], 'deadline_passed' => schedule_deadline_passed($s)],
        'courses' => $courses,
        'me' => ['trainee' => is_trainee((int)$user['id'])],
    ];
}

/** Gem brugerens prioriteter: poll_ids i rækkefølge, første = 1. prioritet (primær) */
function action_schedule_priorities_save(array $in, array $user): array
{
    $s = find_schedule((int)($in['schedule_id'] ?? 0));
    $ids = is_array($in['poll_ids'] ?? null) ? array_values($in['poll_ids']) : [];
    if (count($ids) > 200) {
        throw new ApiError('For mange kurser.', 422);
    }
    priorities_save($s, $user, array_map(fn($v) => is_scalar($v) ? (string)$v : '', $ids));
    return ['count' => count($ids)];
}

/** Fordel vagtplanens ledige vagter efter prioritet. apply = gem (kun efter svarfristen), ellers kun forslag. */
function action_schedule_allocate(array $in, array $user): array
{
    $s = find_schedule((int)($in['schedule_id'] ?? 0));
    $extra = !array_key_exists('allow_extra', $in) || in_bool($in, 'allow_extra') === 1;
    if (in_bool($in, 'apply') !== 1) {
        return schedule_allocation($s, $extra) + ['deadline_passed' => schedule_deadline_passed($s)];
    }
    if (!schedule_deadline_passed($s)) {
        throw new ApiError('Vagterne kan først fordeles, når svarfristen er overskredet (' . str_replace('T', ' kl. ', (string)$s['deadline']) . ').', 409);
    }
    return schedule_allocation_apply($s, $user, $extra);
}

/** Kommende enkeltkurser (forslag til datoer) til fanen på vagtplansiden */
function action_single_list(array $in, array $user): array
{
    $polls = db()->query("SELECT p.*, u.name AS owner_name, (SELECT COUNT(*) FROM participants x WHERE x.poll_id = p.id) AS answers
                          FROM polls p LEFT JOIN users u ON u.id = p.owner_id WHERE p.kind = 'suggest'")->fetchAll();
    $assigned = db()->prepare('SELECT u.name, MIN(a.option_id) FROM assignments a JOIN users u ON u.id = a.user_id JOIN options o ON o.id = a.option_id
                               WHERE o.poll_id = ? GROUP BY u.id, u.name ORDER BY u.name');
    $today = date('Y-m-d');
    $out = [];
    foreach ($polls as $p) {
        $opts = fetch_options($p);
        $final = array_values(array_filter($opts, fn($o) => option_is_final($p, $o)));
        $shown = $final ?: $opts;
        if (!$shown || end($shown)['date'] < $today) {
            continue;
        }
        $assigned->execute([$p['id']]);
        $cat = categories_all()[(int)$p['category_id']] ?? null;
        $out[] = [
            'id' => $p['id'], 'title' => $p['title'], 'owner' => $p['owner_name'],
            'category' => category_label($p['category_id']), 'color' => category_color($p['category_id']),
            'sessions' => $final ? count($final) : max(1, (int)($cat['sessions'] ?? 1)),
            'dates' => array_map(fn($o) => ['date' => $o['date'], 'start' => $o['start_time'], 'end' => $o['end_time']], $shown),
            'decided' => (bool)$final, 'closed' => (bool)$p['closed'], 'published' => $p['published_at'] !== null,
            'deadline' => $p['deadline'], 'deadline_passed' => deadline_passed($p), 'answers' => (int)$p['answers'],
            'assigned' => $assigned->fetchAll(PDO::FETCH_COLUMN), 'can_assign' => can_assign_shifts($user),
        ];
    }
    usort($out, fn($a, $b) => strcmp($a['dates'][0]['date'], $b['dates'][0]['date']) ?: compare_titles($a['title'], $b['title']));
    return ['courses' => $out];
}

/** De bedste datoer og vagter på et enkeltkursus. apply = vælg option_ids og gem (kun efter svarfristen). */
function action_single_allocate(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);   // handlingen kræver en aktiv koordinator- eller administratorrolle
    if ($poll['kind'] !== 'suggest') {
        throw new ApiError('Kun enkeltkurser med forslag til datoer kan fordeles her.', 422);
    }
    if ($poll['closed']) {
        throw new ApiError('Afstemningen er allerede lukket.', 409);
    }
    if ($poll['published_at'] === null) {
        throw new ApiError('Meld først afstemningen færdig, så instruktørerne kan svare.', 409);
    }
    $extra = !array_key_exists('allow_extra', $in) || in_bool($in, 'allow_extra') === 1;
    if (in_bool($in, 'apply') !== 1) {
        return single_suggestions($poll, $extra) + ['deadline_passed' => deadline_passed($poll), 'deadline' => $poll['deadline']];
    }
    if (!deadline_passed($poll)) {
        throw new ApiError('Datoen kan først vælges, når svarfristen er overskredet.', 409);
    }
    $ids = array_values(array_unique(array_map('intval', is_array($in['option_ids'] ?? null) ? $in['option_ids'] : [])));
    return single_apply($poll, $ids, $user, $extra);
}

/** Meld én afstemning færdig: den bliver synlig, og brugere med de krævede niveauer får mail */
function action_poll_publish(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    if ($poll['published_at'] !== null) {
        throw new ApiError('Afstemningen er allerede meldt færdig.', 409);
    }
    [$n, $mailed] = publish_polls([$poll['id']], $user);
    return ['published' => $n, 'mailed' => $mailed];
}

/** Meld en vagtplan færdig: alle dens kladder bliver synlige, og hver bruger får én samlet mail */
function action_schedule_publish(array $in, array $user): array
{
    $s = find_schedule((int)($in['schedule_id'] ?? 0));
    $st = db()->prepare('SELECT id, published_at FROM polls WHERE schedule_id = ?');
    $st->execute([$s['id']]);
    $rows = $st->fetchAll();
    if (!$rows) {
        throw new ApiError('Vagtplanen har ingen kurser endnu.', 422);
    }
    $drafts = array_column(array_filter($rows, fn($r) => $r['published_at'] === null), 'id');
    if (!$drafts) {
        throw new ApiError('Alle kurser i vagtplanen er allerede meldt færdige.', 409);
    }
    [$n, $mailed] = publish_polls($drafts, $user, $s);
    return ['published' => $n, 'mailed' => $mailed];
}

function action_schedule_delete(array $in, array $user): array
{
    $s = find_schedule((int)($in['schedule_id'] ?? 0));
    $st = db()->prepare('SELECT COUNT(*) FROM polls WHERE schedule_id = ?');
    $st->execute([$s['id']]);
    if ((int)$st->fetchColumn() > 0) {
        throw new ApiError('Vagtplanen har tilknyttede kurser. Slet eller flyt dem først.', 409);
    }
    db()->prepare('DELETE FROM schedules WHERE id = ?')->execute([$s['id']]);
    return [];
}

function action_update_poll(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    require_manage($poll, $user);
    $title = in_str($in, 'title', 200, 'Titel', true);
    $description = in_str($in, 'description', 5000, 'Beskrivelse');
    $location = in_str($in, 'location', 300, 'Sted');
    $author = in_str($in, 'author_name', 80, 'Arrangør');
    if ($poll['kind'] === 'fixed' && $poll['schedule_id'] !== null) {
        $in = schedule_deadline_input(find_schedule((int)$poll['schedule_id']), $in, false);
    }
    $s = parse_settings($in);
    db()->beginTransaction();
    try {
        $conflicts = $poll['type'] === 'date' ? update_poll_dates($poll, $in) : [];
        if ($poll['kind'] === 'fixed') {
            $date = fetch_options($poll)[0]['date'] ?? null;   // sorteret efter dato: første gang
            if ($date !== null && $s['assign_date'] > $date) {
                throw new ApiError('Vagterne tildeles ' . $s['assign_date'] . ' – ' . ((int)$poll['sessions'] > 1 ? 'første kursusdag' : 'kursusdagen')
                    . ' skal ligge på eller efter den dato.', 422);
            }
        }
        // Hvis "måske" slås fra, konverteres eksisterende "måske" til "nej"
        if (!$s['allow_maybe'] && $poll['allow_maybe']) {
            db()->prepare('UPDATE votes SET value = 0 WHERE value = 1 AND option_id IN (SELECT id FROM options WHERE poll_id = ?)')
                ->execute([$poll['id']]);
        }
        db()->prepare('UPDATE polls SET title=?, description=?, location=?, author_name=?, allow_maybe=?, hide_results=?,
                       limit_per_option=?, deadline=?, assign_date=?, updated_at=? WHERE id=?')
            ->execute([$title, $description, $location, $author, $s['allow_maybe'], $s['hide_results'],
                       $s['limit_per_option'], $s['deadline'], $s['assign_date'], now(), $poll['id']]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    return ['conflicts' => $conflicts];
}

/**
 * Ret kategori, datoer og tidsrum på en datoafstemning. $in['options'] er [{id, date, start, end, all_day}];
 * datoer, der ikke er med, beholdes. Svar og tildelinger følger datoens id og bevares. Kun det, der er
 * ændret, tjekkes, så ældre datoer ikke spærrer for andre rettelser.
 * Returnerer overlap med andre afstemninger (faste kurser afvises i stedet ved overlap).
 */
function update_poll_dates(array $poll, array $in): array
{
    $fixed = $poll['kind'] === 'fixed';
    $oldCat = $poll['category_id'] !== null ? (int)$poll['category_id'] : null;
    $cat = $oldCat;
    if ($poll['kind'] !== null && array_key_exists('category_id', $in)) {
        $cat = in_category(['category' => $in['category_id']]);
        if ($cat === null) {
            throw new ApiError('Vælg en kursuskategori.', 422);
        }
    }
    $catChanged = $cat !== $oldCat;
    $existing = array_column(fetch_options($poll), null, 'id');

    $sent = [];
    $new = [];
    foreach (is_array($in['options'] ?? null) ? array_values($in['options']) : [] as $r) {
        $r = is_array($r) ? $r : [];
        $id = (int)($r['id'] ?? 0);
        if ($id === 0 && $fixed) {
            $new[] = $r;
        } elseif (!isset($existing[$id]) || isset($sent[$id])) {
            throw new ApiError('En af datoerne findes ikke længere. Genindlæs siden og prøv igen.', 409);
        } else {
            $sent[$id] = $r;
        }
    }

    // Antal gange og "samme instruktør" følger kursustypen, når den skiftes
    $sessions = (int)$poll['sessions'];
    $same = (int)$poll['same_instructor'];
    $remove = [];
    if ($fixed && $catChanged) {
        $row = categories_all()[$cat];
        $sessions = max(1, (int)$row['sessions']);
        $same = $sessions > 1 && (int)$row['same_instructor'] === 1 ? 1 : 0;
        if (($sessions !== (int)$poll['sessions'] || $same !== (int)$poll['same_instructor']) && poll_answer_count($poll['id']) > 0) {
            throw new ApiError('Der er allerede svaret, og ' . $row['name'] . ' har et andet antal gange eller andre regler om samme instruktør. '
                . 'Opret et nyt kursus i stedet, eller slet svarene først.', 409);
        }
        if (count($existing) > $sessions) {
            $remove = array_keys(array_diff_key($existing, $sent));
        }
    }
    if ($new && !$catChanged) {
        throw new ApiError('Antallet af gange følger kursustypen og kan ikke ændres.', 422);
    }

    // Byg de rettede datoer
    $final = [];
    $changed = [];
    $i = 0;
    foreach ($existing as $id => $o) {
        if (in_array($id, $remove, true)) {
            continue;
        }
        $i++;
        $now = ['date' => $o['date'], 'start' => $o['start_time'], 'end' => $o['end_time']];
        $optCat = $poll['kind'] !== null ? $cat : ($o['category_id'] !== null ? (int)$o['category_id'] : null);
        if (isset($sent[$id])) {
            $r = $sent[$id];
            $want = ['date' => trim((string)($r['date'] ?? '')), 'start' => trim((string)($r['start'] ?? '')) ?: null, 'end' => trim((string)($r['end'] ?? '')) ?: null];
            if ($want !== $now || $catChanged) {
                $want = update_option_times($r, $optCat, $i, count($existing));
            }
        } elseif ($catChanged) {
            set_option_category($o, $cat);   // uden nye tider: standardtider følger den nye kategori
            $st = db()->prepare('SELECT date, start_time AS start, end_time AS end FROM options WHERE id = ?');
            $st->execute([$id]);
            $want = $st->fetch();
        } else {
            $want = $now;
        }
        if ($want !== $now || $catChanged) {
            $changed[$id] = $want + ['old_date' => $o['date']];
        }
        $final[] = $want + ['id' => $id, 'category' => $optCat];
    }
    foreach ($new as $r) {
        $final[] = update_option_times($r, $cat, count($final) + 1, $sessions) + ['id' => 0, 'category' => $cat];
    }
    if (!$changed && !$new && !$remove) {
        return [];
    }

    $today = date('Y-m-d');
    $touched = array_values(array_filter($final, fn($o) => $o['id'] === 0 || isset($changed[$o['id']])));
    foreach ($touched as $o) {
        $moved = $o['id'] === 0 || $changed[$o['id']]['old_date'] !== $o['date'];
        if ($moved && $o['date'] < $today) {
            throw new ApiError('Datoen ' . $o['date'] . ' er overstået.', 422);
        }
    }
    $keys = array_map(fn($o) => $o['date'] . '|' . $o['start'] . '|' . $o['end'] . '|' . $o['category'], $final);
    if (count(array_unique($keys)) !== count($keys)) {
        throw new ApiError('To af datoerne er ens.', 422);
    }
    if ($fixed) {
        if (count($final) !== $sessions) {
            throw new ApiError(category_label($cat) . ' holdes over ' . $sessions . ($sessions === 1 ? ' gang' : ' gange') . '. Angiv en dato for hver gang.', 422);
        }
        usort($final, fn($a, $b) => strcmp($a['date'], $b['date']));
        check_session_dates($final, categories_all()[$cat]);
        $schedule = $poll['schedule_id'] !== null ? find_schedule((int)$poll['schedule_id']) : null;
        foreach ($touched as $o) {
            if ($schedule && ($o['date'] < $schedule['start_date'] || $o['date'] > $schedule['end_date'])) {
                throw new ApiError('Datoen ' . $o['date'] . ' ligger uden for vagtplanen ' . $schedule['name'] . '.', 422);
            }
        }
    }
    // Kun datoer, der er flyttet eller har fået et nyt tidsrum, kan give nye overlap
    $slots = array_values(array_filter($touched, fn($o) => $o['id'] === 0
        || [$o['date'], $o['start'], $o['end']] !== [$existing[$o['id']]['date'], $existing[$o['id']]['start_time'], $existing[$o['id']]['end_time']]));
    $conflicts = $poll['kind'] !== null ? find_conflicts($slots, $poll['id']) : [];
    if ($fixed && $conflicts) {
        throw new ApiError('Tidspunktet er allerede booket: ' . conflict_text($conflicts), 409);
    }

    $upd = db()->prepare('UPDATE options SET date = ?, start_time = ?, end_time = ?, category_id = ? WHERE id = ?');
    foreach ($final as $o) {
        if ($o['id'] !== 0 && isset($changed[$o['id']])) {
            $upd->execute([$o['date'], $o['start'], $o['end'], $o['category'], $o['id']]);
            if ($changed[$o['id']]['old_date'] !== $o['date']) {
                // Bemandingstjekket må advare igen for den nye dato
                db()->prepare('DELETE FROM staffing_alerts WHERE option_id = ?')->execute([$o['id']]);
            }
        }
    }
    foreach ($remove as $id) {
        db()->prepare('DELETE FROM options WHERE id = ? AND poll_id = ?')->execute([$id, $poll['id']]);
        db()->prepare('UPDATE polls SET final_option_id = NULL WHERE id = ? AND final_option_id = ?')->execute([$poll['id'], $id]);
    }
    insert_options($poll['id'], array_map(fn($o) => $o + ['label' => ''], array_values(array_filter($final, fn($o) => $o['id'] === 0))), count($existing));
    if ($catChanged) {
        db()->prepare('UPDATE polls SET category_id = ?, sessions = ?, same_instructor = ? WHERE id = ?')->execute([$cat, $sessions, $same, $poll['id']]);
    }
    return $conflicts;
}

/** Valider én rettet dato. Returnerer [date, start, end]. */
function update_option_times(array $r, ?int $cat, int $no, int $count): array
{
    try {
        $o = normalize_options('date', [['category' => $cat] + $r])[0];
    } catch (ApiError $e) {
        throw new ApiError(($count > 1 ? 'Dato ' . $no . ': ' : '') . $e->getMessage(), $e->getCode());
    }
    return ['date' => $o['date'], 'start' => $o['start'], 'end' => $o['end']];
}

function action_add_options(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    require_manage($poll, $user);
    if ($poll['kind'] === 'fixed') {
        throw new ApiError('Et fast kursus har et fast antal gange. Ret datoerne under "Rediger".', 409);
    }
    $existing = fetch_options($poll);
    $raw = $in['options'] ?? null;
    if ($poll['kind'] === 'suggest' && is_array($raw)) {
        // Kategorien gælder hele afstemningen
        $raw = array_map(fn($o) => array_merge(is_array($o) ? $o : [], ['category' => $poll['category_id']]), $raw);
    }
    $opts = normalize_options($poll['type'], $raw, $existing);
    if (!$opts) {
        throw new ApiError('Muligheden findes allerede eller er tom', 422);
    }
    $conflicts = $poll['kind'] === 'suggest' ? find_conflicts($opts, $poll['id']) : [];
    $max = 0;
    foreach ($existing as $o) {
        $max = max($max, (int)$o['position']);
    }
    insert_options($poll['id'], $opts, $max + 1);
    touch_poll($poll['id']);
    return ['added' => count($opts), 'conflicts' => $conflicts];
}

function action_delete_option(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    require_manage($poll, $user);
    $oid = (int)($in['option_id'] ?? 0);
    $st = db()->prepare('SELECT COUNT(*) FROM options WHERE poll_id = ?');
    $st->execute([$poll['id']]);
    if ((int)$st->fetchColumn() <= 1) {
        throw new ApiError('Der skal være mindst én mulighed tilbage', 422);
    }
    $st = db()->prepare('DELETE FROM options WHERE id = ? AND poll_id = ?');
    $st->execute([$oid, $poll['id']]);
    if ($st->rowCount() === 0) {
        throw new ApiError('Muligheden findes ikke', 404);
    }
    if ((int)$poll['final_option_id'] === $oid) {
        db()->prepare('UPDATE polls SET final_option_id = NULL WHERE id = ?')->execute([$poll['id']]);
    }
    touch_poll($poll['id']);
    return [];
}

function action_update_option(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    require_manage($poll, $user);
    if ($poll['type'] !== 'date') {
        throw new ApiError('Hold kan kun bruges i datoafstemninger', 422);
    }
    $st = db()->prepare('SELECT * FROM options WHERE id = ? AND poll_id = ?');
    $st->execute([(int)($in['option_id'] ?? 0), $poll['id']]);
    $opt = $st->fetch();
    if (!$opt) {
        throw new ApiError('Muligheden findes ikke', 404);
    }
    if ($poll['kind'] !== null) {
        throw new ApiError('Kategorien gælder hele afstemningen. Skift den under "Rediger".', 422);
    }
    set_option_category($opt, in_category($in));
    touch_poll($poll['id']);
    return [];
}

/**
 * Skift kategori på en dato. Brugte datoen et standardtidsrum (eller intet tidspunkt), følger tiden
 * med den nye kategori. Tider, som arrangøren selv har valgt, bliver ikke ændret.
 */
function set_option_category(array $opt, ?int $new): void
{
    $start = $opt['start_time'];
    $end = $opt['end_time'];
    [$oldStart, $oldEnd] = category_default_times($opt['category_id']);
    if ($start === null || ($oldStart !== null && $start === $oldStart && $end === $oldEnd)) {
        [$start, $end] = category_default_times($new);
    }
    db()->prepare('UPDATE options SET category_id = ?, start_time = ?, end_time = ? WHERE id = ?')
        ->execute([$new, $start, $end, $opt['id']]);
}

function action_save_vote(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    if ($poll['closed']) {
        throw new ApiError('Afstemningen er lukket.', 409);
    }
    if (deadline_passed($poll)) {
        throw new ApiError('Svarfristen er overskredet.', 409);
    }
    if (!can_cover_poll($poll, (int)$user['id'])) {
        throw new ApiError('Du kan ikke svare, fordi du mangler niveauet ' . implode(', ', missing_level_names($poll, (int)$user['id'])) . '.', 403);
    }
    $existing = own_participant($poll, $user);
    $pid = $existing ? (int)$existing['id'] : 0;

    $options = fetch_options($poll);
    $raw = is_array($in['votes'] ?? null) ? $in['votes'] : [];
    $votes = [];
    foreach ($options as $o) {
        $oid = (int)$o['id'];
        $v = (int)($raw[(string)$oid] ?? 0);
        if (!in_array($v, [0, 1, 2], true) || ($v === 1 && !$poll['allow_maybe'])) {
            $v = 0;
        }
        $votes[$oid] = $v;
    }

    $db = db();
    $db->beginTransaction();
    try {
        if ($poll['limit_per_option'] !== null) {
            $limit = (int)$poll['limit_per_option'];
            $st = $db->prepare('SELECT COUNT(*) FROM votes WHERE option_id = ? AND value = 2 AND participant_id != ?');
            foreach ($options as $o) {
                if ($votes[(int)$o['id']] !== 2) {
                    continue;
                }
                $st->execute([(int)$o['id'], $pid]);
                if ((int)$st->fetchColumn() >= $limit) {
                    throw new ApiError('Der er ikke flere pladser på: ' . option_label($o, $poll['type']), 409);
                }
            }
        }
        if (is_trainee((int)$user['id'])) {
            check_trainee_room($poll, $options, $votes, $pid);
        }
        $ts = now();
        if ($existing) {
            $db->prepare('UPDATE participants SET name = ?, updated_at = ? WHERE id = ?')->execute([$user['name'], $ts, $pid]);
            $db->prepare('DELETE FROM votes WHERE participant_id = ?')->execute([$pid]);
        } else {
            $db->prepare('INSERT INTO participants (poll_id, name, edit_token, created_at, updated_at, user_id) VALUES (?,?,?,?,?,?)')
               ->execute([$poll['id'], $user['name'], '', $ts, $ts, $user['id']]);
            $pid = (int)$db->lastInsertId();
        }
        $ins = $db->prepare('INSERT INTO votes (participant_id, option_id, value) VALUES (?,?,?)');
        foreach ($votes as $oid => $v) {
            $ins->execute([$pid, $oid, $v]);
        }
        // Fast kursus i en vagtplan: et ja sætter kurset sidst i prioriteringen, nej til alt fjerner det
        if ($poll['kind'] === 'fixed') {
            priority_from_vote($poll, (int)$user['id'], max(array_merge([0], array_values($votes))) > 0);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    touch_poll($poll['id']);
    return ['participant_id' => $pid];
}

/** Et føl kan ikke svare ja på en dato, hvor kursets max antal føl allerede har svaret ja */
function check_trainee_room(array $poll, array $options, array $votes, int $pid): void
{
    $trainees = trainee_user_ids();
    $st = db()->prepare('SELECT p.user_id FROM votes v JOIN participants p ON p.id = v.participant_id
                         WHERE v.option_id = ? AND v.value = 2 AND v.participant_id != ? AND p.user_id IS NOT NULL');
    foreach ($options as $o) {
        $max = option_targets($o)['trainees_max'];
        if ($votes[(int)$o['id']] !== 2 || $max === null) {
            continue;
        }
        $st->execute([(int)$o['id'], $pid]);
        $n = count(array_filter($st->fetchAll(PDO::FETCH_COLUMN), fn($uid) => isset($trainees[(int)$uid])));
        if ($n >= $max) {
            throw new ApiError('Der er ikke plads til flere føl på: ' . option_label($o, $poll['type']), 409);
        }
    }
}

/** Arrangøren tildeler instruktører og føl til én dato. Hver tildeling tæller som ét kursus. */
/**
 * Bemanding på en vagt (kun administratorer og koordinatorer): antal hjælpere med sikringskursus
 * (kun hvis kurset tillader hjælpere) og godkendelse af, at føl/hjælpere står alene uden en
 * instruktør, der ikke er føl. Det kræver, at de er mindst 2.
 */
function action_event_staff_set(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    $oid = (int)($in['option_id'] ?? 0);
    $opt = null;
    foreach (fetch_options($poll) as $o) {
        if ((int)$o['id'] === $oid) {
            $opt = $o;
        }
    }
    if (!$opt) {
        throw new ApiError('Muligheden findes ikke.', 404);
    }
    $cat = $opt['category_id'] !== null ? (categories_all()[(int)$opt['category_id']] ?? null) : null;
    $helpers = (int)($in['helpers'] ?? 0);
    if ($helpers < 0 || $helpers > 99) {
        throw new ApiError('Antal hjælpere skal være mellem 0 og 99.', 422);
    }
    if ($helpers > 0 && !($cat && (int)$cat['helpers_allowed'] === 1)) {
        throw new ApiError('Kurset tillader ikke hjælpere.', 422);
    }
    $approve = in_bool($in, 'solo_approved') === 1;
    $db = db();
    // Kursets egne bemandingsmål (tom = kursuskategoriens standard)
    if (array_key_exists('instructors_wanted', $in) || array_key_exists('trainees_max', $in)) {
        $wanted = in_small_int($in, 'instructors_wanted', 'Ønskede instruktører', 1);
        $tMax = in_small_int($in, 'trainees_max', 'Max antal føl', 1);
        $opt['instructors_wanted'] = $wanted;
        $opt['trainees_max'] = $tMax;
        $max = option_targets($opt)['trainees_max'];
        if ($max !== null) {
            $st = $db->prepare('SELECT COUNT(*) FROM assignments WHERE option_id = ? AND as_trainee = 1');
            $st->execute([$oid]);
            if (($n = (int)$st->fetchColumn()) > $max) {
                throw new ApiError("Der er allerede tildelt $n føl. Fjern nogen, før max sættes til $max.", 422);
            }
        }
        $db->prepare('UPDATE options SET instructors_wanted = ?, trainees_max = ? WHERE id = ?')->execute([$wanted, $tMax, $oid]);
    }
    if ($helpers !== (int)$opt['helpers']) {
        reset_solo_approval($oid);
        $opt['solo_approved_at'] = null;
    }
    $db->prepare('UPDATE options SET helpers = ? WHERE id = ?')->execute([$helpers, $oid]);
    $opt['helpers'] = $helpers;
    if ($approve) {
        $s = event_staffing($opt);
        if (!$s['solo_possible']) {
            throw new ApiError($s['full'] > 0
                ? 'Der er en instruktør på vagten, så der er intet at godkende.'
                : 'Føl og hjælpere må kun stå alene, hvis de er mindst 2.', 422);
        }
        if (empty($opt['solo_approved_at'])) {
            $db->prepare('UPDATE options SET solo_approved_by = ?, solo_approved_at = ? WHERE id = ?')->execute([$user['id'], now(), $oid]);
        }
    } else {
        reset_solo_approval($oid);
    }
    touch_poll($poll['id']);
    return [];
}

function action_assign_set(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    if (!can_assign_shifts($user)) {
        throw new ApiError('Kun koordinatorer og administratorer kan tildele vagter.', 403);
    }
    $oid = (int)($in['option_id'] ?? 0);
    $opt = null;
    $all = fetch_options($poll);
    foreach ($all as $o) {
        if ((int)$o['id'] === $oid) {
            $opt = $o;
        }
    }
    if (!$opt) {
        throw new ApiError('Muligheden findes ikke.', 404);
    }
    // Samme instruktør på alle gange: tildelingen gælder hele kurset
    $targets = [$opt];
    if (same_instructor_poll($poll)) {
        // Enkeltkursus: kun de valgte datoer er kursets gange
        $targets = $poll['kind'] === 'suggest' ? array_values(array_filter($all, fn($o) => option_is_final($poll, $o))) : $all;
        if (!in_array($oid, array_map('intval', array_column($targets, 'id')), true)) {
            throw new ApiError('Datoen er ikke valgt som en af kursets gange.', 422);
        }
    }
    $st = db()->prepare('SELECT user_id FROM participants WHERE poll_id = ? AND user_id IS NOT NULL');
    $st->execute([$poll['id']]);
    $allowed = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    $ids = [];
    foreach ((is_array($in['user_ids'] ?? null) ? $in['user_ids'] : []) as $raw) {
        $uid = (int)$raw;
        if (!isset($allowed[$uid])) {
            throw new ApiError('Man kan kun tildele brugere, der har svaret på afstemningen.', 422);
        }
        $ids[$uid] = true;
    }
    $ids = array_keys($ids);

    $trainees = trainee_user_ids();
    $nT = count(array_filter($ids, fn($id) => isset($trainees[$id])));
    foreach ($targets as $t) {
        $max = option_targets($t)['trainees_max'];
        if ($max !== null && $nT > $max) {
            throw new ApiError('Der må højst være ' . $max . ' føl på ' . (count($targets) > 1 ? option_label($t, $poll['type']) : 'dette kursus') . '.', 422);
        }
    }
    if (count($targets) > 1) {
        // Nye på kurset skal have svaret ja (eller måske) til alle gangene
        $st = db()->prepare('SELECT a.user_id FROM assignments a JOIN options o ON o.id = a.option_id WHERE o.poll_id = ?');
        $st->execute([$poll['id']]);
        $already = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
        $vote = db()->prepare('SELECT v.value FROM votes v JOIN participants p ON p.id = v.participant_id
                               WHERE v.option_id = ? AND p.poll_id = ? AND p.user_id = ?');
        foreach ($ids as $uid) {
            if (isset($already[$uid])) {
                continue;
            }
            foreach ($targets as $t) {
                $vote->execute([$t['id'], $poll['id'], $uid]);
                $v = $vote->fetchColumn();
                if ($v === false || (int)$v === 0) {
                    throw new ApiError(user_name_by_id($uid) . ' har ikke sagt ja til alle gangene (' . option_label($t, $poll['type'])
                        . '). Kurset skal have samme instruktør på alle gange.', 422);
                }
            }
        }
    }

    $db = db();
    $db->beginTransaction();
    try {
        foreach ($targets as $t) {
            $oid = (int)$t['id'];
            $st = $db->prepare('SELECT user_id FROM assignments WHERE option_id = ?');
            $st->execute([$oid]);
            $before = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            $del = $db->prepare('DELETE FROM assignments WHERE option_id = ? AND user_id = ?');
            $resolve = $db->prepare("UPDATE assignment_cancellations SET status = 'approved', decided_by = ?, decided_at = ?
                                     WHERE option_id = ? AND user_id = ? AND status = 'pending'");
            foreach (array_diff($before, $ids) as $uid) {
                $del->execute([$oid, $uid]);
                $resolve->execute([$user['id'], now(), $oid, $uid]);
            }
            $ins = $db->prepare('INSERT INTO assignments (option_id, user_id, as_trainee, assigned_by, created_at) VALUES (?,?,?,?,?)');
            foreach (array_diff($ids, $before) as $uid) {
                $ins->execute([$oid, $uid, isset($trainees[$uid]) ? 1 : 0, $user['id'], now()]);
            }
            if (array_diff($before, $ids) || array_diff($ids, $before)) {
                reset_solo_approval($oid);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    touch_poll($poll['id']);
    return [];
}

/**
 * En tildelt bruger melder fra en vagt. Alle afbud skal godkendes, og brugeren er tildelt, indtil
 * det sker. Er der mindst CANCEL_NOTICE_DAYS dage til, tilbydes vagten alle, der kan overtage den
 * (den første der tager den, godkender dermed afbuddet). Ellers skal en administrator eller
 * koordinator godkende afbuddet. Arrangøren får besked på mail.
 */
function action_assign_cancel(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    $oid = (int)($in['option_id'] ?? 0);
    $reason = in_str($in, 'reason', 500, 'Begrundelse');
    $st = db()->prepare('SELECT a.as_trainee, o.* FROM assignments a JOIN options o ON o.id = a.option_id
                         WHERE a.option_id = ? AND a.user_id = ? AND o.poll_id = ?');
    $st->execute([$oid, $user['id'], $poll['id']]);
    $row = $st->fetch();
    if (!$row) {
        throw new ApiError('Du er ikke tildelt denne vagt.', 404);
    }
    if ($row['date'] !== null && $row['date'] < date('Y-m-d')) {
        throw new ApiError('Vagten er overstået.', 409);
    }
    $st = db()->prepare("SELECT 1 FROM assignment_cancellations WHERE option_id = ? AND user_id = ? AND status = 'pending'");
    $st->execute([$oid, $user['id']]);
    if ($st->fetchColumn()) {
        throw new ApiError('Du har allerede meldt fra. Afbuddet venter på godkendelse.', 409);
    }
    // Samme instruktør på alle gange: man melder fra alle kommende gange på én gang
    $rows = [$row];
    if (same_instructor_poll($poll)) {
        $st = db()->prepare("SELECT a.as_trainee, o.* FROM assignments a JOIN options o ON o.id = a.option_id
                             WHERE o.poll_id = ? AND a.user_id = ? AND (o.date IS NULL OR o.date >= ?)
                               AND NOT EXISTS (SELECT 1 FROM assignment_cancellations c WHERE c.option_id = o.id
                                               AND c.user_id = a.user_id AND c.status = 'pending')
                             ORDER BY o.date, o.start_time");
        $st->execute([$poll['id'], $user['id'], date('Y-m-d')]);
        $rows = $st->fetchAll();
    }
    $offered = cancellation_in_time($rows[0]['date']);
    $ins = db()->prepare("INSERT INTO assignment_cancellations (option_id, user_id, as_trainee, reason, created_at, status, offered)
                   VALUES (?,?,?,?,?,'pending',?)");
    $cid = 0;
    foreach ($rows as $r) {
        $ins->execute([(int)$r['id'], $user['id'], (int)$r['as_trainee'], $reason, now(), $offered ? 1 : 0]);
        $cid = $cid ?: (int)db()->lastInsertId();
    }
    $what = count($rows) > 1
        ? 'hele kurset (' . count($rows) . ' gange: ' . implode(', ', array_map(fn($r) => option_label($r, $poll['type']), $rows)) . ')'
        : 'vagten ' . option_label($row, $poll['type']);
    touch_poll($poll['id']);

    $notified = $offered ? notify_takeover(cancellation_row($cid), $poll) : 0;

    if ($poll['owner_id'] !== null && (int)$poll['owner_id'] !== (int)$user['id']) {
        $owner = db()->prepare('SELECT email, name FROM users WHERE id = ?');
        $owner->execute([$poll['owner_id']]);
        if ($o = $owner->fetch()) {
            send_mail($o['email'], 'Afbud til godkendelse: ' . $poll['title'],
                "Hej {$o['name']}\n\n{$user['name']} vil melde fra $what" . ' i "' . $poll['title'] . '".'
                . ($reason !== '' ? "\n\nBegrundelse: $reason" : '')
                . ($offered ? "\n\nVagten er tilbudt $notified andre. Tager en af dem vagten, er afbuddet godkendt."
                    : "\n\nDer er under " . CANCEL_NOTICE_DAYS . ' dage til vagten, så afbuddet skal godkendes af en administrator eller koordinator.')
                . "\n\nAfstemningen: " . app_url() . '/poll?id=' . rawurlencode($poll['id']) . "\n");
        }
    }
    return ['offered' => $offered, 'notified' => $notified, 'sessions' => count($rows)];
}

/** "Tag vagten": en anden bruger overtager en vagt, der er meldt fra i god tid */
function action_cancel_takeover(array $in, array $user): array
{
    $c = cancellation_row((int)($in['cancellation_id'] ?? 0));
    if (!$c) {
        throw new ApiError('Vagten findes ikke.', 404);
    }
    $poll = find_poll($c['poll_id']);
    $db = db();
    $db->beginTransaction();
    try {
        // Lås afbuddet og læs det igen i transaktionen, så kun den første kan tage vagten
        $db->prepare('SELECT id FROM assignment_cancellations WHERE id = ? FOR UPDATE')->execute([(int)$c['id']]);
        $c = cancellation_row((int)$c['id']);
        if ($why = takeover_block_reason($c, $poll, $user)) {
            throw new ApiError($why, 409);
        }
        // Afbud fra hele kurset (samme instruktør) overtages samlet
        $group = cancellation_group($c, $poll);
        $oids = array_map(fn($g) => (int)$g['option_id'], $group);
        $own = own_participant($poll, $user);
        if (!$own) {
            $db->prepare('INSERT INTO participants (poll_id, name, edit_token, created_at, updated_at, user_id) VALUES (?,?,?,?,?,?)')
               ->execute([$poll['id'], $user['name'], '', now(), now(), $user['id']]);
            $pid = (int)$db->lastInsertId();
            $ins = $db->prepare('INSERT INTO votes (participant_id, option_id, value) VALUES (?,?,?)');
            foreach (fetch_options($poll) as $o) {
                $ins->execute([$pid, (int)$o['id'], in_array((int)$o['id'], $oids, true) ? 2 : 0]);
            }
            $own = ['id' => $pid];
        }
        foreach ($group as $g) {
            $oid = (int)$g['option_id'];
            remove_assignment($poll['id'], $oid, (int)$g['user_id']);
            $db->prepare('INSERT INTO assignments (option_id, user_id, as_trainee, assigned_by, created_at) VALUES (?,?,?,?,?)')
               ->execute([$oid, $user['id'], is_trainee((int)$user['id']) ? 1 : 0, $user['id'], now()]);
            // Overtageren står som "ja" på datoen
            $db->prepare('INSERT INTO votes (participant_id, option_id, value) VALUES (?,?,2) ON DUPLICATE KEY UPDATE value = 2')->execute([$own['id'], $oid]);
            $db->prepare("UPDATE assignment_cancellations SET status = 'approved', replaced_by = ?, decided_by = ?, decided_at = ? WHERE id = ?")
               ->execute([$user['id'], $user['id'], now(), $g['id']]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    touch_poll($poll['id']);
    send_mail($c['email'], 'Afbud godkendt: ' . $poll['title'],
        "Hej {$c['user_name']}\n\n{$user['name']} har overtaget " . (count($group) > 1 ? 'dine ' . count($group) . ' gange på kurset' : 'din vagt ' . option_label($c, $poll['type'])) . ' i "' . $poll['title']
        . "\". Dit afbud er dermed godkendt.\n");
    return [];
}

/** En administrator eller koordinator godkender eller afviser et sent afbud */
function action_cancel_decide(array $in, array $user): array
{
    $st = db()->prepare("SELECT c.*, o.poll_id, o.date, o.start_time, o.end_time, o.label, o.category_id, u.email, u.name AS user_name
                         FROM assignment_cancellations c JOIN options o ON o.id = c.option_id JOIN users u ON u.id = c.user_id
                         WHERE c.id = ?");
    $st->execute([(int)($in['cancellation_id'] ?? 0)]);
    $c = $st->fetch();
    if (!$c) {
        throw new ApiError('Afbuddet findes ikke.', 404);
    }
    if ($c['status'] !== 'pending') {
        throw new ApiError('Afbuddet er allerede behandlet.', 409);
    }
    $poll = find_poll($c['poll_id']);
    $approve = in_bool($in, 'approve');
    $group = cancellation_group($c, $poll);   // hele kurset ved samme instruktør på alle gange
    $db = db();
    $db->beginTransaction();
    try {
        foreach ($group as $g) {
            $db->prepare('UPDATE assignment_cancellations SET status = ?, decided_by = ?, decided_at = ? WHERE id = ?')
               ->execute([$approve ? 'approved' : 'rejected', $user['id'], now(), $g['id']]);
            if ($approve) {
                remove_assignment($poll['id'], (int)$g['option_id'], (int)$g['user_id']);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    touch_poll($poll['id']);
    send_mail($c['email'], ($approve ? 'Afbud godkendt: ' : 'Afbud afvist: ') . $poll['title'],
        "Hej {$c['user_name']}\n\nDit afbud til " . (count($group) > 1 ? 'hele kurset (' . count($group) . ' gange)' : 'vagten ' . option_label($c, $poll['type'])) . ' i "' . $poll['title'] . '" er '
        . ($approve ? 'godkendt. Du er ikke længere tildelt vagten.' : 'afvist. Du er stadig tildelt vagten.')
        . "\n\n" . app_url() . '/poll?id=' . rawurlencode($poll['id']) . "\n");
    return [];
}

function action_delete_participant(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    $pid = (int)($in['participant_id'] ?? 0);
    if (!can_manage_poll($poll, $user)) {
        $own = own_participant($poll, $user);
        if (!$own || (int)$own['id'] !== $pid) {
            throw new ApiError('Du kan kun slette dit eget svar.', 403);
        }
        if ($poll['closed']) {
            throw new ApiError('Afstemningen er lukket.', 409);
        }
    }
    $st = db()->prepare('SELECT user_id FROM participants WHERE id = ? AND poll_id = ?');
    $st->execute([$pid, $poll['id']]);
    $puid = $st->fetchColumn();
    db()->prepare('DELETE FROM participants WHERE id = ? AND poll_id = ?')->execute([$pid, $poll['id']]);
    if ($puid !== false && $puid !== null) {
        priority_remove($poll, (int)$puid);
    }
    touch_poll($poll['id']);
    return [];
}

function action_add_comment(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    $body = in_str($in, 'body', 2000, 'Kommentar', true);
    $last = $_SESSION['last_comment'] ?? 0;
    if (time() - $last < 5) {
        throw new ApiError('Vent et øjeblik før du skriver igen.', 429);
    }
    $_SESSION['last_comment'] = time();
    db()->prepare('INSERT INTO comments (poll_id, name, body, created_at, user_id) VALUES (?,?,?,?,?)')
        ->execute([$poll['id'], $user['name'], $body, now(), $user['id']]);
    return [];
}

function action_delete_comment(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    $id = (int)($in['comment_id'] ?? 0);
    if (can_manage_poll($poll, $user)) {
        db()->prepare('DELETE FROM comments WHERE id = ? AND poll_id = ?')->execute([$id, $poll['id']]);
    } else {
        $st = db()->prepare('DELETE FROM comments WHERE id = ? AND poll_id = ? AND user_id = ?');
        $st->execute([$id, $poll['id'], $user['id']]);
        if ($st->rowCount() === 0) {
            throw new ApiError('Du kan kun slette dine egne kommentarer.', 403);
        }
    }
    return [];
}

function action_close_poll(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    require_manage($poll, $user);
    $final = null;
    if (!empty($in['option_id'])) {
        $st = db()->prepare('SELECT id FROM options WHERE id = ? AND poll_id = ?');
        $st->execute([(int)$in['option_id'], $poll['id']]);
        $final = $st->fetchColumn();
        if ($final === false) {
            throw new ApiError('Muligheden findes ikke', 404);
        }
        $final = (int)$final;
    }
    set_final_options($poll, $final !== null ? [$final] : []);
    return [];
}

function action_reopen_poll(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    require_manage($poll, $user);
    db()->prepare('UPDATE polls SET closed = 0, final_option_id = NULL, updated_at = ? WHERE id = ?')
        ->execute([now(), $poll['id']]);
    db()->prepare('UPDATE options SET is_final = 0 WHERE poll_id = ?')->execute([$poll['id']]);
    if ($poll['kind'] === 'suggest') {
        db()->prepare('UPDATE polls SET sessions = 1, same_instructor = 0 WHERE id = ?')->execute([$poll['id']]);
    }
    return [];
}

/** Antal deltagere, der har svaret på afstemningen */
function poll_answer_count(string $pollId): int
{
    $st = db()->prepare('SELECT COUNT(*) FROM participants WHERE poll_id = ?');
    $st->execute([$pollId]);
    return (int)$st->fetchColumn();
}

/** Administratorer og koordinatorer kan slette en afstemning, så længe ingen har svaret på den */
function action_delete_poll(array $in, array $user): array
{
    $poll = load_poll_for($in, $user);
    if (!is_staff($user)) {
        throw new ApiError('Kun administratorer og koordinatorer kan slette afstemninger.', 403);
    }
    if (poll_answer_count($poll['id']) > 0) {
        throw new ApiError('Afstemningen kan ikke slettes, fordi der er svaret på den. Luk den i stedet.', 409);
    }
    db()->prepare('DELETE FROM polls WHERE id = ?')->execute([$poll['id']]);
    return [];
}

/* ====================================================================== konto */

function action_account_get(array $in, array $user): array
{
    expire_trainees();
    $keys = array_map(fn($k) => [
        'id' => (int)$k['id'], 'name' => $k['name'], 'created_at' => $k['created_at'], 'last_used_at' => $k['last_used_at'],
    ], wa_user_credentials((int)$user['id']));
    return [
        'user' => [
            'id' => (int)$user['id'], 'name' => $user['name'], 'email' => $user['email'],
            'role' => real_role($user), 'role_label' => role_label(real_role($user)),
        ],
        'mfa_required' => role_requires_mfa(real_role($user)),
        'state'        => auth_state($user),
        'keys'         => $keys,
        'codes_left'   => backup_codes_left((int)$user['id']),
        'levels'       => user_level_names((int)$user['id']),
        'levels_inherited' => user_inherited_level_names((int)$user['id']),
        'trainee'      => trainee_info(find_user((int)$user['id'])),
    ];
}

function action_account_update(array $in, array $user): array
{
    $name = in_str($in, 'name', 80, 'Navn', true);
    db()->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$name, $user['id']]);
    return [];
}

function action_account_password(array $in, array $user): array
{
    $key = 'pw-change:' . $user['id'];
    if (too_many_failures($key, 5)) {
        throw new ApiError('For mange forkerte forsøg. Vent 15 minutter.', 429);
    }
    if (!password_verify((string)($in['current'] ?? ''), $user['password_hash'])) {
        record_failure($key);
        throw new ApiError('Den nuværende adgangskode er forkert.', 422);
    }
    $err = validate_password((string)($in['password'] ?? ''), (string)($in['confirm'] ?? ''));
    if ($err) {
        throw new ApiError($err, 422);
    }
    db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([hash_password((string)$in['password']), $user['id']]);
    bump_session_version((int)$user['id']); // log andre enheder ud
    return [];
}

function action_key_register_options(array $in, array $user): array
{
    return ['publicKey' => wa_create_args($user)->publicKey];
}

function action_key_register(array $in, array $user): array
{
    $name = in_str($in, 'name', 60, 'Navn på nøglen') ?: 'Sikkerhedsnøgle';
    $first = user_key_count((int)$user['id']) === 0;
    wa_finish_create($user, $in, $name);
    $codes = null;
    // Backup-koder er reserven for dem, der skal bruge nøglen som andet login-trin
    if (role_requires_mfa(real_role($user)) && ($first || backup_codes_left((int)$user['id']) === 0)) {
        $codes = generate_backup_codes((int)$user['id']);
    }
    if (auth_state($user) !== 'ok') {
        mark_mfa_done();
    }
    return ['codes' => $codes];
}

function action_key_delete(array $in, array $user): array
{
    $id = (int)($in['key_id'] ?? 0);
    if (role_requires_mfa(real_role($user)) && user_key_count((int)$user['id']) <= 1) {
        throw new ApiError('Du skal have mindst én sikkerhedsnøgle. Tilføj en ny, før du sletter denne.', 409);
    }
    $st = db()->prepare('DELETE FROM webauthn_credentials WHERE id = ? AND user_id = ?');
    $st->execute([$id, $user['id']]);
    if ($st->rowCount() === 0) {
        throw new ApiError('Nøglen findes ikke.', 404);
    }
    return [];
}

function action_codes_regenerate(array $in, array $user): array
{
    if (user_key_count((int)$user['id']) === 0) {
        throw new ApiError('Registrér en sikkerhedsnøgle først.', 409);
    }
    return ['codes' => generate_backup_codes((int)$user['id'])];
}

/* ============================================================ andet login-trin */

function mfa_throttle(array $user): void
{
    if (too_many_failures('mfa:' . $user['id'], 8) || too_many_failures('mfa-ip:' . client_ip(), 20)) {
        throw new ApiError('For mange mislykkede forsøg. Vent 15 minutter og prøv igen.', 429);
    }
}

function action_mfa_options(array $in, array $user): array
{
    mfa_throttle($user);
    return ['publicKey' => wa_get_args($user)->publicKey];
}

function action_mfa_verify_key(array $in, array $user): array
{
    mfa_throttle($user);
    try {
        wa_finish_get($user, $in);
    } catch (ApiError $e) {
        record_failure('mfa:' . $user['id'], 'mfa-ip:' . client_ip());
        throw $e;
    }
    mark_mfa_done();
    return [];
}

/** Login med passkey alene: udfordring uden liste over nøgler */
function action_passkey_login_options(array $in, ?array $user): array
{
    if (too_many_failures('passkey-ip:' . client_ip(), 30)) {
        throw new ApiError('For mange mislykkede forsøg. Vent 15 minutter og prøv igen.', 429);
    }
    return ['publicKey' => wa_login_args()->publicKey];
}

/** Login med passkey alene. Nøglen har bekræftet brugeren (PIN/biometri), så det tæller som fuldt login. */
function action_passkey_login(array $in, ?array $user): array
{
    if (too_many_failures('passkey-ip:' . client_ip(), 30)) {
        throw new ApiError('For mange mislykkede forsøg. Vent 15 minutter og prøv igen.', 429);
    }
    try {
        $u = wa_finish_login($in);
    } catch (ApiError $e) {
        record_failure('passkey-ip:' . client_ip());
        throw $e;
    }
    login_user($u, true);
    $next = safe_next($_SESSION['login_next'] ?? '');
    unset($_SESSION['login_next']);
    return ['next' => $next, 'name' => $u['name']];
}

function action_mfa_verify_code(array $in, array $user): array
{
    mfa_throttle($user);
    if (!use_backup_code((int)$user['id'], (string)($in['code'] ?? ''))) {
        record_failure('mfa:' . $user['id'], 'mfa-ip:' . client_ip());
        throw new ApiError('Backup-koden er forkert eller allerede brugt.', 403);
    }
    mark_mfa_done();
    return ['codes_left' => backup_codes_left((int)$user['id'])];
}

/* ======================================================== brugeradministration */

function invite_link(string $raw): string
{
    return app_url() . '/accept?token=' . $raw;
}

function mail_invite(string $email, string $name, string $role, string $link, array $by): bool
{
    return send_mail($email, 'Invitation til ' . APP_NAME,
        "Hej" . ($name !== '' ? " $name" : '') . "\n\n"
        . $by['name'] . " har inviteret dig til " . APP_NAME . " som " . mb_strtolower(role_label($role)) . ".\n\n"
        . "Opret din konto her (linket virker i 7 dage):\n$link\n");
}

function action_users_list(array $in, array $user): array
{
    expire_trainees();
    $users = db()->query('SELECT u.id, u.email, u.name, u.role, u.created_at, u.last_login_at,
            u.trainee_mode, u.trainee_courses, u.trainee_until, u.trainee_since,
            (SELECT COUNT(*) FROM webauthn_credentials w WHERE w.user_id = u.id) AS `keys`,
            (SELECT COUNT(*) FROM backup_codes b WHERE b.user_id = u.id AND b.used_at IS NULL) AS codes_left
            FROM users u ORDER BY u.name')->fetchAll();
    foreach ($users as &$u) {
        $u['id'] = (int)$u['id'];
        $u['keys'] = (int)$u['keys'];
        $u['codes_left'] = (int)$u['codes_left'];
        $u['is_self'] = $u['id'] === (int)$user['id'];
        $u['mfa_required'] = role_requires_mfa($u['role']);
        $u['trainee'] = trainee_info($u);
        unset($u['trainee_mode'], $u['trainee_courses'], $u['trainee_until'], $u['trainee_since']);
    }
    unset($u);
    $st = db()->prepare("SELECT t.id, t.email, t.name, t.role, t.created_at, t.expires_at, u.name AS invited_by
            FROM user_tokens t LEFT JOIN users u ON u.id = t.created_by
            WHERE t.type = 'invite' AND t.used_at IS NULL ORDER BY t.created_at DESC");
    $st->execute();
    $levelsByInvite = [];
    foreach (db()->query('SELECT token_id, level_id FROM user_token_levels') as $r) {
        $levelsByInvite[(int)$r['token_id']][] = (int)$r['level_id'];
    }
    $invites = array_map(function ($i) use ($levelsByInvite) {
        $i['id'] = (int)$i['id'];
        $i['level_ids'] = $levelsByInvite[$i['id']] ?? [];
        $i['expired'] = $i['expires_at'] < now();
        return $i;
    }, $st->fetchAll());
    $levelsByUser = [];
    foreach (db()->query('SELECT user_id, level_id FROM user_levels') as $r) {
        $levelsByUser[(int)$r['user_id']][] = (int)$r['level_id'];
    }
    foreach ($users as &$u) {
        $u['level_ids'] = $levelsByUser[$u['id']] ?? [];
    }
    unset($u);
    return ['users' => $users, 'invites' => $invites, 'roles' => ROLES, 'mail_enabled' => MAIL_FROM !== '',
            'levels' => all_levels(), 'signup_link' => signup_link_public(),
            'signups' => array_map(fn($r) => ['id' => (int)$r['id']] + $r, db()->query('SELECT id, name, email, created_at FROM signup_requests ORDER BY created_at, id')->fetchAll())];
}

/** Nyt tilmeldingslink til en fælles besked; et tidligere link holder op med at virke */
function action_signup_link_create(array $in, array $user): array
{
    $days = (int)($in['days'] ?? 30);
    if ($days !== 0 && !in_array($days, SIGNUP_DAYS, true)) {
        throw new ApiError('Ugyldig varighed', 422);
    }
    signup_link_create($days, (int)$user['id']);
    return ['signup_link' => signup_link_public()];
}

function action_signup_link_revoke(array $in, array $user): array
{
    db()->exec('DELETE FROM signup_links');
    return [];
}

/** De valgte ventende tilmeldinger */
function in_signups(array $in): array
{
    $ids = array_values(array_unique(array_map('intval', is_array($in['request_ids'] ?? null) ? $in['request_ids'] : [])));
    if (!$ids || count($ids) > 50) {
        throw new ApiError('Vælg mellem 1 og 50 tilmeldinger ad gangen.', 422);
    }
    $st = db()->prepare('SELECT * FROM signup_requests WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY created_at, id');
    $st->execute($ids);
    $rows = $st->fetchAll();
    if (!$rows) {
        throw new ApiError('Tilmeldingerne er allerede behandlet. Genindlæs siden.', 409);
    }
    return $rows;
}

/** Godkend tilmeldinger: hver person får en almindelig invitation som bruger med de valgte niveauer */
function action_signup_approve(array $in, array $user): array
{
    $levels = in_level_ids($in);
    $out = [];
    $exists = db()->prepare('SELECT 1 FROM users WHERE email = ?');
    $delete = db()->prepare('DELETE FROM signup_requests WHERE id = ?');
    foreach (in_signups($in) as $r) {
        db()->beginTransaction();
        try {
            $delete->execute([$r['id']]);
            $exists->execute([$r['email']]);
            // Behandlet af en anden administrator, eller har fået en konto i mellemtiden
            $skip = $delete->rowCount() !== 1 || $exists->fetchColumn();
            $link = $skip ? null : invite_link(create_user_token('invite', $r['email'], $r['name'], 'user', null, (int)$user['id'], $levels));
            db()->commit();
        } catch (Throwable $e) {
            db()->rollBack();
            throw $e;
        }
        if ($link !== null) {
            $out[] = ['name' => $r['name'], 'email' => $r['email'], 'link' => $link, 'mailed' => mail_signup_approved($r, $link)];
        }
    }
    return ['approved' => $out];
}

function mail_signup_approved(array $r, string $link): bool
{
    return send_mail($r['email'], 'Din tilmelding til ' . club_name() . ' er godkendt',
        "Hej {$r['name']}\n\nDin tilmelding til " . club_name() . " er godkendt.\n\n"
        . "Vælg din adgangskode og opret din konto her (linket virker i 7 dage):\n$link\n\n"
        . "Har du ikke selv tilmeldt dig, kan du se bort fra mailen.\n");
}

/** Afvis tilmeldinger: navn og e-mail slettes, og der sendes ingen mail */
function action_signup_reject(array $in, array $user): array
{
    $st = db()->prepare('DELETE FROM signup_requests WHERE id = ?');
    foreach (in_signups($in) as $r) {
        $st->execute([$r['id']]);
    }
    return [];
}

function action_invite_user(array $in, array $user): array
{
    $email = str_email($in);
    $name = in_str($in, 'name', 80, 'Navn');
    $role = in_role($in);
    $levels = in_level_ids($in);
    $st = db()->prepare('SELECT 1 FROM users WHERE email = ?');
    $st->execute([$email]);
    if ($st->fetchColumn()) {
        throw new ApiError('Der findes allerede en bruger med denne e-mail.', 409);
    }
    $link = invite_link(create_user_token('invite', $email, $name, $role, null, (int)$user['id'], $levels));
    return ['link' => $link, 'mailed' => mail_invite($email, $name, $role, $link, $user)];
}

function action_invite_renew(array $in, array $user): array
{
    $st = db()->prepare("SELECT * FROM user_tokens WHERE id = ? AND type = 'invite' AND used_at IS NULL");
    $st->execute([(int)($in['invite_id'] ?? 0)]);
    $t = $st->fetch();
    if (!$t) {
        throw new ApiError('Invitationen findes ikke.', 404);
    }
    // Niveauerne læses først: den gamle invitation slettes, når den nye oprettes
    $st = db()->prepare('SELECT level_id FROM user_token_levels WHERE token_id = ?');
    $st->execute([$t['id']]);
    $levels = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $link = invite_link(create_user_token('invite', $t['email'], $t['name'], $t['role'], null, (int)$user['id'], $levels));
    return ['link' => $link, 'mailed' => mail_invite($t['email'], $t['name'], (string)$t['role'], $link, $user)];
}

function action_invite_revoke(array $in, array $user): array
{
    db()->prepare("DELETE FROM user_tokens WHERE id = ? AND type = 'invite' AND used_at IS NULL")->execute([(int)($in['invite_id'] ?? 0)]);
    return [];
}

function action_user_update(array $in, array $user): array
{
    $target = find_user((int)($in['user_id'] ?? 0));
    $name = in_str($in, 'name', 80, 'Navn', true);
    $email = str_email($in);
    $role = in_role($in);
    $isSelf = (int)$target['id'] === (int)$user['id'];

    if ($role !== $target['role']) {
        if ($isSelf) {
            throw new ApiError('Du kan ikke ændre din egen rolle. Bed en anden administrator om det.', 409);
        }
        if ($target['role'] === 'admin' && admin_count() <= 1) {
            throw new ApiError('Der skal altid være mindst én administrator.', 409);
        }
    }
    $st = db()->prepare('SELECT 1 FROM users WHERE email = ? AND id != ?');
    $st->execute([$email, $target['id']]);
    if ($st->fetchColumn()) {
        throw new ApiError('En anden bruger har allerede denne e-mail.', 409);
    }
    db()->prepare('UPDATE users SET name = ?, email = ?, role = ? WHERE id = ?')->execute([$name, $email, $role, $target['id']]);
    if ($role !== $target['role']) {
        bump_session_version((int)$target['id']); // ny rolle gælder fra næste login
    }
    return [];
}

function action_user_delete(array $in, array $user): array
{
    $target = find_user((int)($in['user_id'] ?? 0));
    if ((int)$target['id'] === (int)$user['id']) {
        throw new ApiError('Du kan ikke slette dig selv.', 409);
    }
    if ($target['role'] === 'admin' && admin_count() <= 1) {
        throw new ApiError('Den sidste administrator kan ikke slettes.', 409);
    }
    db()->prepare('DELETE FROM users WHERE id = ?')->execute([$target['id']]);
    return [];
}

function action_user_reset_password(array $in, array $user): array
{
    $target = find_user((int)($in['user_id'] ?? 0));
    $link = app_url() . '/accept?token=' . create_user_token('reset', $target['email'], $target['name'], null, (int)$target['id'], (int)$user['id']);
    $mailed = send_mail($target['email'], 'Nulstil din adgangskode til ' . APP_NAME,
        "Hej {$target['name']}\n\nDu kan vælge en ny adgangskode her (linket virker i 24 timer):\n$link\n\n"
        . "Har du ikke bedt om dette, kan du se bort fra mailen.\n");
    return ['link' => $link, 'mailed' => $mailed];
}

function action_user_reset_mfa(array $in, array $user): array
{
    $target = find_user((int)($in['user_id'] ?? 0));
    if ((int)$target['id'] === (int)$user['id']) {
        throw new ApiError('Administrér dine egne nøgler under "Min konto".', 409);
    }
    db()->prepare('DELETE FROM webauthn_credentials WHERE user_id = ?')->execute([$target['id']]);
    db()->prepare('DELETE FROM backup_codes WHERE user_id = ?')->execute([$target['id']]);
    bump_session_version((int)$target['id']);
    return [];
}

/* ============================================= instruktørniveauer og kurser */

/**
 * Alle niveauer i visningsorden: det niveau, der har flest underniveauer, først, og under det
 * de niveauer, det arver fra (nærmeste først) – hvert niveau kun én gang. Hvert niveau har
 * parent_id (det niveau, det arver fra), depth (indrykning i visningen), subs (antal
 * underniveauer) og inherits (id'erne på alle niveauer det arver fra, nærmeste først).
 */
function all_levels(): array
{
    return levels_display_order(levels_inheritance());
}

/**
 * Niveauerne som kæder fra toppen og ned: ét element pr. række, hvor et underniveau, der
 * allerede er vist under et andet topniveau, gentages med repeat = true (uden at fortsætte).
 */
function levels_tree_rows(array $levels): array
{
    $byId = array_column($levels, null, 'id');
    $rows = [];
    $seen = [];
    foreach (levels_tops($levels) as $top) {
        $depth = 0;
        for ($id = $top['id']; $id !== null && isset($byId[$id]); $id = $byId[$id]['parent_id'], $depth++) {
            $repeat = isset($seen[$id]);
            $rows[] = ['id' => $id, 'depth' => $depth, 'repeat' => $repeat];
            if ($repeat) {
                break;
            }
            $seen[$id] = true;
        }
    }
    return $rows;
}

/** Topniveauerne (som intet andet niveau arver fra), dem med flest underniveauer først */
function levels_tops(array $levels): array
{
    $hasHeir = [];
    foreach ($levels as $l) {
        if ($l['parent_id'] !== null) {
            $hasHeir[$l['parent_id']] = true;
        }
    }
    $tops = array_values(array_filter($levels, fn($l) => !isset($hasHeir[$l['id']])));
    usort($tops, fn($a, $b) => [count($b['inherits']), $a['name']] <=> [count($a['inherits']), $b['name']]);
    return $tops;
}

/** Hvert niveau én gang i visningsorden (se all_levels) */
function levels_display_order(array $levels): array
{
    $byId = array_column($levels, null, 'id');
    $out = [];
    foreach (levels_tree_rows($levels) as $r) {
        if (!$r['repeat']) {
            $out[] = $byId[$r['id']] + ['depth' => $r['depth'], 'subs' => count($byId[$r['id']]['inherits'])];
        }
    }
    return $out;
}

/** Niveauerne med parent_id og inherits (uden bestemt rækkefølge) */
function levels_inheritance(): array
{
    $rows = db()->query('SELECT id, name, parent_id FROM instructor_levels ORDER BY name')->fetchAll();
    $byId = [];
    $children = [];
    foreach ($rows as $r) {
        $l = ['id' => (int)$r['id'], 'name' => $r['name'], 'parent_id' => $r['parent_id'] === null ? null : (int)$r['parent_id']];
        $byId[$l['id']] = $l;
    }
    foreach ($byId as $l) {
        $p = $l['parent_id'];
        $children[($p !== null && isset($byId[$p])) ? $p : 0][] = $l['id'];
    }
    $out = [];
    $walk = function (int $parent, array $ancestors) use (&$walk, &$out, $byId, $children): void {
        foreach ($children[$parent] ?? [] as $id) {
            $out[] = $byId[$id] + ['inherits' => $ancestors];
            $walk($id, array_merge([$id], $ancestors));
        }
    };
    $walk(0, []);
    return $out;
}

/** Liste af id'er fra input, kun eksisterende niveauer */
function in_level_ids(array $in): array
{
    $raw = is_array($in['level_ids'] ?? null) ? $in['level_ids'] : [];
    $valid = array_column(all_levels(), 'id');
    $ids = array_values(array_unique(array_map('intval', $raw)));
    foreach ($ids as $id) {
        if (!in_array($id, $valid, true)) {
            throw new ApiError('Ukendt instruktørniveau', 422);
        }
    }
    return $ids;
}

function action_levels_list(array $in, array $user): array
{
    $extra = [];
    foreach (db()->query('SELECT l.id,
            (SELECT COUNT(*) FROM user_levels ul WHERE ul.level_id = l.id) AS users,
            (SELECT GROUP_CONCAT(c.name, \', \') FROM category_levels cl JOIN categories c ON c.id = cl.category_id
              WHERE cl.level_id = l.id) AS categories
            FROM instructor_levels l') as $r) {
        $extra[(int)$r['id']] = ['users' => (int)$r['users'], 'categories' => (string)$r['categories']];
    }
    $levels = array_map(fn($l) => $l + $extra[$l['id']], all_levels());
    return ['levels' => $levels, 'tree' => levels_tree_rows($levels), 'can_edit' => is_site_admin($user)];
}

function action_level_save(array $in, array $user): array
{
    $name = in_str($in, 'name', 80, 'Navn', true);
    $id = (int)($in['level_id'] ?? 0);
    $parent = (int)($in['parent_id'] ?? 0) ?: null;
    $st = db()->prepare('SELECT 1 FROM instructor_levels WHERE name = ? AND id != ?');
    $st->execute([$name, $id]);
    if ($st->fetchColumn()) {
        throw new ApiError('Der findes allerede et niveau med det navn.', 409);
    }
    if ($parent !== null) {
        $parents = array_column(all_levels(), 'parent_id', 'id');
        if (!array_key_exists($parent, $parents)) {
            throw new ApiError('Det niveau, der skal arves fra, findes ikke.', 422);
        }
        // Forhindr ring: forælderen må ikke være niveauet selv eller et af dets underniveauer
        for ($p = $parent, $n = 0; $p !== null && $n < 1000; $p = $parents[$p] ?? null, $n++) {
            if ($p === $id) {
                throw new ApiError('Et niveau kan ikke arve fra sig selv eller fra et af sine egne underniveauer.', 422);
            }
        }
    }
    if ($id > 0) {
        $st = db()->prepare('UPDATE instructor_levels SET name = ?, parent_id = ? WHERE id = ?');
        $st->execute([$name, $parent, $id]);
        if ($st->rowCount() === 0) {
            throw new ApiError('Niveauet findes ikke.', 404);
        }
    } else {
        db()->prepare('INSERT INTO instructor_levels (name, parent_id, created_at) VALUES (?, ?, ?)')->execute([$name, $parent, now()]);
    }
    return [];
}

function action_level_delete(array $in, array $user): array
{
    $id = (int)($in['level_id'] ?? 0);
    $db = db();
    $db->beginTransaction();
    $st = $db->prepare('SELECT parent_id FROM instructor_levels WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) {
        $db->rollBack();
        throw new ApiError('Niveauet findes ikke.', 404);
    }
    // Underniveauer arver herefter fra det slettede niveaus forælder, så kæden ikke brydes
    $db->prepare('UPDATE instructor_levels SET parent_id = ? WHERE parent_id = ?')->execute([$row['parent_id'], $id]);
    $db->prepare('DELETE FROM instructor_levels WHERE id = ?')->execute([$id]);
    $db->commit();
    return [];
}

/** Valgfrit lille heltal (tomt = ingen værdi) */
function in_small_int(array $in, string $key, string $label, int $min): ?int
{
    $v = $in[$key] ?? null;
    if ($v === null || $v === '') {
        return null;
    }
    $n = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => 99]]);
    if ($n === false) {
        throw new ApiError($label . ' skal være et tal mellem ' . $min . ' og 99.', 422);
    }
    return $n;
}

function action_categories_list(array $in, array $user): array
{
    $usage = [];
    foreach (db()->query('SELECT category_id, COUNT(DISTINCT poll_id) AS n FROM options WHERE category_id IS NOT NULL GROUP BY category_id') as $r) {
        $usage[(int)$r['category_id']] = (int)$r['n'];
    }
    $cats = array_values(array_map(fn($c) => [
        'id' => $c['id'], 'name' => $c['name'], 'color' => $c['color'],
        'start' => $c['default_start'], 'end' => $c['default_end'],
        'level_ids' => $c['level_ids'], 'polls' => $usage[$c['id']] ?? 0,
        'instructors_wanted' => $c['instructors_wanted'] !== null ? (int)$c['instructors_wanted'] : null,
        'trainees_max' => $c['trainees_max'] !== null ? (int)$c['trainees_max'] : null,
        'helpers_allowed' => (bool)$c['helpers_allowed'],
        'min_hours' => $c['min_hours'] !== null ? (float)$c['min_hours'] : null,
        'sessions' => (int)$c['sessions'], 'same_instructor' => (bool)$c['same_instructor'],
    ] + category_gap($c), categories_all()));
    return ['categories' => $cats, 'levels' => all_levels(), 'colors' => CATEGORY_COLORS, 'can_edit' => is_site_admin($user)];
}

function action_category_save(array $in, array $user): array
{
    $id = (int)($in['category_id'] ?? 0);
    $name = in_str($in, 'name', 60, 'Navn', true);
    $color = (string)($in['color'] ?? '');
    if (!isset(CATEGORY_COLORS[$color])) {
        throw new ApiError('Vælg en farve', 422);
    }
    $start = trim((string)($in['start'] ?? ''));
    $end = trim((string)($in['end'] ?? ''));
    if (($start === '') !== ($end === '')) {
        throw new ApiError('Udfyld både start og slut for standardtidsrummet – eller ingen af dem.', 422);
    }
    if ($start !== '' && (!valid_time($start) || !valid_time($end) || $end <= $start)) {
        throw new ApiError('Standardtidsrummet er ugyldigt (slut skal være efter start).', 422);
    }
    // Et kursus kræver højst ét instruktørniveau (level_id; level_ids med ét element accepteres også)
    $levels = array_key_exists('level_id', $in)
        ? in_level_ids(['level_ids' => ($in['level_id'] === null || $in['level_id'] === '' || (int)$in['level_id'] === 0) ? [] : [$in['level_id']]])
        : in_level_ids($in);
    if (count($levels) > 1) {
        throw new ApiError('Et kursus kan kun kræve ét instruktørniveau. Vælg det laveste niveau, der kan undervise på kurset.', 422);
    }
    $wanted = in_small_int($in, 'instructors_wanted', 'Ønskede instruktører', 1);
    $traineesMax = in_small_int($in, 'trainees_max', 'Max antal føl', 1);
    $helpers = in_bool($in, 'helpers_allowed') ? 1 : 0;
    // Minimum varighed i hele og halve timer (tom = intet minimum)
    $minHours = null;
    $mh = str_replace(',', '.', trim((string)($in['min_hours'] ?? '')));
    if ($mh !== '') {
        $f = is_numeric($mh) ? (float)$mh : -1.0;
        if ($f < 0.5 || $f > 24 || fmod($f * 2, 1.0) != 0.0) {
            throw new ApiError('Minimum varighed skal være i hele eller halve timer mellem 0,5 og 24.', 422);
        }
        $minHours = $f;
    }
    if ($minHours !== null && $start !== '') {
        $len = (strtotime("2000-01-01 $end") - strtotime("2000-01-01 $start")) / 3600;
        if ($len + 1e-9 < $minHours) {
            throw new ApiError("Standardtidsrummet {$start}–{$end} er kortere end minimum varigheden (" . hours_text($minHours) . ').', 422);
        }
    }
    // Holdes over flere gange (2–20), evt. med samme instruktør på alle gange
    $sessions = 1;
    $same = 0;
    $gap = null;
    $gapUnit = null;
    if (in_bool($in, 'multi_session')) {
        $sessions = filter_var($in['sessions'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 20]]);
        if ($sessions === false) {
            throw new ApiError('Antal gange skal være et helt tal mellem 2 og 20.', 422);
        }
        $same = in_bool($in, 'same_instructor') ? 1 : 0;
        // Fast interval mellem gangene (tomt = frie datoer)
        $rawGap = trim((string)($in['gap'] ?? ''));
        if ($rawGap !== '') {
            $gapUnit = ($in['gap_unit'] ?? 'day') === 'week' ? 'week' : 'day';
            $max = $gapUnit === 'week' ? 26 : 180;
            $gap = filter_var($rawGap, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
            if ($gap === false) {
                throw new ApiError('Tiden mellem gangene skal være et helt tal mellem 1 og ' . $max . ($gapUnit === 'week' ? ' uger.' : ' dage.'), 422);
            }
        }
    }
    $st = db()->prepare('SELECT 1 FROM categories WHERE name = ? AND id != ?');
    $st->execute([$name, $id]);
    if ($st->fetchColumn()) {
        throw new ApiError('Der findes allerede en kursuskategori med det navn.', 409);
    }

    $db = db();
    $db->beginTransaction();
    try {
        if ($id > 0) {
            $st = $db->prepare('UPDATE categories SET name = ?, color = ?, default_start = ?, default_end = ?,
                                instructors_wanted = ?, trainees_max = ?, helpers_allowed = ?,
                                min_hours = ?, sessions = ?, same_instructor = ?, session_gap = ?, session_gap_unit = ? WHERE id = ?');
            $st->execute([$name, $color, $start ?: null, $end ?: null, $wanted, $traineesMax, $helpers, $minHours, $sessions, $same, $gap, $gapUnit, $id]);
            if ($st->rowCount() === 0) {
                throw new ApiError('Kursuskategorien findes ikke.', 404);
            }
        } else {
            $pos = (int)$db->query('SELECT COALESCE(MAX(position), 0) + 1 FROM categories')->fetchColumn();
            $db->prepare('INSERT INTO categories (name, color, default_start, default_end, instructors_wanted, trainees_max, helpers_allowed,
                          min_hours, sessions, same_instructor, session_gap, session_gap_unit, position, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
               ->execute([$name, $color, $start ?: null, $end ?: null, $wanted, $traineesMax, $helpers, $minHours, $sessions, $same, $gap, $gapUnit, $pos, now()]);
            $id = (int)$db->lastInsertId();
        }
        $db->prepare('DELETE FROM category_levels WHERE category_id = ?')->execute([$id]);
        $ins = $db->prepare('INSERT INTO category_levels (category_id, level_id) VALUES (?, ?)');
        foreach ($levels as $lid) {
            $ins->execute([$id, $lid]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return [];
}

function action_category_delete(array $in, array $user): array
{
    // Datoer med kategorien mister blot holdet (ON DELETE SET NULL)
    $st = db()->prepare('DELETE FROM categories WHERE id = ?');
    $st->execute([(int)($in['category_id'] ?? 0)]);
    if ($st->rowCount() === 0) {
        throw new ApiError('Kursuskategorien findes ikke.', 404);
    }
    return [];
}

function action_user_trainee_set(array $in, array $user): array
{
    $target = find_user((int)($in['user_id'] ?? 0));
    $mode = (string)($in['mode'] ?? '');
    if ($mode === '') {
        db()->prepare('UPDATE users SET trainee_mode = NULL, trainee_courses = NULL, trainee_until = NULL, trainee_since = NULL WHERE id = ?')
            ->execute([$target['id']]);
        return [];
    }
    if (!isset(TRAINEE_MODES[$mode])) {
        throw new ApiError('Ugyldig føl-type', 422);
    }
    $courses = null;
    $until = null;
    if ($mode === 'courses') {
        $courses = filter_var($in['courses'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]);
        if ($courses === false) {
            throw new ApiError('Angiv hvor mange kurser brugeren skal være føl på (1–999).', 422);
        }
    } elseif ($mode === 'date') {
        $until = (string)($in['until'] ?? '');
        if (!valid_date($until) || $until <= date('Y-m-d')) {
            throw new ApiError('Vælg en dato efter i dag.', 422);
        }
    }
    // En ny føl-periode starter forfra med at tælle kurser; en rettelse af en igangværende periode gør ikke
    $since = $target['trainee_mode'] ? $target['trainee_since'] : now();
    if ($mode === 'courses' && $courses <= trainee_courses_done((int)$target['id'], $since)) {
        throw new ApiError('Brugeren har allerede fået ' . trainee_courses_done((int)$target['id'], $since)
            . ' kurser som føl i denne periode. Vælg et højere antal.', 422);
    }
    db()->prepare('UPDATE users SET trainee_mode = ?, trainee_courses = ?, trainee_until = ?, trainee_since = ? WHERE id = ?')
        ->execute([$mode, $courses, $until, $since, $target['id']]);
    return [];
}

function action_user_levels_set(array $in, array $user): array
{
    $target = find_user((int)($in['user_id'] ?? 0));
    $levels = in_level_ids($in);
    $db = db();
    $db->beginTransaction();
    $db->prepare('DELETE FROM user_levels WHERE user_id = ?')->execute([$target['id']]);
    $ins = $db->prepare('INSERT INTO user_levels (user_id, level_id) VALUES (?, ?)');
    foreach ($levels as $lid) {
        $ins->execute([$target['id'], $lid]);
    }
    $db->commit();
    return [];
}
