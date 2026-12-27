<?php
declare(strict_types=1);

/* JSON-API for det globale kontrolpanel. Kun globale administratorer med bekræftet passkey. */

const KM_CONTROL_PAGE = true;
const KM_JSON_API = true;
ob_start();
require __DIR__ . '/../lib/bootstrap.php';
ini_set('display_errors', '0');   // aldrig midt i JSON-svaret
km_collect_warnings();
require __DIR__ . '/../lib/control_auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/* Handling => krævet tilstand (verify: mangler passkey, enroll: skal registrere første passkey) */
const CONTROL_ACTIONS = [
    'mfa_options' => 'verify', 'mfa_verify' => 'verify',
    'key_register_options' => 'enroll', 'key_register' => 'enroll', 'key_delete' => 'ok',
    'overview' => 'ok', 'installation_create' => 'ok', 'installation_status' => 'ok', 'installation_invite' => 'ok',
    'installation_delete' => 'ok', 'installation_domain' => 'ok', 'installation_htaccess' => 'ok', 'support_start' => 'ok', 'support_end' => 'ok', 'support_log' => 'ok',
    'admin_invite' => 'ok', 'admin_delete' => 'ok', 'cert_request' => 'ok', 'cert_remove' => 'ok',
];

function out(array $data, int $code = 200): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    $data += km_debug_fields();
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function str_in(array $in, string $k, int $max, string $label, bool $req = true): string
{
    $v = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', is_scalar($in[$k] ?? null) ? (string)$in[$k] : '') ?? '');
    if ($req && $v === '') {
        throw new ApiError("$label skal udfyldes.", 422);
    }
    if (mb_strlen($v) > $max) {
        throw new ApiError("$label er for lang (højst $max tegn).", 422);
    }
    return $v;
}

function email_in(array $in, string $k = 'email'): string
{
    $e = mb_strtolower(str_in($in, $k, 254, 'E-mail'));
    if (!filter_var($e, FILTER_VALIDATE_EMAIL)) {
        throw new ApiError('E-mailadressen er ugyldig.', 422);
    }
    return $e;
}

function inst_in(array $in): array
{
    $inst = find_installation((int)($in['installation_id'] ?? 0));
    if (!$inst) {
        throw new ApiError('Installationen findes ikke.', 404);
    }
    return $inst;
}

