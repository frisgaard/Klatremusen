<?php
declare(strict_types=1);

/*
 * MySQL/MariaDB: forbindelser og skemaer.
 *
 * Alt ligger i én database. Hver klub har sine egne tabeller med præfikset
 * TABLE_PREFIX . '<siteID>_', og kontrolpanelet har TABLE_PREFIX . 'global_'.
 * Koden skriver tabelnavnene uden præfiks (fx "SELECT * FROM users"); KmPDO sætter klubbens
 * præfiks på, så en forbindelse til én klub aldrig kan ramme en anden klubs tabeller.
 *
 * Kræver MySQL 8 eller MariaDB 10.5+ (rekursive forespørgsler og CHECK).
 */

/** Klubbens tabeller (uden præfiks) */
const TENANT_TABLES = ['schema_version', 'settings', 'users', 'user_tokens', 'webauthn_credentials', 'backup_codes', 'auth_failures',
    'instructor_levels', 'user_levels', 'user_token_levels', 'signup_links', 'signup_requests', 'categories', 'category_levels', 'schedules', 'polls', 'options', 'participants',
    'votes', 'comments', 'assignments', 'assignment_cancellations', 'staffing_alerts', 'priorities'];

/** Kontrolpanelets tabeller (uden præfiks) */
const CONTROL_TABLES = ['schema_version', 'global_admins', 'global_admin_keys', 'global_admin_invites', 'installations',
    'support_grants', 'support_log', 'control_failures', 'certificates', 'control_settings'];

/**
 * PDO-forbindelse, der sætter et præfiks på de kendte tabelnavne i al SQL.
 * Tekst i anførselstegn, `citerede` navne og kolonnealiasser ("AS users") røres ikke.
 */
class KmPDO extends PDO
{
    private string $pattern;
    private array $cache = [];

    public function __construct(string $dsn, string $user, string $pass, array $options, public readonly string $tablePrefix, array $tables)
    {
        parent::__construct($dsn, $user, $pass, $options);
        usort($tables, fn($a, $b) => strlen($b) <=> strlen($a));
        $names = implode('|', array_map(fn($t) => preg_quote($t, '/'), $tables));
        $this->pattern = '/(\'(?:[^\'\\\\]|\\\\.)*\')|("(?:[^"\\\\]|\\\\.)*")|(`[^`]*`)|(\bAS\s+\w+)|(?<![\w.$])(' . $names . ')(?![\w$])/i';
    }

    /** Tabelnavn med præfiks, citeret */
    public function table(string $name): string
    {
        return '`' . $this->tablePrefix . $name . '`';
    }

