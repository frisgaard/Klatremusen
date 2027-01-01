<?php
declare(strict_types=1);

/*
 * Brugere, roller og login.
 *
 * Roller:
 *   admin       – alt, inkl. brugeradministration
 *   coordinator – kan oprette og administrere egne afstemninger
 *   user        – kan stemme og kommentere
 *
 * Rollerne admin og coordinator skal aktiveres efter login og gælder i højst 4 timer ad gangen.
 * Administratorer og koordinatorer skal bruge to-faktor (FIDO2-nøgle eller backup-kode).
 * Sessionen markeres med $_SESSION['mfa'] = true, når andet trin er gennemført.
 */

const ROLES = ['admin' => 'Administrator', 'coordinator' => 'Koordinator', 'user' => 'Bruger'];
const MFA_ROLES = ['admin', 'coordinator'];

function role_label(string $role): string
{
    return ROLES[$role] ?? $role;
}

function role_requires_mfa(string $role): bool
{
    return in_array($role, MFA_ROLES, true);
}

function can_create_polls(?array $u): bool
{
    return $u !== null && in_array($u['role'], ['admin', 'coordinator'], true);
}

function is_site_admin(?array $u): bool
{
    return $u !== null && $u['role'] === 'admin';
}

/** Administratorer og koordinatorer – kan se siderne for niveauer og kursuskategorier */
function is_staff(?array $u): bool
{
    return $u !== null && in_array($u['role'], ['admin', 'coordinator'], true);
}

/*
 * Instruktørniveauer
 *
 * En kursuskategori kan kræve et eller flere instruktørniveauer. En almindelig bruger kan
 * "dække" en kategori, når brugeren har ALLE de niveauer, kategorien kræver. Almindelige
 * brugere ser kun afstemninger, hvor de kan dække alle datoer. Koordinatorer og
 * administratorer ser alle afstemninger.
 */

/** SQL-betingelse for afstemningen p: brugeren (parameter ?) kan dække alle dens datoer */
/**
 * Alle niveauer en bruger har i praksis: de tildelte plus alt de arver
 * (forælder, forælderens forælder osv.). Bruges som underforespørgsel med brugerens id som parameter.
 */
const USER_EFFECTIVE_LEVELS_SQL = 'WITH RECURSIVE eff(id) AS (
        SELECT ul.level_id FROM user_levels ul WHERE ul.user_id = ?
        UNION
        SELECT l.parent_id FROM instructor_levels l JOIN eff ON l.id = eff.id WHERE l.parent_id IS NOT NULL
    ) SELECT id FROM eff';

/** Afstemningen (alias p) indeholder intet kursus, som brugeren ikke kan dække */
const POLL_COVERABLE_SQL = 'NOT EXISTS (
    SELECT 1 FROM options o
    JOIN category_levels cl ON cl.category_id = o.category_id
    WHERE o.poll_id = p.id
      AND cl.level_id NOT IN (' . USER_EFFECTIVE_LEVELS_SQL . ')
)';

/** Almindelige brugere ser kun færdigmeldte afstemninger, som de kan dække (alias p, brugerens id som parameter) */
const POLL_VISIBLE_SQL = 'p.published_at IS NOT NULL AND ' . POLL_COVERABLE_SQL;

function can_view_poll(array $poll, ?array $u): bool
{
    if (!$u) {
        return false;
    }
    if ($u['role'] !== 'user') {
        return true;
    }
    $st = db()->prepare('SELECT 1 FROM polls p WHERE p.id = ? AND ' . POLL_VISIBLE_SQL);
    $st->execute([$poll['id'], $u['id']]);
    return (bool)$st->fetchColumn();
}

/**
 * Har brugeren selv de niveauer, alle afstemningens kurser kræver? Gælder alle roller: koordinatorer
 * og administratorer kan se alle afstemninger, men kun svare på dem, de har niveau til.
 */
