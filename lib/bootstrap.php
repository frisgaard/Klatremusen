<?php
declare(strict_types=1);

// Lokale indstillinger (fx Facebook-adgang), som ikke ligger i git
if (is_file(__DIR__ . '/../config.local.php')) {
    require_once __DIR__ . '/../config.local.php';
}
require_once __DIR__ . '/../config.php';

date_default_timezone_set(APP_TIMEZONE);
mb_internal_encoding('UTF-8');

if (session_status() === PHP_SESSION_NONE) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('klatremusen_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => $https,
        'samesite' => 'Lax',
    ]);
    session_start();
    // Log ud efter inaktivitet
    if (isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > SESSION_IDLE_TIMEOUT) {
        $_SESSION = [];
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
    // Klubbens Facebook-side: side-id og et sideadgangstoken med tilladelsen pages_manage_posts
    'FACEBOOK_PAGE_ID'    => '',
    'FACEBOOK_PAGE_TOKEN' => '',
    'FACEBOOK_GRAPH_URL'  => 'https://graph.facebook.com/v19.0',
    // Skriv alle mails til denne fil (én JSON-linje pr. mail) – nyttigt til fejlsøgning
    'MAIL_LOG_FILE'       => '',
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
    $st = db()->prepare('SELECT id, name, start_date, end_date FROM schedules WHERE end_date >= ? ORDER BY start_date, name');
    $st->execute([date('Y-m-d')]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'start' => $r['start_date'], 'end' => $r['end_date']],
        $st->fetchAll());
}

/**
 * Alle kursuskategorier (hold), id => række med name, color, default_start, default_end
 * og level_ids (de instruktørniveauer kategorien kræver).
 */
function categories_all(bool $reload = false): array
{
    static $cache = null;
    if ($cache === null || $reload) {
        $cache = [];
        foreach (db()->query('SELECT * FROM categories ORDER BY position, name COLLATE NOCASE') as $c) {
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
    ], categories_all()));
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

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dir = dirname(DB_PATH);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $pdo = new PDO('sqlite:' . DB_PATH, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    migrate($pdo);
    return $pdo;
}

function migrate(PDO $pdo): void
{
    $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($version < 1) {
        migrate_v1($pdo);
    }
    if ($version < 2) {
        migrate_v2($pdo);
    }
    if ($version < 3) {
        migrate_v3($pdo);
    }
    if ($version < 4) {
        migrate_v4($pdo);
    }
    if ($version < 5) {
        migrate_v5($pdo);
    }
    if ($version < 6) {
        migrate_v6($pdo);
    }
    if ($version < 7) {
        migrate_v7($pdo);
    }
    if ($version < 8) {
        migrate_v8($pdo);
    }
    if ($version < 9) {
        migrate_v9($pdo);
    }
    if ($version < 10) {
        migrate_v10($pdo);
    }
    if ($version < 11) {
        migrate_v11($pdo);
    }
    if ($version < 12) {
        migrate_v12($pdo);
    }
    if ($version < 13) {
        migrate_v13($pdo);
    }
    if ($version < 14) {
        migrate_v14($pdo);
    }
    if ($version < 15) {
        migrate_v15($pdo);
    }
}

/**
 * v15: kursustyper får minimum varighed (timer, i halve timer), og kan holdes over flere gange
 * – evt. med krav om samme instruktør på alle gange. Et fast kursus husker antal gange og kravet,
 * som de var, da kurset blev oprettet.
 */
function migrate_v15(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec(<<<SQL
        ALTER TABLE categories ADD COLUMN min_hours REAL;
        ALTER TABLE categories ADD COLUMN sessions INTEGER NOT NULL DEFAULT 1;
        ALTER TABLE categories ADD COLUMN same_instructor INTEGER NOT NULL DEFAULT 0;
        ALTER TABLE polls ADD COLUMN sessions INTEGER NOT NULL DEFAULT 1;
        ALTER TABLE polls ADD COLUMN same_instructor INTEGER NOT NULL DEFAULT 0;
        PRAGMA user_version = 15;
    SQL);
    $pdo->commit();
}

