<?php
declare(strict_types=1);

/*
 * Installationer (klubber) og kontrolpanel.
 *
 *   https://MAIN_DOMAIN/control/   – det globale kontrolpanel
 *   https://<klub>.MAIN_DOMAIN/    – klubbens egen installation
 *
 * Forespørgslens værtsnavn afgør, hvilken klub der er tale om. Hver klub har sin egen database og
 * databasebruger (som kun har adgang til den database), og sessioner gælder kun for det
 * værtsnavn, de er oprettet på. En klub kan derfor ikke se eller ændre andre klubbers data.
 */

/** Subdomæner, der ikke kan bruges til klubber */
const RESERVED_SLUGS = ['www', 'control', 'admin', 'api', 'mail', 'smtp', 'imap', 'pop', 'ftp', 'webmail', 'cpanel',
                        'support', 'static', 'assets', 'cdn', 'ns1', 'ns2', 'localhost', 'test', 'dev', 'staging'];

function valid_slug(string $slug): bool
{
    return (bool)preg_match('/^[a-z0-9](?:[a-z0-9-]{0,22}[a-z0-9])?$/', $slug) && !in_array($slug, RESERVED_SLUGS, true);
}

function main_domain(): string
{
    return strtolower(trim(MAIN_DOMAIN, '. '));
}

function public_base(string $host): string
{
    return PUBLIC_SCHEME . '://' . $host . (PUBLIC_PORT !== '' ? ':' . PUBLIC_PORT : '');
}

function control_url(): string
{
    return public_base(main_domain()) . '/control';
}

/** Klubbens direkte adresse: https://<siteID>.MAIN_DOMAIN (bruges bl.a. til support-links) */
function tenant_url(array $inst): string
{
    return public_base($inst['slug'] . '.' . main_domain());
}

/** Den adresse klubbens brugere ser: klubbens eget domæne, hvis det er sat, ellers subdomænet */
function tenant_public_url(array $inst): string
{
    return !empty($inst['custom_domain']) ? 'https://' . $inst['custom_domain'] : tenant_url($inst);
}

function valid_domain(string $d): bool
{
    return strlen($d) <= 253 && (bool)preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d);
}

/**
 * Den origin browseren faktisk bruger. Kommer forespørgslen gennem klubbens proxy (eget domæne),
 * står det oprindelige værtsnavn i X-Forwarded-Host (mod_proxy) eller i Host (ProxyPreserveHost).
 * Kun klubbens registrerede domæne accepteres.
 */
function request_origin(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    if (!preg_match('/^[a-z0-9.\-]+(:\d+)?$/', $host)) {
        $host = 'localhost';
    }
    $inst = current_installation();
    if ($inst && !empty($inst['custom_domain'])) {
        $fwd = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''))[0]));
        if ($fwd === $inst['custom_domain'] || preg_replace('/:\d+$/', '', $host) === $inst['custom_domain']) {
            return 'https://' . $inst['custom_domain'];
        }
    }
    return ($https ? 'https' : 'http') . '://' . $host;
}

/** .htaccess til klubbens eget domæne: alt sendes via proxy til klubbens subdomæne */
function proxy_htaccess(array $inst): string
{
    $tpl = (string)file_get_contents(__DIR__ . '/../proxy/htaccess.dist');
    $target = $inst['slug'] . '.' . main_domain();
    return str_replace(['#klubbens-siteID#.' . MAIN_DOMAIN_TEMPLATE, '#klubbens-navn#', '#eget-domæne#'],
        [$target, $inst['name'], $inst['custom_domain'] ?: 'klubbens-domæne.dk'], $tpl);
}

const MAIN_DOMAIN_TEMPLATE = 'klatremusen.frisgard.dk';

/* ------------------------------------------------------------ kontroldatabasen */