try {
    $action = (string)($_GET['action'] ?? '');
    if (!isset(CONTROL_ACTIONS[$action])) {
        throw new ApiError('Ukendt handling', 400);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        throw new ApiError('Metoden er ikke tilladt', 405);
    }
    if (!hash_equals(csrf_token(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        throw new ApiError('Din session er udløbet. Genindlæs siden og prøv igen.', 419);
    }
    $in = json_decode((string)file_get_contents('php://input'), true);
    $in = is_array($in) ? $in : [];
    $admin = ga_session_admin();
    $state = ga_state($admin);
    $need = CONTROL_ACTIONS[$action];
    if (!($state === $need || ($need === 'enroll' && $state === 'ok'))) {
        throw new ApiError($state === 'none' ? 'Du er ikke logget ind.' : 'Bekræft først dit login med passkey.', 401);
    }
    out(['ok' => true] + ('control_' . $action)($in, $admin));
} catch (ApiError $e) {
    out(['ok' => false, 'error' => $e->getMessage()], $e->getCode());
} catch (Throwable $e) {
    error_log('[klatremusen] control: ' . $e);
    out(['ok' => false, 'error' => km_server_error_message($e)] + km_debug_fields($e), 500);
}

/* --------------------------------------------------------------- login og passkeys */

function control_mfa_options(array $in, array $a): array
{
    return ['publicKey' => ga_get_args((int)$a['id'], 'ga-login')->publicKey];
}

function control_mfa_verify(array $in, array $a): array
{
    if (ga_too_many('ga-mfa:' . $a['id'], 8)) {
        throw new ApiError('For mange forsøg. Vent et kvarter.', 429);
    }
    try {
        ga_finish_get((int)$a['id'], $in, 'ga-login');
    } catch (ApiError $e) {
        ga_record_failure('ga-mfa:' . $a['id']);
        throw $e;
    }
    session_regenerate_id(true);
    $_SESSION['ga_mfa'] = true;
    return [];
}

function control_key_register_options(array $in, array $a): array
{
    return ['publicKey' => ga_create_args($a)->publicKey];
}

function control_key_register(array $in, array $a): array
{
    $first = ga_key_count((int)$a['id']) === 0;
    ga_finish_create($a, $in, str_in($in, 'name', 100, 'Navn', false));
    if ($first) {
        // Den første passkey er netop bevist ved registreringen
        session_regenerate_id(true);
        $_SESSION['ga_mfa'] = true;
    }
    return [];
}

function control_key_delete(array $in, array $a): array
{
    if (ga_key_count((int)$a['id']) <= 1) {
        throw new ApiError('Du skal have mindst én passkey.', 422);
    }
    control_db()->prepare('DELETE FROM global_admin_keys WHERE id = ? AND admin_id = ?')->execute([(int)($in['key_id'] ?? 0), $a['id']]);
    return [];
}

/* ------------------------------------------------------------------- oversigt */

function control_overview(array $in, array $a): array
{
    $db = control_db();
    $insts = [];
    foreach ($db->query('SELECT * FROM installations ORDER BY name')->fetchAll() as $i) {
        $users = null;
        try {
            // Citeret tabelnavn med klubbens præfiks (røres ikke af kontrolpanelets præfiks)
            $users = (int)$db->query('SELECT COUNT(*) FROM `' . tenant_prefix($i['slug']) . 'users`')->fetchColumn();
        } catch (Throwable $e) {
            error_log('[klatremusen] overview ' . $i['slug'] . ': ' . $e->getMessage());
        }
        $insts[] = [
            'id' => (int)$i['id'], 'slug' => $i['slug'], 'name' => $i['name'], 'url' => tenant_url($i), 'status' => $i['status'],
            'custom_domain' => $i['custom_domain'], 'public_url' => tenant_public_url($i),
            'admin_email' => $i['admin_email'], 'table_prefix' => tenant_prefix($i['slug']),
            'created_at' => $i['created_at'], 'users' => $users, 'host' => tenant_host($i),
        ];
    }
    $certs = array_map('cert_public', $db->query('SELECT * FROM certificates ORDER BY hostname')->fetchAll());
    $grants = array_map(fn($g) => [
        'id' => (int)$g['id'], 'installation' => $g['inst_name'], 'slug' => $g['slug'], 'admin' => $g['admin_name'],
        'reason' => $g['reason'], 'created_at' => $g['created_at'], 'used_at' => $g['used_at'],
        'link_expires_at' => $g['link_expires_at'], 'session_expires_at' => $g['session_expires_at'],
        'write' => $g['write_requested_at'] === null ? 'none' : ($g['write_decided_at'] === null ? 'pending' : ((int)$g['write_approved'] === 1 ? 'approved' : 'rejected')),
        'write_decided_by' => $g['write_decided_by'], 'ended_at' => $g['ended_at'], 'ended_by' => $g['ended_by'],
        'status' => $g['ended_at'] !== null ? 'ended' : ($g['used_at'] === null
            ? ($g['link_expires_at'] > now() ? 'link' : 'expired')
            : ($g['session_expires_at'] > now() ? 'active' : 'expired')),
        'mine' => (int)$g['admin_id'] === (int)$a['id'],
    ], $db->query('SELECT g.*, i.name AS inst_name, i.slug, a.name AS admin_name FROM support_grants g
                   JOIN installations i ON i.id = g.installation_id JOIN global_admins a ON a.id = g.admin_id
                   ORDER BY g.id DESC LIMIT 50')->fetchAll());
    $admins = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'email' => $r['email'],
        'keys' => (int)$r['k'], 'last_login_at' => $r['last_login_at'], 'me' => (int)$r['id'] === (int)$a['id']],
        $db->query('SELECT a.*, (SELECT COUNT(*) FROM global_admin_keys k WHERE k.admin_id = a.id) AS k FROM global_admins a ORDER BY a.name')->fetchAll());
    $keys = array_map(fn($k) => ['id' => (int)$k['id'], 'name' => $k['name'], 'created_at' => $k['created_at'], 'last_used_at' => $k['last_used_at']],
        ga_keys((int)$a['id']));
    return [
        'installations' => $insts, 'grants' => $grants, 'admins' => $admins, 'keys' => $keys,
        'me' => ['id' => (int)$a['id'], 'name' => $a['name'], 'email' => $a['email']],
        'main_domain' => main_domain(), 'app_path' => app_path(), 'table_prefix' => TABLE_PREFIX,
        'support_minutes' => SUPPORT_SESSION_MINUTES, 'link_minutes' => SUPPORT_LINK_MINUTES,
        'cron' => ['enabled' => CRON_KEY !== '', 'url' => control_url() . '/cron?key=', 'last_run' => control_setting('cron_url_last_run'),
                   'staffing_last_run' => control_setting('staffing_last_run')],
        'certs' => ['enabled' => certs_enabled(), 'list' => $certs, 'mode' => cert_mode(), 'folder' => WEBHOTEL_FOLDER, 'api' => SIMPLY_API_KEY !== '', 'last_run' => control_setting('certs_last_run'),
                    'control_host' => control_host(), 'now' => now(),
                    'staging' => str_contains(ACME_DIRECTORY, 'staging')],
    ];
}

/* ------------------------------------------------------------- SSL-certifikater */

function cert_host_in(array $in): string
{
    $h = strtolower(trim(str_in($in, 'hostname', 253, 'Værtsnavn'), ". \t"));
    if (!cert_host_allowed($h)) {
        throw new ApiError('Certifikater kan kun laves til værtsnavne under ' . main_domain() . ' (fx noget.' . main_domain() . ').', 422);
    }
    return $h;
}

/** Bestil et nyt certifikat eller forny et eksisterende nu */
function control_cert_request(array $in, array $a): array
{
    if (!certs_enabled()) {
        throw new ApiError('SSL-certifikater er ikke slået til (SIMPLY_API_KEY i config.local.php).', 409);
    }
    // (webhotel: "Tjek nu"; server: hent/forny nu)
    $host = cert_host_in($in);
    $existing = cert_find($host);
    if ($existing && $existing['status'] === 'remove') {
        throw new ApiError('Certifikatet er ved at blive fjernet. Prøv igen om et par minutter.', 409);
    }
    $inst = null;
    if (preg_match('/^([a-z0-9-]+)\.' . preg_quote(main_domain(), '/') . '$/', $host, $m)) {
        $inst = find_installation_by_slug($m[1]);
    }
    cert_request($host, $inst ? (int)$inst['id'] : null, true);
    return ['certificate' => cert_public(cert_find($host))];
}

/** Fjern et ekstra certifikat (ikke klubbernes eller kontrolpanelets) */
function control_cert_remove(array $in, array $a): array
{
    $host = cert_host_in($in);
    $c = cert_find($host) ?? throw new ApiError('Certifikatet findes ikke.', 404);
    if ($c['installation_id'] !== null || $host === control_host()) {
        throw new ApiError('Certifikatet hører til en klub eller kontrolpanelet og kan ikke fjernes her.', 409);
    }
    cert_release($host);
    return [];
}

/* --------------------------------------------------------------- installationer */

function control_installation_create(array $in, array $a): array
{
    $slug = mb_strtolower(str_in($in, 'slug', 40, 'Subdomæne'));
    $name = str_in($in, 'name', 100, 'Klubbens navn');
    $email = email_in($in, 'admin_email');
    $adminName = str_in($in, 'admin_name', 80, 'Administratorens navn', false);
    $domain = domain_in($in);
    $inst = provision_installation($slug, $name, $email, (int)$a['id']);
    if ($domain !== null) {
        control_db()->prepare('UPDATE installations SET custom_domain = ? WHERE id = ?')->execute([$domain, $inst['id']]);
        $inst = find_installation((int)$inst['id']);
    }
    $link = invite_installation_admin($inst, $email, $adminName);
    return ['id' => (int)$inst['id'], 'url' => tenant_public_url($inst), 'invite_link' => $link];
}

/** Klubbens eget domæne (tom = intet) */
function domain_in(array $in): ?string
{
    $d = strtolower(trim(str_in($in, 'custom_domain', 253, 'Domæne', false), ". \t"));
    $d = preg_replace('#^https?://#', '', $d) ?? '';
    $d = rtrim($d, '/');
    if ($d === '') {
        return null;
    }
    if (!valid_domain($d) || $d === main_domain() || str_ends_with($d, '.' . main_domain())) {
        throw new ApiError('Ugyldigt domæne. Skriv fx booking.klatreklubben.dk (ikke et subdomæne af ' . main_domain() . ').', 422);
    }
    $st = control_db()->prepare('SELECT 1 FROM installations WHERE custom_domain = ? AND id != ?');
    $st->execute([$d, (int)($in['installation_id'] ?? 0)]);
    if ($st->fetchColumn()) {
        throw new ApiError('Domænet bruges allerede af en anden klub.', 409);
    }
    return $d;
}

/** Sæt eller fjern klubbens eget domæne */
function control_installation_domain(array $in, array $a): array
{
    $inst = inst_in($in);
    $d = domain_in($in);
    control_db()->prepare('UPDATE installations SET custom_domain = ? WHERE id = ?')->execute([$d, $inst['id']]);
    return ['custom_domain' => $d];
}

/** Udfyldt .htaccess til klubbens eget domæne (proxy til klubbens subdomæne) */
function control_installation_htaccess(array $in, array $a): array
{
    $inst = inst_in($in);
    return ['htaccess' => proxy_htaccess($inst), 'target' => tenant_url($inst)];
}

function control_installation_status(array $in, array $a): array
{
    $inst = inst_in($in);
    $status = (string)($in['status'] ?? '');
    if (!in_array($status, ['active', 'suspended'], true)) {
        throw new ApiError('Ugyldig status.', 422);
    }
    control_db()->prepare('UPDATE installations SET status = ? WHERE id = ?')->execute([$status, $inst['id']]);
    return [];
}

function control_installation_invite(array $in, array $a): array
{
    $inst = inst_in($in);
    $email = email_in($in);
    return ['invite_link' => invite_installation_admin($inst, $email, str_in($in, 'name', 80, 'Navn', false))];
}

function control_installation_delete(array $in, array $a): array
{
    $inst = inst_in($in);
    if ((string)($in['confirm'] ?? '') !== $inst['slug']) {
        throw new ApiError('Skriv subdomænet for at bekræfte sletningen.', 422);
    }
    control_db()->prepare('DELETE FROM installations WHERE id = ?')->execute([$inst['id']]);
    drop_tenant_tables($inst['slug']);
    if (cert_find(tenant_host($inst))) {
        cert_release(tenant_host($inst));   // bin/certs.php sletter certifikatet og vhost'en
    }
    return [];
}

/* ---------------------------------------------------------------------- support */

/** Engangslink til support-adgang. Det skal bekræftes med passkey på klubbens subdomæne. */
function control_support_start(array $in, array $a): array
{
    $inst = inst_in($in);
    if ($inst['status'] !== 'active') {
        throw new ApiError('Installationen er lukket.', 409);
    }
    $reason = str_in($in, 'reason', 500, 'Begrundelse');
    $raw = bin2hex(random_bytes(32));
    $exp = (new DateTimeImmutable('+' . SUPPORT_LINK_MINUTES . ' minutes'))->format('Y-m-d H:i:s');
    control_db()->prepare('INSERT INTO support_grants (installation_id, admin_id, reason, token_hash, created_at, link_expires_at) VALUES (?,?,?,?,?,?)')
        ->execute([$inst['id'], $a['id'], $reason, hash('sha256', $raw), now(), $exp]);
    $id = (int)control_db()->lastInsertId();
    support_log($id, 'link', $a['name']);
    return ['link' => tenant_url($inst) . '/support?token=' . $raw, 'expires_at' => $exp];
}

function control_support_end(array $in, array $a): array
{
    $g = support_grant((int)($in['grant_id'] ?? 0));
    if (!$g) {
        throw new ApiError('Support-adgangen findes ikke.', 404);
    }
    support_end($g, $a['name'] . ' (kontrolpanel)');
    return [];
}

function control_support_log(array $in, array $a): array
{
    $st = control_db()->prepare('SELECT at, action, detail FROM support_log WHERE grant_id = ? ORDER BY id');
    $st->execute([(int)($in['grant_id'] ?? 0)]);
    return ['log' => $st->fetchAll()];
}

/* ------------------------------------------------------------ globale administratorer */

function control_admin_invite(array $in, array $a): array
{
    $email = email_in($in);
    if (ga_find_by_email($email)) {
        throw new ApiError('Der findes allerede en global administrator med den e-mail.', 409);
    }
    return ['invite_link' => ga_create_invite($email, str_in($in, 'name', 80, 'Navn', false), (int)$a['id'])];
}

function control_admin_delete(array $in, array $a): array
{
    $id = (int)($in['admin_id'] ?? 0);
    if ($id === (int)$a['id']) {
        throw new ApiError('Du kan ikke slette dig selv.', 422);
    }
    if ((int)control_db()->query('SELECT COUNT(*) FROM global_admins')->fetchColumn() <= 1) {
        throw new ApiError('Den sidste globale administrator kan ikke slettes.', 422);
    }
    control_db()->prepare('DELETE FROM global_admins WHERE id = ?')->execute([$id]);
    return [];
}