function can_cover_poll(array $poll, int $userId): bool
{
    static $cache = [], $gen = -1;
    if ($gen !== cache_gen()) {
        $cache = [];
        $gen = cache_gen();
    }
    $k = $poll['id'] . ':' . $userId;
    if (!isset($cache[$k])) {
        $st = db()->prepare('SELECT 1 FROM polls p WHERE p.id = ? AND ' . POLL_COVERABLE_SQL);
        $st->execute([$poll['id'], $userId]);
        $cache[$k] = (bool)$st->fetchColumn();
    }
    return $cache[$k];
}

/** Navnene på de niveauer, brugeren mangler for at kunne svare på afstemningen */
function missing_level_names(array $poll, int $userId): array
{
    $st = db()->prepare('SELECT DISTINCT l.name FROM options o JOIN category_levels cl ON cl.category_id = o.category_id
                         JOIN instructor_levels l ON l.id = cl.level_id
                         WHERE o.poll_id = ? AND cl.level_id NOT IN (' . USER_EFFECTIVE_LEVELS_SQL . ') ORDER BY l.name');
    $st->execute([$poll['id'], $userId]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/** Navnene på de niveauer brugeren har fået tildelt */
function user_level_names(int $userId): array
{
    $st = db()->prepare('SELECT l.name FROM user_levels ul JOIN instructor_levels l ON l.id = ul.level_id
                         WHERE ul.user_id = ? ORDER BY l.name');
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/** Navnene på de niveauer brugeren har gennem arv, men ikke har fået tildelt direkte */
function user_inherited_level_names(int $userId): array
{
    $st = db()->prepare('SELECT name FROM instructor_levels WHERE id IN (' . USER_EFFECTIVE_LEVELS_SQL . ')
                         AND id NOT IN (SELECT level_id FROM user_levels WHERE user_id = ?) ORDER BY name');
    $st->execute([$userId, $userId]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/* ---------- Føl ---------- */

const TRAINEE_MODES = [
    'manual'  => 'Indtil det fjernes',
    'courses' => 'Til et antal tildelte kurser',
    'date'    => 'Indtil en dato',
];

/**
 * Ophæv føl-status, der er udløbet: datoen er nået, eller brugeren har fået det valgte
 * antal kurser tildelt som føl, siden status blev sat. Kaldes før føl-status læses.
 */
function expire_trainees(): void
{
    static $gen = -1;
    if ($gen === cache_gen()) {
        return;
    }
    $gen = cache_gen();
    db()->prepare("UPDATE users SET trainee_mode = NULL, trainee_courses = NULL, trainee_until = NULL, trainee_since = NULL
        WHERE (trainee_mode = 'date' AND trainee_until <= ?)
           OR (trainee_mode = 'courses' AND trainee_courses <= (
                SELECT COUNT(*) FROM assignments a
                WHERE a.user_id = users.id AND a.as_trainee = 1 AND a.created_at >= users.trainee_since))")
        ->execute([date('Y-m-d')]);
}

/** Antal kurser brugeren er tildelt som føl i den nuværende føl-periode */
function trainee_courses_done(int $userId, ?string $since): int
{
    if ($since === null) {
        return 0;
    }
    $st = db()->prepare('SELECT COUNT(*) FROM assignments WHERE user_id = ? AND as_trainee = 1 AND created_at >= ?');
    $st->execute([$userId, $since]);
    return (int)$st->fetchColumn();
}

/** Føl-status til visning, eller null hvis brugeren ikke er føl. $row skal være en frisk users-række. */
function trainee_info(array $row): ?array
{
    if (empty($row['trainee_mode'])) {
        return null;
    }
    return [
        'mode'    => $row['trainee_mode'],
        'courses' => $row['trainee_courses'] !== null ? (int)$row['trainee_courses'] : null,
        'until'   => $row['trainee_until'],
        'since'   => $row['trainee_since'],
        'done'    => trainee_courses_done((int)$row['id'], $row['trainee_since']),
    ];
}

/** id'erne på alle brugere, der lige nu er føl */
function trainee_user_ids(): array
{
    static $ids = null, $gen = -1;
    if ($ids === null || $gen !== cache_gen()) {
        $gen = cache_gen();
        expire_trainees();
        $ids = array_flip(array_map('intval',
            db()->query('SELECT id FROM users WHERE trainee_mode IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN)));
    }
    return $ids;
}

function is_trainee(int $userId): bool
{
    return isset(trainee_user_ids()[$userId]);
}

/**
 * Koordinatorer og administratorer med aktive rettigheder kan tildele vagter på alle afstemninger,
 * uanset hvem der er arrangør, og uanset deres egne niveauer. At svare kræver derimod altid niveauet
 * (can_cover_poll).
 */
function can_assign_shifts(?array $u): bool
{
    return is_staff($u);
}

function can_manage_poll(array $poll, ?array $u): bool
{
    if (!$u) {
        return false;
    }
    return $u['role'] === 'admin'
        || ($u['role'] === 'coordinator' && (int)($poll['owner_id'] ?? 0) === (int)$u['id']);
}

/* ------------------------------------------------------------------ session */

/*
 * Udvidede rettigheder: administratorer og koordinatorer har almindelige brugerrettigheder, når de
 * logger ind, og aktiverer selv deres rolle i et begrænset antal timer. session_user() giver den
 * aktive rolle i 'role' ('user', når intet er aktiveret), så alle sider og API-kald følger den.
 * Rollen i databasen ligger i real_role og bruges til alt om login og sikkerhedsnøgler.
 */

const ELEVATION_MIN_HOURS = 0.5;
const ELEVATION_MAX_HOURS = 4.0;   // også standardvalget
const ELEVATION_STEP_HOURS = 0.5;

/** Brugerens rolle i databasen, uanset hvad der er aktiveret */
function real_role(array $u): string
{
    return $u['real_role'] ?? $u['role'];
}

/** De roller, brugeren selv kan aktivere (højeste først) */
function elevation_roles(?array $u): array
{
    if (!$u || is_support($u)) {
        return [];
    }
    return match (real_role($u)) {
        'admin' => ['admin', 'coordinator'],
        'coordinator' => ['coordinator'],
        default => [],
    };
}

/** Har brugeren lige nu færre rettigheder end sin egentlige rolle? */
function can_elevate_further(?array $u): bool
{
    return $u !== null && elevation_roles($u) !== [] && $u['role'] !== real_role($u);
}

/** Aktivér en rolle i $hours timer. Returnerer false, hvis rollen eller varigheden ikke er tilladt. */
function start_elevation(string $role, string $hours): bool
{
    $u = current_user();
    if (!in_array($role, elevation_roles($u), true) || !preg_match('/^\d(\.\d)?$/', $hours)) {
        return false;
    }
    $h = (float)$hours;
    if ($h < ELEVATION_MIN_HOURS || $h > ELEVATION_MAX_HOURS || fmod($h, ELEVATION_STEP_HOURS) !== 0.0) {
        return false;
    }
    session_regenerate_id(true);
    $_SESSION['elevation'] = ['role' => $role, 'until' => time() + (int)($h * 3600)];
    return true;
}

function end_elevation(): void
{
    unset($_SESSION['elevation']);
}

/** Formularen til at aktivere udvidede rettigheder; $next er siden, man kommer tilbage til */
function elevation_form(array $u, string $next): string
{
    $roles = elevation_roles($u);
    $out = '<form method="post" action="elevate" class="elevate-form">' . csrf_field()
        . '<input type="hidden" name="next" value="' . h($next) . '">';
    if (count($roles) > 1) {
        $out .= '<select name="role" aria-label="Rolle">';
        foreach ($roles as $r) {
            $out .= '<option value="' . h($r) . '">' . h(role_label($r)) . '</option>';
        }
        $out .= '</select>';
    } else {
        $out .= '<input type="hidden" name="role" value="' . h($roles[0]) . '">';
    }
    $out .= '<select name="hours" aria-label="Varighed">';
    for ($h = ELEVATION_MIN_HOURS; $h <= ELEVATION_MAX_HOURS; $h += ELEVATION_STEP_HOURS) {
        $out .= '<option value="' . $h . '"' . ($h === ELEVATION_MAX_HOURS ? ' selected' : '') . '>'
            . str_replace('.', ',', (string)$h) . ($h <= 1 ? ' time' : ' timer') . '</option>';
    }
    return $out . '</select><button type="submit" class="btn btn-small btn-primary">Aktivér'
        . (count($roles) > 1 ? '' : ' ' . h(mb_strtolower(role_label($roles[0])))) . '</button></form>';
}

/** Den aktuelle side som relativ adresse (til safe_next) */
function current_page_url(): string
{
    return basename((string)$_SERVER['SCRIPT_NAME'], '.php') . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
}

/** Siden kræver rettigheder, som brugeren har, men ikke har aktiveret: tilbyd at aktivere dem */
function elevation_required(array $u): never
{
    http_response_code(403);
    $GLOBALS['KM_HIDE_ELEVATION_BAR'] = true;
    page_header('Aktivér rettigheder');
    echo '<section class="card empty-state"><h1>Siden kræver udvidede rettigheder</h1>'
        . '<p>Aktivér den rolle, du har brug for, og vælg hvor længe den skal gælde.</p>'
        . elevation_form($u, current_page_url()) . '</section>';
    page_footer();
    exit;
}

/** Den indloggede bruger (uanset om andet login-trin er gennemført), eller null */
function session_user(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $cache = null;
    // Global administrator i en support-session (se lib/support.php)
    if (!empty($_SESSION['support']) && ($s = support_session())) {
        return $cache = support_user($s);
    }
    $uid = (int)($_SESSION['uid'] ?? 0);
    if ($uid <= 0) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$uid]);
    $u = $st->fetch();
    // Brugeren er slettet, eller rolle/adgangskode/2FA er ændret siden login
    if (!$u || (int)$u['session_version'] !== (int)($_SESSION['sv'] ?? -1)) {
        logout_user();
        return null;
    }
    $u['real_role'] = $u['role'];
    $u['role'] = 'user';
    if (isset($_SESSION['elevation'])) {
        $e = $_SESSION['elevation'];
        if ($e['until'] > time() && in_array($e['role'], elevation_roles($u), true)) {
            $u['role'] = $e['role'];
            $u['elevated_until'] = $e['until'];
        } else {
            end_elevation();
        }
    }
    return $cache = $u;
}

function user_key_count(int $userId): int
{
    $st = db()->prepare('SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = ?');
    $st->execute([$userId]);
    return (int)$st->fetchColumn();
}

/**
 * 'none'   – ikke logget ind
 * 'verify' – adgangskode OK, mangler sikkerhedsnøgle/backup-kode
 * 'enroll' – adgangskode OK, men brugeren skal først registrere en sikkerhedsnøgle
 * 'ok'     – fuldt logget ind
 */
function auth_state(?array $u = null): string
{
    $u = $u ?? session_user();
    if (!$u) {
        return 'none';
    }
    if (!empty($u['support']) || !role_requires_mfa(real_role($u)) || !empty($_SESSION['mfa'])) {
        return 'ok';
    }
    return user_key_count((int)$u['id']) > 0 ? 'verify' : 'enroll';
}

/** Fuldt indlogget bruger eller null */
function current_user(): ?array
{
    $u = session_user();
    return ($u && auth_state($u) === 'ok') ? $u : null;
}

function login_user(array $u, bool $mfaDone): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['sv'] = (int)$u['session_version'];
    $_SESSION['mfa'] = $mfaDone;
    end_elevation();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    db()->prepare('UPDATE users SET last_login_at = ? WHERE id = ?')->execute([now(), $u['id']]);
}

function mark_mfa_done(): void
{
    session_regenerate_id(true);
    $_SESSION['mfa'] = true;
}

function logout_user(): void
{
    $_SESSION = ['ctx' => $_SESSION['ctx'] ?? null];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

/** Ugyldiggør alle sessioner for en bruger (ved rolleskift, ny adgangskode, nulstillet 2FA) */
function bump_session_version(int $userId): void
{
    db()->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ?')->execute([$userId]);
    if ($userId === (int)($_SESSION['uid'] ?? 0)) {
        $_SESSION['sv'] = (int)($_SESSION['sv'] ?? 0) + 1;
    }
}

function safe_next(?string $next): string
{
    $next = (string)$next;
    // Kun relative sider i samme app – ingen "//evil.com" eller "https://…"
    if ($next === '' || !preg_match('#^([a-z][a-z0-9\-]*)(\.php)?(\?[^\s]*)?$#', $next, $m) || $m[1] === 'index') {
        return './';
    }
    return $m[1] . ($m[3] ?? '');
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

/** Til almindelige sider: send brugeren til login/2FA/nøgleregistrering efter behov */
function require_page_login(bool $allowEnroll = false): array
{
    $u = session_user();
    $state = auth_state($u);
    if ($state === 'none') {
        if (users_exist() === false) {
            redirect('setup');
        }
        $here = basename((string)$_SERVER['SCRIPT_NAME'], '.php') . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
        redirect('login?next=' . rawurlencode($here));
    }
    if ($state === 'verify') {
        redirect('login');
    }
    if ($state === 'enroll' && !$allowEnroll) {
        redirect('account');
    }
    return $u;
}

function require_page_admin(): array
{
    $u = require_page_login();
    if (!is_site_admin($u) && real_role($u) === 'admin') {
        elevation_required($u);
    }
    if (!is_site_admin($u)) {
        http_response_code(403);
        exit('Kun administratorer har adgang til denne side.');
    }
    return $u;
}

function require_page_staff(): array
{
    $u = require_page_login();
    if (!is_staff($u) && can_elevate_further($u)) {
        elevation_required($u);
    }
    if (!is_staff($u)) {
        http_response_code(403);
        exit('Kun koordinatorer og administratorer har adgang til denne side.');
    }
    return $u;
}

function users_exist(): bool
{
    return (bool)db()->query('SELECT 1 FROM users LIMIT 1')->fetchColumn();
}

function admin_count(): int
{
    return (int)db()->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
}

/* --------------------------------------------------------------- formularer */

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function check_form_csrf(): void
{
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(419);
        exit('Formularen er udløbet. Gå tilbage, genindlæs siden og prøv igen.');
    }
}

function validate_password(string $pw, string $confirm): ?string
{
    if (mb_strlen($pw) < PASSWORD_MIN_LENGTH) {
        return 'Adgangskoden skal være på mindst ' . PASSWORD_MIN_LENGTH . ' tegn.';
    }
    if (strlen($pw) > 1000) {
        return 'Adgangskoden er for lang.';
    }
    if ($pw !== $confirm) {
        return 'De to adgangskoder er ikke ens.';
    }
    return null;
}

function hash_password(string $pw): string
{
    return password_hash($pw, PASSWORD_DEFAULT);
}

/* ---------------------------------------------------------- rate limiting */

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

function too_many_failures(string $key, int $max = 8, int $window = 900): bool
{
    db()->prepare('DELETE FROM auth_failures WHERE created_at < ?')->execute([time() - 86400]);
    $st = db()->prepare('SELECT COUNT(*) FROM auth_failures WHERE k = ? AND created_at > ?');
    $st->execute([$key, time() - $window]);
    return (int)$st->fetchColumn() >= $max;
}

function record_failure(string ...$keys): void
{
    $st = db()->prepare('INSERT INTO auth_failures (k, created_at) VALUES (?, ?)');
    foreach ($keys as $k) {
        $st->execute([$k, time()]);
    }
}

/* ------------------------------------------------- invitationer og nulstilling */

/** $levelIds: instruktørniveauer, som en inviteret bruger får, når kontoen oprettes */
function create_user_token(string $type, string $email, string $name, ?string $role, ?int $userId, ?int $createdBy, array $levelIds = []): string
{
    $raw = bin2hex(random_bytes(24));
    $ttl = $type === 'invite' ? '+7 days' : '+24 hours';
    // Gamle, ubrugte links af samme type til samme e-mail gøres ugyldige
    db()->prepare('DELETE FROM user_tokens WHERE type = ? AND email = ? AND used_at IS NULL')->execute([$type, $email]);
    db()->prepare('INSERT INTO user_tokens (type, token_hash, email, name, role, user_id, created_by, created_at, expires_at)
                   VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$type, hash('sha256', $raw), $email, $name, $role, $userId, $createdBy, now(),
                   (new DateTimeImmutable($ttl))->format('Y-m-d H:i:s')]);
    if ($levelIds) {
        $tokenId = (int)db()->lastInsertId();
        $ins = db()->prepare('INSERT INTO user_token_levels (token_id, level_id) VALUES (?, ?)');
        foreach ($levelIds as $lid) {
            $ins->execute([$tokenId, $lid]);
        }
    }
    return $raw;
}

function find_user_token(string $raw): ?array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $raw)) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM user_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?');
    $st->execute([hash('sha256', $raw), now()]);
    return $st->fetch() ?: null;
}

/* --------------------------------------------------------------- backup-koder */

function generate_backup_codes(int $userId): array
{
    $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
    $codes = [];
    db()->prepare('DELETE FROM backup_codes WHERE user_id = ?')->execute([$userId]);
    $st = db()->prepare('INSERT INTO backup_codes (user_id, code_hash) VALUES (?, ?)');
    for ($i = 0; $i < 10; $i++) {
        $c = '';
        for ($j = 0; $j < 10; $j++) {
            $c .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $code = substr($c, 0, 5) . '-' . substr($c, 5);
        $codes[] = $code;
        $st->execute([$userId, password_hash($code, PASSWORD_DEFAULT)]);
    }
    return $codes;
}

function use_backup_code(int $userId, string $code): bool
{
    $code = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    if (strlen($code) !== 10) {
        return false;
    }
    $code = substr($code, 0, 5) . '-' . substr($code, 5);
    $st = db()->prepare('SELECT id, code_hash FROM backup_codes WHERE user_id = ? AND used_at IS NULL');
    $st->execute([$userId]);
    foreach ($st->fetchAll() as $row) {
        if (password_verify($code, $row['code_hash'])) {
            $upd = db()->prepare('UPDATE backup_codes SET used_at = ? WHERE id = ? AND used_at IS NULL');
            $upd->execute([now(), $row['id']]);
            return $upd->rowCount() === 1;
        }
    }
    return false;
}

function backup_codes_left(int $userId): int
{
    $st = db()->prepare('SELECT COUNT(*) FROM backup_codes WHERE user_id = ? AND used_at IS NULL');
    $st->execute([$userId]);
    return (int)$st->fetchColumn();
}

/* ---------------------------------------------------------------- URL og mail */

/**
 * Adressen der bruges i links (mails, kalendere). For en klub er det altid klubbens offentlige
 * adresse – det egne domæne, hvis klubben har et – så den interne adresse ikke ses.
 */
function app_url(): string
{
    $i = current_installation();
    if ($i) {
        return tenant_public_url($i);
    }
    if (PHP_SAPI === 'cli') {
        return control_url();
    }
    // Værtsnavnet er allerede tjekket mod installationerne i bootstrap
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$|^\[[0-9a-fA-F:]+\](:\d+)?$/', $host)) {
        $host = 'localhost';
    }
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

function send_mail(string $to, string $subject, string $body): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $logged = false;
    if (MAIL_LOG_FILE !== '') {
        $logged = (bool)@file_put_contents(MAIL_LOG_FILE, json_encode(['to' => $to, 'subject' => $subject, 'body' => $body,
            'at' => now()], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    }
    if (MAIL_FROM === '') {
        return $logged;
    }
    return mail_send($to, $subject, $body); // lib/mail.php: SMTP med login eller mail()
}
