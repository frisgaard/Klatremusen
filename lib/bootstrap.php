<?php
declare(strict_types=1);

// Lokale indstillinger (fx Facebook-adgang), som ikke ligger i git
if (is_file(__DIR__ . '/../config.local.php')) {
    require_once __DIR__ . '/../config.local.php';
}
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/errors.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/tenant.php';

date_default_timezone_set(APP_TIMEZONE);
mb_internal_encoding('UTF-8');

/*
 * Hvilken klub gælder forespørgslen? Afgøres af værtsnavnet. Kontrolpanelets sider (control/)
 * definerer KM_CONTROL_PAGE og findes kun på hoveddomænet; klubbens sider kun på subdomænerne.
 * Kommandolinjen vælger selv installation med tenant_select().
 */
if (PHP_SAPI !== 'cli') {
    $__ctx = resolve_host((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($__ctx[0] === 'unknown') {
        plain_error_page(404, 'Ukendt adresse', 'Der findes ingen klatremusen-installation på denne adresse.');
    }
    if ($__ctx[0] === 'suspended') {
        plain_error_page(503, 'Lukket', 'Installationen for ' . $__ctx[1]['name'] . ' er midlertidigt lukket.');
    }
    if ($__ctx[0] === 'control' && !defined('KM_CONTROL_PAGE')) {
        header('Location: ' . control_url() . '/');
        exit;
    }
    if ($__ctx[0] === 'tenant' && defined('KM_CONTROL_PAGE')) {
        plain_error_page(404, 'Ikke fundet', 'Siden findes ikke.');
    }
    tenant_select($__ctx[0] === 'tenant' ? $__ctx[1] : null);
    define('KM_CONTEXT', $__ctx[0] === 'tenant' ? 'tenant:' . $__ctx[1]['id'] . ':' . $__ctx[1]['slug'] : 'control');
    unset($__ctx);
}

if (PHP_SAPI !== 'cli' && !defined('KM_NO_SESSION') && session_status() === PHP_SESSION_NONE) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    // Cookien gælder kun det værtsnavn, den er sat på (intet Domain), så en klubs session
    // sendes aldrig til en anden klub eller til kontrolpanelet – og kun stien /musen/, så andre
    // systemer på samme subdomæne ikke får den (bag klubbens eget domæne er stien roden)
    session_name(KM_CONTEXT === 'control' ? 'km_control' : 'km_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => public_path() . '/',
        'httponly' => true,
        'secure'   => $https,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');   // ukendte session-id'er afvises (session fixation)
    session_start();
    // En session hører til præcis én klub (eller kontrolpanelet). Et session-id fra en anden
    // klub – fx kopieret over i en cookie – giver en ny, tom session. Den anden klubs session
    // lades urørt, så den rigtige bruger ikke bliver logget ud.
    if (($_SESSION['ctx'] ?? null) !== KM_CONTEXT) {
        if ($_SESSION) {
            session_abort();
            session_id(session_create_id());
            session_start();
        } else {
            session_regenerate_id(true);
        }
        $_SESSION = ['ctx' => KM_CONTEXT];
    }
    // Log ud efter inaktivitet
    if (isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > SESSION_IDLE_TIMEOUT) {
        $_SESSION = ['ctx' => KM_CONTEXT];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = time();
}

// Sikkerhedsheadere (admin-nøglen står i URL'en, så den må ikke lække via Referer)
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: SAMEORIGIN');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");

/** Farver, som en kursuskategori kan vises med (nøglen bruges som CSS-klasse cat-<nøgle>) */
const CATEGORY_COLORS = [
    'indigo' => 'Blå', 'pink' => 'Lyserød', 'green' => 'Grøn', 'orange' => 'Orange', 'purple' => 'Lilla',
    'teal' => 'Turkis', 'red' => 'Rød', 'yellow' => 'Gul', 'gray' => 'Grå',
];

/*
 * Indstillinger med standardværdier. De kan sættes i config.local.php, fx
 *   define('FACEBOOK_PAGE_ID', '1234567890');
 */
$__defaults = [
    // Afbud mindst så mange dage før vagten tilbydes andre, der kan overtage vagten.
    // Senere afbud skal godkendes af en administrator eller koordinator.
    'CANCEL_NOTICE_DAYS'  => 7,
    // Så mange dage før et event tjekkes det, om der er nok instruktører (bin/cron.php)
    'STAFFING_ALERT_DAYS' => 4,
    // Standard for klubbens Facebook-side (side-id og sideadgangstoken med pages_manage_posts).
    // Hver klub sætter normalt sine egne under "Indstillinger".
    'FACEBOOK_PAGE_ID'    => '',
    'FACEBOOK_PAGE_TOKEN' => '',
    'FACEBOOK_GRAPH_URL'  => 'https://graph.facebook.com/v19.0',
    // Skriv alle mails til denne fil (én JSON-linje pr. mail) – nyttigt til fejlsøgning
    'MAIL_LOG_FILE'       => '',
    // Send mails via SMTP med login (fx webhotellets mailserver). Tom SMTP_HOST = PHP's mail().
    'SMTP_HOST'           => '',
    'SMTP_PORT'           => 587,
    'SMTP_SECURE'         => 'tls',   // 'tls' = STARTTLS (port 587), 'ssl' (port 465), 'none'
    'SMTP_USER'           => '',
    'SMTP_PASS'           => '',
    'SMTP_TIMEOUT'        => 15,
    'SMTP_VERIFY_PEER'    => true,    // tjek serverens certifikat
];
foreach ($__defaults as $__k => $__v) {
    if (!defined($__k)) {
        define($__k, $__v);
    }
}
unset($__defaults, $__k, $__v);

const POLL_KINDS = [
    'suggest' => 'Forslag til datoer',
    'fixed'   => 'Fast kursus i vagtplan',
];

const MONTH_NAMES = ['januar', 'februar', 'marts', 'april', 'maj', 'juni', 'juli', 'august',
                     'september', 'oktober', 'november', 'december'];

/**
 * Navn og datoer for en vagtplanperiode.
 * $type 'month' (period 1–12) eller 'half' (period 1–2). Returnerer [navn, første dag, sidste dag].
 */
function schedule_period(string $type, int $year, int $period): array
{
    if ($type === 'month') {
        $start = sprintf('%04d-%02d-01', $year, $period);
        return [ucfirst(MONTH_NAMES[$period - 1]) . ' ' . $year, $start, date('Y-m-t', strtotime($start))];
    }
    return $period === 1
        ? ["1. halvår $year", "$year-01-01", "$year-06-30"]
        : ["2. halvår $year", "$year-07-01", "$year-12-31"];
}

/** Vagtplaner der ikke er slut endnu (til valg ved oprettelse af faste kurser) */
function schedules_open(): array
{
    $st = db()->prepare('SELECT * FROM schedules WHERE end_date >= ? ORDER BY start_date, name');
    $st->execute([date('Y-m-d')]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'start' => $r['start_date'], 'end' => $r['end_date'],
                                'deadline' => $r['deadline'], 'assign_date' => $r['assign_date'], 'deadline_passed' => schedule_deadline_passed($r)],
        $st->fetchAll());
}

/**
 * Alle kursuskategorier (hold), id => række med name, color, default_start, default_end
 * og level_ids (de instruktørniveauer kategorien kræver).
 */
function categories_all(bool $reload = false): array
{
    static $cache = null, $gen = -1;
    if ($cache === null || $reload || $gen !== cache_gen()) {
        $cache = [];
        $gen = cache_gen();
        foreach (db()->query('SELECT * FROM categories ORDER BY position, name') as $c) {
            $c['id'] = (int)$c['id'];
            $c['level_ids'] = [];
            $cache[$c['id']] = $c;
        }
        foreach (db()->query('SELECT category_id, level_id FROM category_levels') as $r) {
            if (isset($cache[(int)$r['category_id']])) {
                $cache[(int)$r['category_id']]['level_ids'][] = (int)$r['level_id'];
            }
        }
    }
    return $cache;
}

/** Kategorierne i den form, som formularer og JavaScript bruger */
function categories_public(): array
{
    return array_values(array_map(fn($c) => [
        'id' => $c['id'], 'name' => $c['name'], 'color' => $c['color'],
        'start' => $c['default_start'], 'end' => $c['default_end'],
        'instructors_wanted' => $c['instructors_wanted'] !== null ? (int)$c['instructors_wanted'] : null,
        'trainees_max' => $c['trainees_max'] !== null ? (int)$c['trainees_max'] : null,
        'min_hours' => $c['min_hours'] !== null ? (float)$c['min_hours'] : null,
        'sessions' => (int)$c['sessions'], 'same_instructor' => (bool)$c['same_instructor'],
    ] + category_gap($c), categories_all()));
}

/**
 * Fast interval mellem gangene på et kursus over flere gange:
 * gap (antal), gap_unit ('day' eller 'week') og gap_days (i dage), eller null hvis datoerne er frie.
 */
function category_gap(array $c): array
{
    $n = isset($c['session_gap']) ? (int)$c['session_gap'] : 0;
    $unit = ($c['session_gap_unit'] ?? '') === 'week' ? 'week' : 'day';
    if ((int)$c['sessions'] < 2 || $n < 1) {
        return ['gap' => null, 'gap_unit' => null, 'gap_days' => null];
    }
    return ['gap' => $n, 'gap_unit' => $unit, 'gap_days' => $unit === 'week' ? $n * 7 : $n];
}

/** "hver 7. dag", "hver uge", "hver 2. uge", "hver dag" */
function gap_text(int $n, string $unit): string
{
    $w = $unit === 'week' ? 'uge' : 'dag';
    return $n === 1 ? "hver $w" : "hver $n. $w";
}

/** Timer på dansk: 2 -> "2 timer", 2.5 -> "2,5 timer", 1 -> "1 time" */
function hours_text(float $h): string
{
    $n = rtrim(rtrim(number_format($h, 1, ',', ''), '0'), ',');
    return $n . ($h == 1.0 ? ' time' : ' timer');
}

/**
 * Tjek et kursus' tidsrum mod kursustypen: hele dagen kan kun vælges for kursustyper uden
 * standardtidsrum, et tidsrum skal have både start og slut, og det skal vare mindst kursustypens
 * minimum. Returnerer [start, slut] (null, null = hele dagen).
 */
function course_times(?int $catId, string $s, string $e, bool $allDay): array
{
    $cat = $catId !== null ? (categories_all()[$catId] ?? null) : null;
    if (($s === '') !== ($e === '')) {
        throw new ApiError('Angiv både start- og sluttidspunkt' . ($cat ? ' – eller vælg hele dagen' : '') . '.', 422);
    }
    if ($s === '') {
        if ($cat && $cat['default_start']) {
            if ($allDay) {
                throw new ApiError($cat['name'] . ' har et standardtidsrum, så kurset skal have et tidsrum. Hele dagen kan kun vælges for kursustyper uden standardtidsrum.', 422);
            }
            return [$cat['default_start'], $cat['default_end']];   // forudfyldt med standarden
        }
        return [null, null];   // hele dagen
    }
    if ($cat && $cat['min_hours'] !== null) {
        $min = (float)$cat['min_hours'];
        $len = (strtotime("2000-01-01 $e") - strtotime("2000-01-01 $s")) / 3600;
        if ($len + 1e-9 < $min) {
            throw new ApiError($cat['name'] . ' skal vare mindst ' . hours_text($min) . " ({$s}–{$e} er " . hours_text($len) . ').', 422);
        }
    }
    return [$s, $e];
}

function category_label($id): string
{
    return categories_all()[(int)$id]['name'] ?? '';
}

function category_color($id): string
{
    return categories_all()[(int)$id]['color'] ?? 'gray';
}

/**
 * Bemandingsmål for et kursus (en dato): kursets egne værdier, hvis de er sat, ellers kategoriens.
 * Returnerer de gældende værdier samt kursets egne og kategoriens hver for sig.
 */
function option_targets(array $o): array
{
    $cat = ($o['category_id'] ?? null) !== null ? (categories_all()[(int)$o['category_id']] ?? null) : null;
    $int = fn($v) => $v !== null && $v !== '' ? (int)$v : null;
    $catW = $cat ? $int($cat['instructors_wanted']) : null;
    $catT = $cat ? $int($cat['trainees_max']) : null;
    $ownW = $int($o['instructors_wanted'] ?? null);
    $ownT = $int($o['trainees_max'] ?? null);
    return [
        'instructors_wanted' => $ownW ?? $catW, 'trainees_max' => $ownT ?? $catT,
        'own_wanted' => $ownW, 'own_max' => $ownT, 'cat_wanted' => $catW, 'cat_max' => $catT,
    ];
}

/** [start, slut] for kategoriens standardtidsrum, eller [null, null] (= hele dagen) */
function category_default_times($id): array
{
    $c = categories_all()[(int)$id] ?? null;
    return $c && $c['default_start'] ? [$c['default_start'], $c['default_end']] : [null, null];
}

final class ApiError extends RuntimeException
{
    public function __construct(string $message, int $status = 400)
    {
        parent::__construct($message, $status);
    }
}

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/shifts.php';
require_once __DIR__ . '/publish.php';
require_once __DIR__ . '/schedule.php';
require_once __DIR__ . '/single.php';
require_once __DIR__ . '/signup.php';
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/certs.php';

// En support-session kan ikke logge ind, oprette konti eller rette "sin egen" konto
if (PHP_SAPI !== 'cli' && !defined('KM_CONTROL_PAGE') && !empty($_SESSION['support'])
    && in_array(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), ['login.php', 'setup.php', 'accept.php', 'account.php'], true)
    && support_session()) {
    header('Location: ./');
    exit;
}

function now(): string
{
    return (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
}

/** Sammenlign titler i alfabetisk orden uden forskel på store og små bogstaver; "K2" før "K10", æøå sidst */
function compare_titles(string $a, string $b): int
{
    $key = fn(string $s): string => strtr(mb_strtolower($s), ['æ' => '{1', 'ø' => '{2', 'å' => '{3']);   // { kommer efter z
    return strnatcmp($key($a), $key($b));
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function random_id(int $length = 10): string
{
    $alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max = strlen($alphabet) - 1;
    $id = '';
    for ($i = 0; $i < $length; $i++) {
        $id .= $alphabet[random_int(0, $max)];
    }
    return $id;
}

function valid_poll_id(string $id): bool
{
    return (bool)preg_match('/^[A-Za-z0-9]{6,20}$/', $id);
}

function find_poll(string $id): ?array
{
    if (!valid_poll_id($id)) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM polls WHERE id = ?');
    $st->execute([$id]);
    $poll = $st->fetch();
    return $poll ?: null;
}

function deadline_passed(array $poll): bool
{
    if (empty($poll['deadline'])) {
        return false;
    }
    $d = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $poll['deadline']);
    return $d !== false && $d < new DateTimeImmutable('now');
}

function fetch_options(array $poll): array
{
    $order = $poll['type'] === 'date'
        ? "date, COALESCE(start_time, ''), COALESCE(end_time, ''), id"
        : 'position, id';
    $st = db()->prepare("SELECT * FROM options WHERE poll_id = ? ORDER BY $order");
    $st->execute([$poll['id']]);
    return $st->fetchAll();
}

function option_label(array $o, string $type): string
{
    if ($type !== 'date') {
        return $o['label'];
    }
    static $days = ['søn.', 'man.', 'tirs.', 'ons.', 'tors.', 'fre.', 'lør.'];
    static $months = ['jan.', 'feb.', 'mar.', 'apr.', 'maj', 'jun.', 'jul.', 'aug.', 'sep.', 'okt.', 'nov.', 'dec.'];
    $d = new DateTimeImmutable($o['date']);
    $s = $days[(int)$d->format('w')] . ' ' . $d->format('j') . '. ' . $months[(int)$d->format('n') - 1] . ' ' . $d->format('Y');
    if (!empty($o['start_time'])) {
        $s .= ' ' . $o['start_time'] . (!empty($o['end_time']) ? '–' . $o['end_time'] : '');
    }
    if (category_label($o['category_id'] ?? null) !== '') {
        $s .= ' (' . category_label($o['category_id']) . ')';
    }
    return $s;
}
