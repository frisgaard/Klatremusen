<?php
declare(strict_types=1);

/*
 * Den tidligere SQLite-udgave af klatremusen (én klub pr. installation).
 * Bruges kun af bin/control.php import-sqlite til at bringe en gammel database op til sidste
 * SQLite-version (15), før data flyttes over i en klubs MySQL-database.
 */

function legacy_migrate(PDO $pdo): void
{
    $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($version < 1) {
        legacy_migrate_v1($pdo);
    }
    if ($version < 2) {
        legacy_migrate_v2($pdo);
    }
    if ($version < 3) {
        legacy_migrate_v3($pdo);
    }
    if ($version < 4) {
        legacy_migrate_v4($pdo);
    }
    if ($version < 5) {
        legacy_migrate_v5($pdo);
    }
    if ($version < 6) {
        legacy_migrate_v6($pdo);
    }
    if ($version < 7) {
        legacy_migrate_v7($pdo);
    }
    if ($version < 8) {
        legacy_migrate_v8($pdo);
    }
    if ($version < 9) {
        legacy_migrate_v9($pdo);
    }
    if ($version < 10) {
        legacy_migrate_v10($pdo);
    }
    if ($version < 11) {
        legacy_migrate_v11($pdo);
    }
    if ($version < 12) {
        legacy_migrate_v12($pdo);
    }
    if ($version < 13) {
        legacy_migrate_v13($pdo);
    }
    if ($version < 14) {
        legacy_migrate_v14($pdo);
    }
    if ($version < 15) {
        legacy_migrate_v15($pdo);
    }
}

/**
 * v15: kursustyper får minimum varighed (timer, i halve timer), og kan holdes over flere gange
 * – evt. med krav om samme instruktør på alle gange. Et fast kursus husker antal gange og kravet,
 * som de var, da kurset blev oprettet.
 */
function legacy_migrate_v15(PDO $pdo): void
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
function legacy_migrate_v14(PDO $pdo): void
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
function legacy_migrate_v13(PDO $pdo): void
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
function legacy_migrate_v12(PDO $pdo): void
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
function legacy_migrate_v11(PDO $pdo): void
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
function legacy_migrate_v10(PDO $pdo): void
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
function legacy_migrate_v9(PDO $pdo): void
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
function legacy_migrate_v8(PDO $pdo): void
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
function legacy_migrate_v7(PDO $pdo): void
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
function legacy_migrate_v6(PDO $pdo): void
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
function legacy_migrate_v5(PDO $pdo): void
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
function legacy_migrate_v4(PDO $pdo): void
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
function legacy_migrate_v3(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec('ALTER TABLE options ADD COLUMN category TEXT');
    $pdo->exec('PRAGMA user_version = 3');
    $pdo->commit();
}

function legacy_migrate_v1(PDO $pdo): void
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
function legacy_migrate_v2(PDO $pdo): void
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