/**
 * v14: et kursus kræver højst ét instruktørniveau. Kræver en kategori flere niveauer i samme
 * kæde (fx Instruktør 1 og Instruktør 2, der arver fra 1), beholdes kun det niveau, der arver
 * de andre – det giver samme krav. Niveauer i forskellige kæder røres ikke; dem skal en
 * administrator vælge imellem, næste gang kategorien gemmes.
 */
function migrate_v14(PDO $pdo): void
{
    $pdo->beginTransaction();
    $parent = [];
    foreach ($pdo->query('SELECT id, parent_id FROM instructor_levels') as $r) {
        $parent[(int)$r['id']] = $r['parent_id'] !== null ? (int)$r['parent_id'] : null;
    }
    $ancestors = function (int $id) use ($parent): array {
        $out = [];
        for ($p = $parent[$id] ?? null; $p !== null && !isset($out[$p]); $p = $parent[$p] ?? null) {
            $out[$p] = true;
        }
        return $out;
    };
    $byCat = [];
    foreach ($pdo->query('SELECT category_id, level_id FROM category_levels') as $r) {
        $byCat[(int)$r['category_id']][] = (int)$r['level_id'];
    }
    $del = $pdo->prepare('DELETE FROM category_levels WHERE category_id = ? AND level_id != ?');
    foreach ($byCat as $cat => $levels) {
        if (count($levels) < 2) {
            continue;
        }
        foreach ($levels as $l) {
            $anc = $ancestors($l);
            if (!array_filter($levels, fn($o) => $o !== $l && !isset($anc[$o]))) {
                $del->execute([$cat, $l]);
                break;
            }
        }
    }
    $pdo->exec('PRAGMA user_version = 14');
    $pdo->commit();
}

/** v13: ønskede instruktører og max antal føl kan overskrives for det enkelte kursus (dato) */
function migrate_v13(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec(<<<SQL
        ALTER TABLE options ADD COLUMN instructors_wanted INTEGER;
        ALTER TABLE options ADD COLUMN trainees_max INTEGER;
        PRAGMA user_version = 13;
    SQL);
    $pdo->commit();
}

/**
 * v12: afstemninger og vagtplaner meldes færdige. Nye afstemninger er kladder, som almindelige
 * brugere ikke kan se; eksisterende regnes som færdigmeldte.
 */
function migrate_v12(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec(<<<SQL
        ALTER TABLE polls ADD COLUMN published_at TEXT;
        ALTER TABLE polls ADD COLUMN published_by INTEGER REFERENCES users(id) ON DELETE SET NULL;
        ALTER TABLE schedules ADD COLUMN published_at TEXT;
        ALTER TABLE schedules ADD COLUMN published_by INTEGER REFERENCES users(id) ON DELETE SET NULL;
        UPDATE polls SET published_at = created_at;
        PRAGMA user_version = 12;
    SQL);
    $pdo->commit();
}

/**
 * v11: hjælpere pr. vagt og godkendelse af, at føl/hjælpere står alene uden instruktør
 * (kræver mindst 2 og en administrator eller koordinator).
 */
function migrate_v11(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec(<<<SQL
        ALTER TABLE options ADD COLUMN helpers INTEGER NOT NULL DEFAULT 0;
        ALTER TABLE options ADD COLUMN solo_approved_by INTEGER REFERENCES users(id) ON DELETE SET NULL;
        ALTER TABLE options ADD COLUMN solo_approved_at TEXT;
        PRAGMA user_version = 11;
    SQL);
    $pdo->commit();
}

/**
 * v10: alle afbud skal godkendes. Afbud i god tid tilbydes andre (offered), og den der
 * overtager vagten gemmes (replaced_by). Kurser kan tillade hjælpere med sikringskursus,
 * og bemandingsadvarsler 4 dage før gemmes i staffing_alerts.
 */