function control_db(): PDO
{
    static $pdo = null;
    if (!$pdo instanceof PDO) {
        if (CONTROL_DB_NAME === '' || CONTROL_DB_USER === '') {
            throw new RuntimeException('Kontroldatabasen er ikke sat op (CONTROL_DB_* i config.local.php).');
        }
        $pdo = pdo_mysql(CONTROL_DB_HOST, CONTROL_DB_PORT, CONTROL_DB_NAME, CONTROL_DB_USER, CONTROL_DB_PASS);
        control_migrate($pdo);
    }
    return $pdo;
}

/* --------------------------------------------------- kryptering af db-adgangskoder */

function secret_key(): string
{
    if (strlen(APP_KEY) < 32) {
        throw new RuntimeException('APP_KEY mangler eller er for kort i config.local.php (mindst 32 tegn, fx: php -r "echo bin2hex(random_bytes(32));").');
    }
    return sodium_crypto_generichash(APP_KEY, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
}

function encrypt_secret(string $plain): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, secret_key()));
}

function decrypt_secret(string $enc): string
{
    $raw = base64_decode($enc, true);
    $plain = $raw !== false && strlen($raw) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
        ? sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), secret_key())
        : false;
    if ($plain === false) {
        throw new RuntimeException('Databaseadgangskoden kunne ikke dekrypteres (er APP_KEY ændret?).');
    }
    return $plain;
}

/* ------------------------------------------------------------- aktiv installation */

function find_installation_by_slug(string $slug): ?array
{
    $st = control_db()->prepare('SELECT * FROM installations WHERE slug = ?');
    $st->execute([$slug]);
    return $st->fetch() ?: null;
}

