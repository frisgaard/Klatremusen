<?php
declare(strict_types=1);

/*
 * Installationer (klubber) og kontrolpanel.
 *
 *   https://control.MAIN_DOMAIN/musen/   – det globale kontrolpanel (CONTROL_SUBDOMAIN, APP_PATH)
 *   https://<klub>.MAIN_DOMAIN/musen/    – klubbens egen installation
 *
 * Forespørgslens værtsnavn afgør, hvilken klub der er tale om. Hver klub har sine egne tabeller
 * (TABLE_PREFIX . '<siteID>_'), og klubbens forbindelse (KmPDO) kan kun ramme dem. Sessioner
 * gælder kun for det værtsnavn og den klub, de er oprettet i. En klub kan derfor ikke se eller
 * ændre andre klubbers data.
 */

/** Subdomæner, der ikke kan bruges til klubber */
const RESERVED_SLUGS = ['www', 'control', 'admin', 'api', 'mail', 'smtp', 'imap', 'pop', 'ftp', 'webmail', 'cpanel',
                        'support', 'static', 'assets', 'cdn', 'ns1', 'ns2', 'localhost', 'test', 'dev', 'staging'];

function valid_slug(string $slug): bool
{
    return (bool)preg_match('/^[a-z0-9](?:[a-z0-9-]{0,22}[a-z0-9])?$/', $slug)
        && !in_array($slug, RESERVED_SLUGS, true) && $slug !== CONTROL_SUBDOMAIN
        // "global" er kontrolpanelets tabelpræfiks
        && !preg_match('/^global(-|$)/', $slug)
        // MySQL tillader højst 64 tegn i et tabelnavn
        && strlen(tenant_prefix($slug)) + max(array_map('strlen', TENANT_TABLES)) <= 64;
}

function main_domain(): string
{
    return strtolower(trim(MAIN_DOMAIN, '. '));
}

function public_base(string $host): string
{
    return PUBLIC_SCHEME . '://' . $host . (PUBLIC_PORT !== '' ? ':' . PUBLIC_PORT : '');
}

/** Stien klatremusen ligger under på subdomænerne, fx '/musen' ('' = roden) */
function app_path(): string
{
    return rtrim(APP_PATH, '/');
}

function control_host(): string
{
    return CONTROL_SUBDOMAIN . '.' . main_domain();
}

/** Kontrolpanelet: https://control.MAIN_DOMAIN/musen */
function control_url(): string
{
    return public_base(control_host()) . app_path();
}

/** Klubbens direkte adresse: https://<siteID>.MAIN_DOMAIN/musen (bruges bl.a. til support-links) */
/** Klubbens værtsnavn under hoveddomænet, fx ojkk.klatretech.dk */
function tenant_host(array $inst): string
{
    return $inst['slug'] . '.' . main_domain();
}

function tenant_url(array $inst): string
{
    return public_base(tenant_host($inst)) . app_path();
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

/**
 * Stien i browserens adresse: '' når forespørgslen kommer via klubbens eget domæne (proxyen
 * sender roden af domænet til /musen/), ellers APP_PATH. Bruges til session-cookiens sti.
 */
function public_path(): string
{
    $inst = current_installation();
    if ($inst && !empty($inst['custom_domain']) && request_origin() === 'https://' . $inst['custom_domain']) {
        return '';
    }
    return app_path();
}

/** .htaccess til klubbens eget domæne: alt sendes via proxy til klubbens adresse på MAIN_DOMAIN */
function proxy_htaccess(array $inst): string
{
    $tpl = (string)file_get_contents(__DIR__ . '/../proxy/htaccess.dist');
    return str_replace([PROXY_TARGET_TEMPLATE, '#klubbens-navn#', '#eget-domæne#'],
        [tenant_url($inst), $inst['name'], $inst['custom_domain'] ?: 'klubbens-domæne.dk'], $tpl);
}

/** Pladsholderen i proxy/htaccess.dist for klubbens adresse */
const PROXY_TARGET_TEMPLATE = 'https://#klubbens-siteID#.klatretech.dk/musen';

/* ------------------------------------------------------------ kontrolpanelets tabeller */

function control_db(): KmPDO
{
    static $pdo = null;
    if (!$pdo instanceof PDO) {
        $pdo = km_connect(control_prefix(), CONTROL_TABLES);
        control_migrate($pdo);
    }
    return $pdo;
}

/* ------------------------------------------------- kryptering af hemmeligheder */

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
        throw new RuntimeException('En gemt hemmelighed kunne ikke dekrypteres (er APP_KEY ændret?).');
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

/** Forbindelse, der kun kan ramme klubbens egne tabeller */
function tenant_pdo(array $inst): KmPDO
{
    return km_connect(tenant_prefix($inst['slug']), TENANT_TABLES);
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
 *   ['control']             – control.MAIN_DOMAIN (kontrolpanelet)
 *   ['tenant', installation] – en klub
 *   ['unknown'] / ['suspended', installation]
 */
function resolve_host(string $host): array
{
    $host = strtolower(preg_replace('/:\d+$/', '', $host) ?? '');
    $main = main_domain();
    if ($host === control_host()) {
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

/** Findes der allerede tabeller med klubbens præfiks? */
function tenant_tables_exist(string $slug): array
{
    $names = array_map(fn($t) => tenant_prefix($slug) . $t, TENANT_TABLES);
    $st = control_db()->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('
        . implode(',', array_fill(0, count($names), '?')) . ')');
    $st->execute($names);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Opret en ny installation: klubbens tabeller (med præfikset klatremusen_<siteID>_) og standardkurserne.
 */
function provision_installation(string $slug, string $name, string $adminEmail, ?int $createdBy, bool $seed = true): array
{
    if (!valid_slug($slug)) {
        throw new ApiError('Subdomænet må kun indeholde små bogstaver, tal og bindestreg (højst 24 tegn) og må ikke være et reserveret navn.', 422);
    }
    if (find_installation_by_slug($slug)) {
        throw new ApiError('Subdomænet er allerede i brug.', 409);
    }
    if (tenant_tables_exist($slug)) {
        throw new ApiError('Der findes allerede tabeller med præfikset ' . tenant_prefix($slug) . ' i databasen.', 409);
    }
    try {
        $pdo = tenant_pdo(['slug' => $slug]);
        tenant_migrate($pdo);
        if ($seed) {
            tenant_seed($pdo);
        }
        control_db()->prepare('INSERT INTO installations (slug, name, admin_email, status, created_by, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$slug, $name, $adminEmail, 'active', $createdBy, now()]);
    } catch (Throwable $e) {
        drop_tenant_tables($slug);
        throw $e;
    }
    $inst = find_installation_by_slug($slug);
    if (certs_enabled()) {
        cert_request(tenant_host($inst), (int)$inst['id']);   // hentes af bin/certs.php
    }
    return $inst;
}

/** Slet alle klubbens tabeller (kun tabellerne med præfikset for præcis denne klub) */
function drop_tenant_tables(string $slug): void
{
    $pdo = control_db();
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach (TENANT_TABLES as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . tenant_prefix($slug) . $t . '`');
        }
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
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
        $link = tenant_public_url($inst) . '/accept?token=' . $raw;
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
            if (defined('STDERR')) {
                fwrite(STDERR, $inst['slug'] . ': ' . $e->getMessage() . PHP_EOL);
            }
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