    public function sql(string $sql): string
    {
        return $this->cache[$sql] ??= preg_replace_callback($this->pattern,
            fn($m) => isset($m[5]) && $m[5] !== '' ? $this->table(strtolower($m[5])) : $m[0], $sql);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare($this->sql($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return $fetchMode === null ? parent::query($this->sql($query)) : parent::query($this->sql($query), $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        return parent::exec($this->sql($statement));
    }
}

/** Ny forbindelse til databasen med et bestemt tabelpræfiks */
/** PHP 8.4+ har Pdo\Mysql::ATTR_FOUND_ROWS; PDO::MYSQL_ATTR_FOUND_ROWS er forældet fra 8.5 */
function km_mysql_found_rows_attr(): int
{
    return class_exists(\Pdo\Mysql::class, false) ? \Pdo\Mysql::ATTR_FOUND_ROWS : PDO::MYSQL_ATTR_FOUND_ROWS;
}

function km_connect(string $prefix, array $tables): KmPDO
{
    if (DB_NAME === '' || DB_USER === '') {
        throw new RuntimeException('Databasen er ikke sat op: sæt DB_NAME, DB_USER og DB_PASS i config.local.php.');
    }
    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new KmPDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        // Rigtige prepared statements: tal kommer tilbage som tal (som i den tidligere SQLite-udgave)
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_STRINGIFY_FETCHES  => false,
        // rowCount() tæller fundne rækker (som SQLite), ikke kun dem der faktisk blev ændret
        km_mysql_found_rows_attr()   => true,
    ], $prefix, $tables);
    $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

function control_prefix(): string
{
    return TABLE_PREFIX . 'global_';
}

/** Tabelpræfiks for en klub: klatremusen_<siteID>_ (bindestreg bliver til understreg) */
function tenant_prefix(string $slug): string
{
    return TABLE_PREFIX . str_replace('-', '_', $slug) . '_';
}

/** Kør et skema/en migration, der består af flere SQL-sætninger adskilt af ";" på egen linje-ende */
function run_sql_script(PDO $pdo, string $sql): void
{
    foreach (preg_split('/;\s*(\n|$)/', $sql) as $stmt) {
        if (trim($stmt) !== '') {
            $pdo->exec($stmt);
        }
    }
}

function schema_version(PDO $pdo): int
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_version (version INT NOT NULL) ENGINE=InnoDB');
    $v = $pdo->query('SELECT MAX(version) FROM schema_version')->fetchColumn();
    return $v === null || $v === false ? 0 : (int)$v;
}

function set_schema_version(PDO $pdo, int $v): void
{
    $pdo->exec('DELETE FROM schema_version');
    $pdo->prepare('INSERT INTO schema_version (version) VALUES (?)')->execute([$v]);
}

/* ================================================================ klubdatabasen */

/** Tekst der skelner store og små bogstaver (id'er, tokens, nøgle-id'er) */
const BIN = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';

/**
 * Bring en klubdatabase op til nyeste skema. Version 1 svarer til den sidste SQLite-udgave (v15).
 * Nye ændringer tilføjes som "if ($v < 2) { ... }" osv.
 */
function tenant_migrate(PDO $pdo): void
{
    $v = schema_version($pdo);
    if ($v < 1) {
        run_sql_script($pdo, tenant_schema_v1());
        set_schema_version($pdo, 1);
    }
    if ($v < 2) {
        run_sql_script($pdo, <<<SQL
            CREATE TABLE IF NOT EXISTS settings (
                k VARCHAR(64) NOT NULL PRIMARY KEY,
                v TEXT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
        set_schema_version($pdo, 2);
    }
    if ($v < 3) {
        tenant_migrate_v3($pdo);
        set_schema_version($pdo, 3);
    }
    if ($v < 4) {
        // Kurser over flere gange: fast interval mellem gangene (antal dage eller uger)
        $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                             AND TABLE_NAME = " . $pdo->quote($pdo->tablePrefix . 'categories'))->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('session_gap', $cols, true)) {
            $pdo->exec("ALTER TABLE categories ADD COLUMN session_gap INT NULL, ADD COLUMN session_gap_unit VARCHAR(5) NULL");
        }
        set_schema_version($pdo, 4);
    }
    if ($v < 5) {
        // Instruktørniveauer valgt ved invitationen; brugeren får dem, når kontoen oprettes
        run_sql_script($pdo, <<<SQL
            CREATE TABLE IF NOT EXISTS user_token_levels (
                token_id INT NOT NULL,
                level_id INT NOT NULL,
                PRIMARY KEY (token_id, level_id),
                FOREIGN KEY (token_id) REFERENCES user_tokens(id) ON DELETE CASCADE,
                FOREIGN KEY (level_id) REFERENCES instructor_levels(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
        set_schema_version($pdo, 5);
    }
    if ($v < 6) {
        // Enkeltkurser kan have flere valgte datoer (polls.final_option_id er den første)
        $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                             AND TABLE_NAME = " . $pdo->quote($pdo->tablePrefix . 'options'))->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('is_final', $cols, true)) {
            $pdo->exec('ALTER TABLE options ADD COLUMN is_final TINYINT NOT NULL DEFAULT 0');
        }
        set_schema_version($pdo, 6);
    }
    if ($v < 7) {
        // Tilmeldingslink og tilmeldinger, der venter på godkendelse (se lib/signup.php)
        run_sql_script($pdo, <<<SQL
            CREATE TABLE IF NOT EXISTS signup_links (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                token      VARCHAR(64) NOT NULL UNIQUE,
                created_by INT NULL,
                created_at VARCHAR(19) NOT NULL,
                expires_at VARCHAR(19) NULL,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            CREATE TABLE IF NOT EXISTS signup_requests (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                email      VARCHAR(254) NOT NULL UNIQUE,
                name       VARCHAR(80) NOT NULL,
                created_at VARCHAR(19) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
        set_schema_version($pdo, 7);
    }
}

/**
 * Version 3: svarfrist og tildelingsdato på vagtplanen (gælder alle dens faste kurser), og
 * prioriteter (1 = primær) i stedet for ja/nej til de faste kurser.
 * Eksisterende vagtplaner får den seneste frist blandt deres kurser, og eksisterende ja-svar
 * bliver til en foreløbig prioritering (ja før hvis nødvendigt, ellers efter dato).
 */
function tenant_migrate_v3(KmPDO $pdo): void
{
    $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $bin = BIN;
    $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                         AND TABLE_NAME = " . $pdo->quote($pdo->tablePrefix . 'schedules'))->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('deadline', $cols, true)) {
        $pdo->exec('ALTER TABLE schedules ADD COLUMN deadline VARCHAR(16) NULL, ADD COLUMN assign_date VARCHAR(10) NULL');
    }
    run_sql_script($pdo, <<<SQL
        CREATE TABLE IF NOT EXISTS priorities (
            poll_id     VARCHAR(20) $bin NOT NULL,
            user_id     INT NOT NULL,
            schedule_id INT NOT NULL,
            priority    INT NOT NULL,
            updated_at  VARCHAR(19) NOT NULL,
            PRIMARY KEY (poll_id, user_id),
            KEY idx_priorities_schedule (schedule_id, user_id),
            FOREIGN KEY (poll_id) REFERENCES polls(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE
        ) $t
    SQL);
    $pdo->exec("UPDATE schedules s SET
        deadline = (SELECT MAX(p.deadline) FROM polls p WHERE p.schedule_id = s.id),
        assign_date = (SELECT MAX(p.assign_date) FROM polls p WHERE p.schedule_id = s.id)
        WHERE s.deadline IS NULL");
    $pdo->exec("UPDATE polls p JOIN schedules s ON s.id = p.schedule_id
        SET p.deadline = s.deadline, p.assign_date = s.assign_date WHERE s.deadline IS NOT NULL");
    $rows = $pdo->query("SELECT p.schedule_id, pt.user_id, p.id AS poll_id, MAX(v.value) AS best, MIN(o.date) AS first
        FROM participants pt JOIN polls p ON p.id = pt.poll_id JOIN votes v ON v.participant_id = pt.id
        JOIN options o ON o.id = v.option_id
        WHERE p.schedule_id IS NOT NULL AND pt.user_id IS NOT NULL
        GROUP BY p.schedule_id, pt.user_id, p.id HAVING MAX(v.value) > 0
        ORDER BY p.schedule_id, pt.user_id, best DESC, first, p.id")->fetchAll();
    $ins = $pdo->prepare('INSERT IGNORE INTO priorities (poll_id, user_id, schedule_id, priority, updated_at) VALUES (?,?,?,?,?)');
    $n = [];
    foreach ($rows as $r) {
        $k = $r['schedule_id'] . ':' . $r['user_id'];
        $n[$k] = ($n[$k] ?? 0) + 1;
        $ins->execute([$r['poll_id'], $r['user_id'], $r['schedule_id'], $n[$k], date('Y-m-d H:i:s')]);
    }
}

function tenant_schema_v1(): string
{
    $bin = BIN;
    $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    return <<<SQL
        CREATE TABLE users (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            email           VARCHAR(254) NOT NULL UNIQUE,
            name            VARCHAR(80) NOT NULL,
            password_hash   VARCHAR(255) NOT NULL,
            role            VARCHAR(20) NOT NULL CHECK (role IN ('admin','coordinator','user')),
            session_version INT NOT NULL DEFAULT 1,
            created_at      VARCHAR(19) NOT NULL,
            last_login_at   VARCHAR(19) NULL,
            trainee_mode    VARCHAR(10) NULL,
            trainee_courses INT NULL,
            trainee_until   VARCHAR(10) NULL,
            trainee_since   VARCHAR(19) NULL
        ) $t;
        CREATE TABLE user_tokens (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            type        VARCHAR(10) NOT NULL CHECK (type IN ('invite','reset')),
            token_hash  VARCHAR(64) $bin NOT NULL UNIQUE,
            email       VARCHAR(254) NOT NULL,
            name        VARCHAR(80) NOT NULL DEFAULT '',
            role        VARCHAR(20) NULL,
            user_id     INT NULL,
            created_by  INT NULL,
            created_at  VARCHAR(19) NOT NULL,
            expires_at  VARCHAR(19) NOT NULL,
            used_at     VARCHAR(19) NULL,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) $t;
        CREATE TABLE webauthn_credentials (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            user_id       INT NOT NULL,
            credential_id VARCHAR(700) $bin NOT NULL,
            public_key    TEXT NOT NULL,
            sign_count    BIGINT NOT NULL DEFAULT 0,
            name          VARCHAR(100) NOT NULL DEFAULT '',
            created_at    VARCHAR(19) NOT NULL,
            last_used_at  VARCHAR(19) NULL,
            UNIQUE KEY uq_credential (credential_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) $t;
        CREATE TABLE backup_codes (
            id        INT AUTO_INCREMENT PRIMARY KEY,
            user_id   INT NOT NULL,
            code_hash VARCHAR(255) NOT NULL,
            used_at   VARCHAR(19) NULL,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) $t;
        CREATE TABLE auth_failures (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            k          VARCHAR(300) NOT NULL,
            created_at BIGINT NOT NULL,
            KEY idx_auth_failures (k, created_at)
        ) $t;
        CREATE TABLE instructor_levels (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            name       VARCHAR(60) NOT NULL UNIQUE,
            created_at VARCHAR(19) NOT NULL,
            parent_id  INT NULL,
            FOREIGN KEY (parent_id) REFERENCES instructor_levels(id) ON DELETE SET NULL
        ) $t;
        CREATE TABLE user_levels (
            user_id  INT NOT NULL,
            level_id INT NOT NULL,
            PRIMARY KEY (user_id, level_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (level_id) REFERENCES instructor_levels(id) ON DELETE CASCADE
        ) $t;
        CREATE TABLE categories (
            id                 INT AUTO_INCREMENT PRIMARY KEY,
            name               VARCHAR(60) NOT NULL UNIQUE,
            color              VARCHAR(20) NOT NULL DEFAULT 'gray',
            default_start      VARCHAR(5) NULL,
            default_end        VARCHAR(5) NULL,
            position           INT NOT NULL DEFAULT 0,
            created_at         VARCHAR(19) NOT NULL,
            instructors_wanted INT NULL,
            trainees_max       INT NULL,
            helpers_allowed    TINYINT NOT NULL DEFAULT 0,
            min_hours          DOUBLE NULL,
            sessions           INT NOT NULL DEFAULT 1,
            same_instructor    TINYINT NOT NULL DEFAULT 0
        ) $t;
        CREATE TABLE category_levels (
            category_id INT NOT NULL,
            level_id    INT NOT NULL,
            PRIMARY KEY (category_id, level_id),
            KEY idx_category_levels_level (level_id),
            FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE,
            FOREIGN KEY (level_id) REFERENCES instructor_levels(id) ON DELETE CASCADE
        ) $t;
        CREATE TABLE schedules (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            name         VARCHAR(60) NOT NULL UNIQUE,
            period_type  VARCHAR(10) NOT NULL,
            year         INT NOT NULL,
            period       INT NOT NULL,
            start_date   VARCHAR(10) NOT NULL,
            end_date     VARCHAR(10) NOT NULL,
            created_by   INT NULL,
            created_at   VARCHAR(19) NOT NULL,
            published_at VARCHAR(19) NULL,
            published_by INT NULL,
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
            FOREIGN KEY (published_by) REFERENCES users(id) ON DELETE SET NULL
        ) $t;
        CREATE TABLE polls (
            id               VARCHAR(20) $bin NOT NULL PRIMARY KEY,
            admin_key        VARCHAR(64) $bin NOT NULL,
            title            VARCHAR(200) NOT NULL,
            description      TEXT NOT NULL,
            location         VARCHAR(300) NOT NULL DEFAULT '',
            author_name      VARCHAR(80) NOT NULL DEFAULT '',
            type             VARCHAR(5) NOT NULL CHECK (type IN ('date','text')),
            allow_maybe      TINYINT NOT NULL DEFAULT 1,
            hide_results     TINYINT NOT NULL DEFAULT 0,
            limit_per_option INT NULL,
            deadline         VARCHAR(16) NULL,
            closed           TINYINT NOT NULL DEFAULT 0,
            final_option_id  INT NULL,
            created_at       VARCHAR(19) NOT NULL,
            updated_at       VARCHAR(19) NOT NULL,
            owner_id         INT NULL,
            kind             VARCHAR(10) NULL,
            category_id      INT NULL,
            schedule_id      INT NULL,
            assign_date      VARCHAR(10) NULL,
            published_at     VARCHAR(19) NULL,
            published_by     INT NULL,
            sessions         INT NOT NULL DEFAULT 1,
            same_instructor  TINYINT NOT NULL DEFAULT 0,
            KEY idx_polls_schedule (schedule_id),
            FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
            FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL,
            FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE SET NULL,
            FOREIGN KEY (published_by) REFERENCES users(id) ON DELETE SET NULL
        ) $t;
        CREATE TABLE options (
            id                 INT AUTO_INCREMENT PRIMARY KEY,
            poll_id            VARCHAR(20) $bin NOT NULL,
            position           INT NOT NULL DEFAULT 0,
            label              VARCHAR(200) NOT NULL DEFAULT '',
            date               VARCHAR(10) NULL,
            start_time         VARCHAR(5) NULL,
            end_time           VARCHAR(5) NULL,
            category_id        INT NULL,
            helpers            INT NOT NULL DEFAULT 0,
            solo_approved_by   INT NULL,
            solo_approved_at   VARCHAR(19) NULL,
            instructors_wanted INT NULL,
            trainees_max       INT NULL,
            KEY idx_options_poll (poll_id),
            KEY idx_options_date (date),
            KEY idx_options_category (category_id),
            FOREIGN KEY (poll_id) REFERENCES polls(id) ON DELETE CASCADE,
            FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL,
            FOREIGN KEY (solo_approved_by) REFERENCES users(id) ON DELETE SET NULL
        ) $t;
        CREATE TABLE participants (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            poll_id    VARCHAR(20) $bin NOT NULL,
            name       VARCHAR(80) NOT NULL,
            edit_token VARCHAR(64) $bin NOT NULL,
            created_at VARCHAR(19) NOT NULL,
            updated_at VARCHAR(19) NOT NULL,
            user_id    INT NULL,
            UNIQUE KEY idx_participants_user (poll_id, user_id),
            FOREIGN KEY (poll_id) REFERENCES polls(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        ) $t;
        CREATE TABLE votes (
            participant_id INT NOT NULL,
            option_id      INT NOT NULL,
            value          TINYINT NOT NULL CHECK (value IN (0,1,2)),
            PRIMARY KEY (participant_id, option_id),
            KEY idx_votes_option (option_id),
            FOREIGN KEY (participant_id) REFERENCES participants(id) ON DELETE CASCADE,
            FOREIGN KEY (option_id) REFERENCES options(id) ON DELETE CASCADE
        ) $t;
        CREATE TABLE comments (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            poll_id    VARCHAR(20) $bin NOT NULL,
            name       VARCHAR(80) NOT NULL,
            body       TEXT NOT NULL,
            created_at VARCHAR(19) NOT NULL,
            user_id    INT NULL,
            FOREIGN KEY (poll_id) REFERENCES polls(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        ) $t;
        CREATE TABLE assignments (
            option_id   INT NOT NULL,
            user_id     INT NOT NULL,
            as_trainee  TINYINT NOT NULL DEFAULT 0,
            assigned_by INT NULL,
            created_at  VARCHAR(19) NOT NULL,
            PRIMARY KEY (option_id, user_id),
            KEY idx_assignments_user (user_id),
            FOREIGN KEY (option_id) REFERENCES options(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE SET NULL
        ) $t;
        CREATE TABLE assignment_cancellations (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            option_id   INT NOT NULL,
            user_id     INT NOT NULL,
            as_trainee  TINYINT NOT NULL DEFAULT 0,
            reason      VARCHAR(500) NOT NULL DEFAULT '',
            created_at  VARCHAR(19) NOT NULL,
            status      VARCHAR(10) NOT NULL DEFAULT 'approved',
            decided_by  INT NULL,
            decided_at  VARCHAR(19) NULL,
            offered     TINYINT NOT NULL DEFAULT 0,
            replaced_by INT NULL,
            KEY idx_cancellations_option (option_id),
            KEY idx_cancellations_status (status),
            FOREIGN KEY (option_id) REFERENCES options(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE SET NULL,
            FOREIGN KEY (replaced_by) REFERENCES users(id) ON DELETE SET NULL
        ) $t;
        CREATE TABLE staffing_alerts (
            option_id INT NOT NULL PRIMARY KEY,
            channel   VARCHAR(20) NOT NULL,
            ok        TINYINT NOT NULL DEFAULT 0,
            missing   INT NOT NULL DEFAULT 0,
            detail    VARCHAR(1000) NOT NULL DEFAULT '',
            sent_at   VARCHAR(19) NOT NULL,
            FOREIGN KEY (option_id) REFERENCES options(id) ON DELETE CASCADE
        ) $t
    SQL;
}

/** Standardkurserne i en ny klub */
function tenant_seed(PDO $pdo): void
{
    $ins = $pdo->prepare('INSERT INTO categories (name, color, default_start, default_end, position, created_at) VALUES (?,?,?,?,?,?)');
    $pos = 0;
    foreach ([['Ny i klatring', 'pink', '18:00', '21:00'], ['K1', 'indigo', '17:00', '21:00'],
              ['K2', 'green', null, null], ['Multi Pitch', 'orange', null, null]] as [$name, $color, $start, $end]) {
        $ins->execute([$name, $color, $start, $end, ++$pos, now()]);
    }
}

/* ============================================================= kontrolpanelet */

function control_migrate(PDO $pdo): void
{
    $v = schema_version($pdo);
    if ($v < 1) {
        $bin = BIN;
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        run_sql_script($pdo, <<<SQL
            CREATE TABLE IF NOT EXISTS global_admins (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                email           VARCHAR(254) NOT NULL UNIQUE,
                name            VARCHAR(80) NOT NULL,
                password_hash   VARCHAR(255) NOT NULL,
                session_version INT NOT NULL DEFAULT 1,
                created_at      VARCHAR(19) NOT NULL,
                last_login_at   VARCHAR(19) NULL
            ) $t;
            CREATE TABLE IF NOT EXISTS global_admin_keys (
                id            INT AUTO_INCREMENT PRIMARY KEY,
                admin_id      INT NOT NULL,
                credential_id VARCHAR(700) $bin NOT NULL,
                public_key    TEXT NOT NULL,
                sign_count    BIGINT NOT NULL DEFAULT 0,
                name          VARCHAR(100) NOT NULL DEFAULT '',
                created_at    VARCHAR(19) NOT NULL,
                last_used_at  VARCHAR(19) NULL,
                UNIQUE KEY uq_ga_credential (credential_id),
                FOREIGN KEY (admin_id) REFERENCES global_admins(id) ON DELETE CASCADE
            ) $t;
            CREATE TABLE IF NOT EXISTS global_admin_invites (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                token_hash VARCHAR(64) $bin NOT NULL UNIQUE,
                email      VARCHAR(254) NOT NULL,
                name       VARCHAR(80) NOT NULL DEFAULT '',
                created_by INT NULL,
                created_at VARCHAR(19) NOT NULL,
                expires_at VARCHAR(19) NOT NULL,
                used_at    VARCHAR(19) NULL,
                FOREIGN KEY (created_by) REFERENCES global_admins(id) ON DELETE SET NULL
            ) $t;
            CREATE TABLE IF NOT EXISTS installations (
                id          INT AUTO_INCREMENT PRIMARY KEY,
                slug        VARCHAR(40) NOT NULL UNIQUE,
                name        VARCHAR(100) NOT NULL,
                admin_email VARCHAR(254) NOT NULL,
                status      VARCHAR(10) NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended')),
                custom_domain VARCHAR(253) NULL UNIQUE,
                created_by  INT NULL,
                created_at  VARCHAR(19) NOT NULL,
                FOREIGN KEY (created_by) REFERENCES global_admins(id) ON DELETE SET NULL
            ) $t;
            CREATE TABLE IF NOT EXISTS support_grants (
                id                 INT AUTO_INCREMENT PRIMARY KEY,
                installation_id    INT NOT NULL,
                admin_id           INT NOT NULL,
                reason             VARCHAR(500) NOT NULL,
                token_hash         VARCHAR(64) $bin NOT NULL UNIQUE,
                created_at         VARCHAR(19) NOT NULL,
                link_expires_at    VARCHAR(19) NOT NULL,
                used_at            VARCHAR(19) NULL,
                session_expires_at VARCHAR(19) NULL,
                write_token_hash   VARCHAR(64) $bin NULL UNIQUE,
                write_reason       VARCHAR(500) NULL,
                write_requested_at VARCHAR(19) NULL,
                write_decided_at   VARCHAR(19) NULL,
                write_approved     TINYINT NULL,
                write_decided_by   VARCHAR(400) NULL,
                ended_at           VARCHAR(19) NULL,
                ended_by           VARCHAR(400) NULL,
                KEY idx_support_inst (installation_id),
                FOREIGN KEY (installation_id) REFERENCES installations(id) ON DELETE CASCADE,
                FOREIGN KEY (admin_id) REFERENCES global_admins(id) ON DELETE CASCADE
            ) $t;
            CREATE TABLE IF NOT EXISTS support_log (
                id       INT AUTO_INCREMENT PRIMARY KEY,
                grant_id INT NOT NULL,
                at       VARCHAR(19) NOT NULL,
                action   VARCHAR(60) NOT NULL,
                detail   VARCHAR(500) NOT NULL DEFAULT '',
                KEY idx_support_log (grant_id),
                FOREIGN KEY (grant_id) REFERENCES support_grants(id) ON DELETE CASCADE
            ) $t;
            CREATE TABLE IF NOT EXISTS control_failures (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                k          VARCHAR(300) NOT NULL,
                created_at BIGINT NOT NULL,
                KEY idx_cf (k, created_at)
            ) $t
        SQL);
        set_schema_version($pdo, 1);
    }
    if ($v < 2) {
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        run_sql_script($pdo, <<<SQL
            CREATE TABLE IF NOT EXISTS certificates (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                hostname        VARCHAR(253) NOT NULL UNIQUE,
                installation_id INT NULL,
                status          VARCHAR(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','valid','failed','remove')),
                force_renew     TINYINT NOT NULL DEFAULT 0,
                expires_at      VARCHAR(19) NULL,
                issued_at       VARCHAR(19) NULL,
                attempts        INT NOT NULL DEFAULT 0,
                next_attempt_at VARCHAR(19) NULL,
                last_error      VARCHAR(1000) NULL,
                requested_at    VARCHAR(19) NOT NULL,
                updated_at      VARCHAR(19) NOT NULL,
                FOREIGN KEY (installation_id) REFERENCES installations(id) ON DELETE SET NULL
            ) $t;
            CREATE TABLE IF NOT EXISTS control_settings (
                k VARCHAR(60) NOT NULL PRIMARY KEY,
                v VARCHAR(1000) NOT NULL
            ) $t
        SQL);
        set_schema_version($pdo, 2);
    }
}