function migrate_v10(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec(<<<SQL
        ALTER TABLE assignment_cancellations ADD COLUMN offered INTEGER NOT NULL DEFAULT 0;
        ALTER TABLE assignment_cancellations ADD COLUMN replaced_by INTEGER REFERENCES users(id) ON DELETE SET NULL;
        ALTER TABLE categories ADD COLUMN helpers_allowed INTEGER NOT NULL DEFAULT 0;
        CREATE TABLE IF NOT EXISTS staffing_alerts (
            option_id INTEGER PRIMARY KEY REFERENCES options(id) ON DELETE CASCADE,
            channel   TEXT NOT NULL,
            ok        INTEGER NOT NULL DEFAULT 0,
            missing   INTEGER NOT NULL DEFAULT 0,
            detail    TEXT NOT NULL DEFAULT '',
            sent_at   TEXT NOT NULL
        );
        PRAGMA user_version = 10;
    SQL);
    $pdo->commit();
}

/** v9: sene afbud skal godkendes – status pending / approved / rejected */
function migrate_v9(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec(<<<SQL
        ALTER TABLE assignment_cancellations ADD COLUMN status TEXT NOT NULL DEFAULT 'approved';
        ALTER TABLE assignment_cancellations ADD COLUMN decided_by INTEGER REFERENCES users(id) ON DELETE SET NULL;
        ALTER TABLE assignment_cancellations ADD COLUMN decided_at TEXT;
        CREATE INDEX IF NOT EXISTS idx_cancellations_status ON assignment_cancellations(status);
        PRAGMA user_version = 9;
    SQL);
    $pdo->commit();
}

/** v8: afbud – en tildelt instruktør eller et føl melder fra en vagt */
function migrate_v8(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS assignment_cancellations (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            option_id  INTEGER NOT NULL REFERENCES options(id) ON DELETE CASCADE,
            user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            as_trainee INTEGER NOT NULL DEFAULT 0,
            reason     TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_cancellations_option ON assignment_cancellations(option_id);
        PRAGMA user_version = 8;
    SQL);
    $pdo->commit();
}

/**
 * v7: vagtplaner (en måned eller et halvår), afstemningstyper (forslag til datoer / fast kursus
 * i vagtplan) med én kategori pr. afstemning og en dato for tildeling af vagter.
 */
function migrate_v7(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS schedules (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            name        TEXT NOT NULL UNIQUE COLLATE NOCASE,
            period_type TEXT NOT NULL,
            year        INTEGER NOT NULL,
            period      INTEGER NOT NULL,
            start_date  TEXT NOT NULL,
            end_date    TEXT NOT NULL,
            created_by  INTEGER REFERENCES users(id) ON DELETE SET NULL,
            created_at  TEXT NOT NULL
        );
        ALTER TABLE polls ADD COLUMN kind TEXT;
        ALTER TABLE polls ADD COLUMN category_id INTEGER REFERENCES categories(id) ON DELETE SET NULL;
        ALTER TABLE polls ADD COLUMN schedule_id INTEGER REFERENCES schedules(id) ON DELETE SET NULL;
        ALTER TABLE polls ADD COLUMN assign_date TEXT;
        CREATE INDEX IF NOT EXISTS idx_options_date ON options(date);
        CREATE INDEX IF NOT EXISTS idx_polls_schedule ON polls(schedule_id);
        PRAGMA user_version = 7;
    SQL);
    $pdo->commit();
}

/**
 * v6: ønsket antal instruktører og max antal føl pr. kursus, føl-status på brugere
 * og tildeling af instruktører/føl til de enkelte datoer.
 */
function migrate_v6(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec(<<<SQL
        ALTER TABLE categories ADD COLUMN instructors_wanted INTEGER;
        ALTER TABLE categories ADD COLUMN trainees_max INTEGER;
        ALTER TABLE users ADD COLUMN trainee_mode TEXT;
        ALTER TABLE users ADD COLUMN trainee_courses INTEGER;
        ALTER TABLE users ADD COLUMN trainee_until TEXT;
        ALTER TABLE users ADD COLUMN trainee_since TEXT;
        CREATE TABLE IF NOT EXISTS assignments (
            option_id   INTEGER NOT NULL REFERENCES options(id) ON DELETE CASCADE,
            user_id     INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            as_trainee  INTEGER NOT NULL DEFAULT 0,
            assigned_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
            created_at  TEXT NOT NULL,
            PRIMARY KEY (option_id, user_id)
        );
        CREATE INDEX IF NOT EXISTS idx_assignments_user ON assignments(user_id);
        PRAGMA user_version = 6;
    SQL);
    $pdo->commit();
}