function find_installation(int $id): ?array
{
    $st = control_db()->prepare('SELECT * FROM installations WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Den installation, forespørgslen (eller kommandolinjen) arbejder med – eller null i kontrolpanelet */
function current_installation(): ?array
{
    return $GLOBALS['KM_INSTALLATION'] ?? null;
}

/** Skift til en installation. Alle caches tømmes, og databasen forbindes på ny. */
function tenant_select(?array $inst): void
{
    $GLOBALS['KM_INSTALLATION'] = $inst;
    $GLOBALS['KM_DB'] = null;
    $GLOBALS['KM_CACHE_GEN'] = ($GLOBALS['KM_CACHE_GEN'] ?? 0) + 1;
}

/** Generation for statiske caches: ændres når der skiftes installation */
function cache_gen(): int
{
    return (int)($GLOBALS['KM_CACHE_GEN'] ?? 0);
}

function tenant_pdo(array $inst): PDO
{
    return pdo_mysql($inst['db_host'], (int)$inst['db_port'], $inst['db_name'], $inst['db_user'], decrypt_secret($inst['db_pass_enc']));
}

/** Klubbens database */
function db(): PDO
{
    $pdo = $GLOBALS['KM_DB'] ?? null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $inst = current_installation();
    if (!$inst) {
        throw new RuntimeException('Ingen installation valgt.');
    }
    $pdo = tenant_pdo($inst);
    tenant_migrate($pdo);
    return $GLOBALS['KM_DB'] = $pdo;
}

/** Klubbens navn (vises i toppen og i mails) */
function club_name(): string
{
    $i = current_installation();
    return $i ? $i['name'] : APP_NAME;
}

/**
 * Find ud af, hvad forespørgslen gælder ud fra værtsnavnet:
 *   ['control']             – hoveddomænet (kontrolpanelet)
 *   ['tenant', installation] – en klub
 *   ['unknown'] / ['suspended', installation]
 */
function resolve_host(string $host): array
{
    $host = strtolower(preg_replace('/:\d+$/', '', $host) ?? '');
    $main = main_domain();
    if ($host === $main || $host === 'www.' . $main) {
        return ['control'];
    }
    // Klubbens eget domæne, hvis proxyen bevarer værtsnavnet (ProxyPreserveHost On)
    if ($host !== '' && !str_ends_with($host, '.' . $main)) {
        $st = control_db()->prepare('SELECT * FROM installations WHERE custom_domain = ?');
        $st->execute([$host]);
        if ($inst = $st->fetch()) {
            return [$inst['status'] === 'active' ? 'tenant' : 'suspended', $inst];
        }
    }
    $suffix = '.' . $main;
    if (str_ends_with($host, $suffix)) {
        $slug = substr($host, 0, -strlen($suffix));
        if (valid_slug($slug) && ($inst = find_installation_by_slug($slug))) {
            return [$inst['status'] === 'active' ? 'tenant' : 'suspended', $inst];
        }
    }
    return ['unknown'];
}

function plain_error_page(int $code, string $title, string $text): never
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="da"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . h($title) . '</title>'
        . '<style>body{font-family:system-ui,sans-serif;background:#f5f7fb;color:#1d2433;display:grid;place-items:center;min-height:90vh;margin:0}'
        . 'main{background:#fff;padding:32px 40px;border-radius:12px;box-shadow:0 4px 16px rgba(16,24,40,.08);max-width:480px}</style></head>'
        . '<body><main><h1>' . h($title) . '</h1><p>' . h($text) . '</p></main></body></html>';
    exit;
}

/* ------------------------------------------------------- oprettelse af installationer */

function db_ident(string $s): string
{
    return '`' . str_replace('`', '', $s) . '`';
}

/**
 * Opret en ny installation: database, databasebruger (kun adgang til egen database), skema og
 * standardkurser. Med $manual bruges en database og bruger, som er oprettet på forhånd
 * (['db_name', 'db_user', 'db_pass']) – fx på et webhotel, hvor man ikke selv kan oprette brugere.
 */
function provision_installation(string $slug, string $name, string $adminEmail, ?array $manual, ?int $createdBy, bool $seed = true): array
{
    if (!valid_slug($slug)) {
        throw new ApiError('Subdomænet må kun indeholde små bogstaver, tal og bindestreg (højst 24 tegn) og må ikke være et reserveret navn.', 422);
    }
    if (find_installation_by_slug($slug)) {
        throw new ApiError('Subdomænet er allerede i brug.', 409);
    }
    $created = false;
    if ($manual) {
        $dbName = $manual['db_name'];
        $dbUser = $manual['db_user'];
        $dbPass = $manual['db_pass'];
    } else {
        if (PROVISION_DB_USER === '') {
            throw new ApiError('Der er ingen databasebruger til at oprette databaser (PROVISION_DB_USER). Angiv en eksisterende database og bruger.', 422);
        }
        $dbName = TENANT_DB_PREFIX . str_replace('-', '_', $slug);
        $dbUser = $dbName;
        $dbPass = bin2hex(random_bytes(20));
        $prov = pdo_mysql(TENANT_DB_HOST, TENANT_DB_PORT, null, PROVISION_DB_USER, PROVISION_DB_PASS);
        if ($prov->query('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ' . $prov->quote($dbName))->fetchColumn()) {
            throw new ApiError("Databasen $dbName findes allerede.", 409);
        }
        $account = $prov->quote($dbUser) . '@' . $prov->quote(TENANT_DB_USER_HOST);
        $prov->exec('CREATE DATABASE ' . db_ident($dbName) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        try {
            $prov->exec("CREATE USER $account IDENTIFIED BY " . $prov->quote($dbPass));
            $prov->exec('GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES ON '
                . db_ident($dbName) . ".* TO $account");
        } catch (Throwable $e) {
            $prov->exec('DROP DATABASE IF EXISTS ' . db_ident($dbName));
            throw $e;
        }
        $created = true;
    }
    $inst = [
        'slug' => $slug, 'name' => $name, 'admin_email' => $adminEmail, 'status' => 'active',
        'db_host' => TENANT_DB_HOST, 'db_port' => TENANT_DB_PORT, 'db_name' => $dbName, 'db_user' => $dbUser,
        'db_pass_enc' => encrypt_secret($dbPass), 'provisioned' => $created ? 1 : 0,
    ];
    try {
        $pdo = tenant_pdo($inst);
        if ($manual && $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchColumn() > 0) {
            throw new ApiError('Databasen er ikke tom.', 422);
        }
        tenant_migrate($pdo);
        if ($seed) {
            tenant_seed($pdo);
        }
        control_db()->prepare('INSERT INTO installations (slug, name, admin_email, status, db_host, db_port, db_name, db_user, db_pass_enc,
                               provisioned, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$slug, $name, $adminEmail, 'active', $inst['db_host'], $inst['db_port'], $dbName, $dbUser,
                       $inst['db_pass_enc'], $inst['provisioned'], $createdBy, now()]);
    } catch (Throwable $e) {
        if ($created) {
            drop_tenant_database($dbName, $dbUser);
        }
        if ($e instanceof PDOException && $manual) {
            throw new ApiError('Kunne ikke bruge databasen: ' . $e->getMessage(), 422);
        }
        throw $e;
    }
    return find_installation_by_slug($slug);
}

function drop_tenant_database(string $dbName, string $dbUser): void
{
    $prov = pdo_mysql(TENANT_DB_HOST, TENANT_DB_PORT, null, PROVISION_DB_USER, PROVISION_DB_PASS);
    $prov->exec('DROP DATABASE IF EXISTS ' . db_ident($dbName));
    $prov->exec('DROP USER IF EXISTS ' . $prov->quote($dbUser) . '@' . $prov->quote(TENANT_DB_USER_HOST));
}

/** Invitation til klubbens (første) administrator. Returnerer linket. */
function invite_installation_admin(array $inst, string $email, string $name = ''): string
{
    $prev = current_installation();
    tenant_select($inst);
    try {
        $st = db()->prepare('SELECT 1 FROM users WHERE email = ?');
        $st->execute([$email]);
        if ($st->fetchColumn()) {
            throw new ApiError('Der findes allerede en bruger med den e-mail i klubben.', 409);
        }
        $raw = create_user_token('invite', $email, $name, 'admin', null, null);
        $link = tenant_public_url($inst) . '/accept.php?token=' . $raw;
        send_mail($email, 'Din klatremusen-installation: ' . $inst['name'],
            "Hej" . ($name !== '' ? " $name" : '') . "\n\nDer er oprettet en klatremusen-installation til {$inst['name']}:\n"
            . tenant_public_url($inst) . "\n\nDu er inviteret som administrator. Opret din konto her (linket virker i 7 dage):\n$link\n");
        return $link;
    } finally {
        tenant_select($prev);
    }
}

/** Kør $fn for hver aktiv installation (cron) */
function each_installation(callable $fn): void
{
    foreach (control_db()->query("SELECT * FROM installations WHERE status = 'active' ORDER BY slug")->fetchAll() as $inst) {
        tenant_select($inst);
        try {
            $fn($inst);
        } catch (Throwable $e) {
            error_log('[klatremusen] ' . $inst['slug'] . ': ' . $e);
            fwrite(STDERR, $inst['slug'] . ': ' . $e->getMessage() . PHP_EOL);
        }
    }
    tenant_select(null);
}

/* ------------------------------------------------------------------ indstillinger */

function setting(string $key, string $default = ''): string
{
    static $cache = [], $gen = -1;
    if ($gen !== cache_gen()) {
        $cache = [];
        $gen = cache_gen();
        foreach (db()->query('SELECT k, v FROM settings') as $r) {
            $cache[$r['k']] = $r['v'];
        }
    }
    return $cache[$key] ?? $default;
}

function setting_set(string $key, string $value): void
{
    db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$key, $value]);
    $GLOBALS['KM_CACHE_GEN'] = cache_gen() + 1;
}