/**
 * v5: niveauerne bliver hierarkiske. Et niveau kan arve fra ét andet niveau
 * og kan dermed alt det niveau kan (og det, det selv arver, osv.).
 */
function migrate_v5(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec('ALTER TABLE instructor_levels ADD COLUMN parent_id INTEGER REFERENCES instructor_levels(id) ON DELETE SET NULL');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_levels_parent ON instructor_levels(parent_id)');
    $pdo->exec('PRAGMA user_version = 5');
    $pdo->commit();
}

/**
 * v4: instruktørniveauer og kursuskategorier i databasen.
 * De fire hold fra v3 (Ny i klatring, K1, K2, Multi Pitch) flyttes over med deres standardtider.
 * Den gamle kolonne options.category bruges ikke længere (SQLite kan ikke altid slette kolonner).
 */
function migrate_v4(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS instructor_levels (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            name       TEXT NOT NULL UNIQUE COLLATE NOCASE,
            created_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS user_levels (
            user_id  INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            level_id INTEGER NOT NULL REFERENCES instructor_levels(id) ON DELETE CASCADE,
            PRIMARY KEY (user_id, level_id)
        );
        CREATE TABLE IF NOT EXISTS categories (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            name          TEXT NOT NULL UNIQUE COLLATE NOCASE,
            color         TEXT NOT NULL DEFAULT 'gray',
            default_start TEXT,
            default_end   TEXT,
            position      INTEGER NOT NULL DEFAULT 0,
            created_at    TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS category_levels (
            category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
            level_id    INTEGER NOT NULL REFERENCES instructor_levels(id) ON DELETE CASCADE,
            PRIMARY KEY (category_id, level_id)
        );
        CREATE INDEX IF NOT EXISTS idx_category_levels_level ON category_levels(level_id);
        ALTER TABLE options ADD COLUMN category_id INTEGER REFERENCES categories(id) ON DELETE SET NULL;
        CREATE INDEX IF NOT EXISTS idx_options_category ON options(category_id);
    SQL);
    $ts = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
    $ins = $pdo->prepare('INSERT INTO categories (name, color, default_start, default_end, position, created_at) VALUES (?,?,?,?,?,?)');
    $old = [
        'ny'         => ['Ny i klatring', 'pink', '18:00', '21:00'],
        'k1'         => ['K1', 'indigo', '17:00', '21:00'],
        'k2'         => ['K2', 'green', null, null],
        'multipitch' => ['Multi Pitch', 'orange', null, null],
    ];
    $pos = 0;
    $upd = $pdo->prepare('UPDATE options SET category_id = ?, category = NULL WHERE category = ?');
    foreach ($old as $key => [$name, $color, $start, $end]) {
        $ins->execute([$name, $color, $start, $end, ++$pos, $ts]);
        $upd->execute([(int)$pdo->lastInsertId(), $key]);
    }
    $pdo->exec('PRAGMA user_version = 4');
    $pdo->commit();
}

/** v3: hold (K1 / Ny i klatring) pr. dato */
function migrate_v3(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec('ALTER TABLE options ADD COLUMN category TEXT');
    $pdo->exec('PRAGMA user_version = 3');
    $pdo->commit();
}

function migrate_v1(PDO $pdo): void
{
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS polls (
            id               TEXT PRIMARY KEY,
            admin_key        TEXT NOT NULL,
            title            TEXT NOT NULL,
            description      TEXT NOT NULL DEFAULT '',
            location         TEXT NOT NULL DEFAULT '',
            author_name      TEXT NOT NULL DEFAULT '',
            type             TEXT NOT NULL CHECK (type IN ('date','text')),
            allow_maybe      INTEGER NOT NULL DEFAULT 1,
            hide_results     INTEGER NOT NULL DEFAULT 0,
            limit_per_option INTEGER,
            deadline         TEXT,
            closed           INTEGER NOT NULL DEFAULT 0,
            final_option_id  INTEGER,
            created_at       TEXT NOT NULL,
            updated_at       TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS options (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            poll_id    TEXT NOT NULL REFERENCES polls(id) ON DELETE CASCADE,
            position   INTEGER NOT NULL DEFAULT 0,
            label      TEXT NOT NULL DEFAULT '',
            date       TEXT,
            start_time TEXT,
            end_time   TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_options_poll ON options(poll_id);
        CREATE TABLE IF NOT EXISTS participants (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            poll_id    TEXT NOT NULL REFERENCES polls(id) ON DELETE CASCADE,
            name       TEXT NOT NULL,
            edit_token TEXT NOT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_participants_poll ON participants(poll_id);
        CREATE TABLE IF NOT EXISTS votes (
            participant_id INTEGER NOT NULL REFERENCES participants(id) ON DELETE CASCADE,
            option_id      INTEGER NOT NULL REFERENCES options(id) ON DELETE CASCADE,
            value          INTEGER NOT NULL CHECK (value IN (0,1,2)),
            PRIMARY KEY (participant_id, option_id)
        );
        CREATE INDEX IF NOT EXISTS idx_votes_option ON votes(option_id);
        CREATE TABLE IF NOT EXISTS comments (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            poll_id    TEXT NOT NULL REFERENCES polls(id) ON DELETE CASCADE,
            name       TEXT NOT NULL,
            body       TEXT NOT NULL,
            created_at TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_comments_poll ON comments(poll_id);
        PRAGMA user_version = 1;
    SQL);
}

/** v2: brugere, roller, invitationer, FIDO2-nøgler og backup-koder */
function migrate_v2(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS users (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            email           TEXT NOT NULL UNIQUE COLLATE NOCASE,
            name            TEXT NOT NULL,
            password_hash   TEXT NOT NULL,
            role            TEXT NOT NULL CHECK (role IN ('admin','coordinator','user')),
            session_version INTEGER NOT NULL DEFAULT 1,
            created_at      TEXT NOT NULL,
            last_login_at   TEXT
        );
        CREATE TABLE IF NOT EXISTS user_tokens (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            type        TEXT NOT NULL CHECK (type IN ('invite','reset')),
            token_hash  TEXT NOT NULL UNIQUE,
            email       TEXT NOT NULL,
            name        TEXT NOT NULL DEFAULT '',
            role        TEXT,
            user_id     INTEGER REFERENCES users(id) ON DELETE CASCADE,
            created_by  INTEGER REFERENCES users(id) ON DELETE SET NULL,
            created_at  TEXT NOT NULL,
            expires_at  TEXT NOT NULL,
            used_at     TEXT
        );
        CREATE TABLE IF NOT EXISTS webauthn_credentials (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id       INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            credential_id TEXT NOT NULL UNIQUE,
            public_key    TEXT NOT NULL,
            sign_count    INTEGER NOT NULL DEFAULT 0,
            name          TEXT NOT NULL DEFAULT '',
            created_at    TEXT NOT NULL,
            last_used_at  TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_webauthn_user ON webauthn_credentials(user_id);
        CREATE TABLE IF NOT EXISTS backup_codes (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id   INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            code_hash TEXT NOT NULL,
            used_at   TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_backup_user ON backup_codes(user_id);
        CREATE TABLE IF NOT EXISTS auth_failures (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            k          TEXT NOT NULL,
            created_at INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_auth_failures ON auth_failures(k, created_at);
        ALTER TABLE polls ADD COLUMN owner_id INTEGER REFERENCES users(id) ON DELETE SET NULL;
        ALTER TABLE participants ADD COLUMN user_id INTEGER REFERENCES users(id) ON DELETE SET NULL;
        CREATE UNIQUE INDEX IF NOT EXISTS idx_participants_user ON participants(poll_id, user_id);
        ALTER TABLE comments ADD COLUMN user_id INTEGER REFERENCES users(id) ON DELETE SET NULL;
        PRAGMA user_version = 2;
    SQL);
    $pdo->commit();
}

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/shifts.php';
require_once __DIR__ . '/publish.php';

function now(): string
{
    return (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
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
