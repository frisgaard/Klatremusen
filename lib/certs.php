<?php
declare(strict_types=1);

/*
 * SSL-certifikater fra Let's Encrypt (ACME, RFC 8555) med DNS-validering (dns-01) via Simply.com.
 *
 * Simply-delen er en PHP-udgave af certbot-dns-simply (https://github.com/JohNan/certbot-dns-simply,
 * Apache-2.0): TXT-posten _acme-challenge.<værtsnavn> oprettes og slettes igen via Simply.com's API.
 *
 * Kontrolpanelet bestiller certifikater (tabellen certificates). bin/certs.php – kørt af cron –
 * henter, fornyer og fjerner dem, skriver filerne i CERT_DIR og evt. en Apache-vhost pr. værtsnavn
 * og genindlæser webserveren. Private nøgler gemmes kun som filer, aldrig i databasen.
 */

final class CertError extends RuntimeException {}

function cert_mode(): string
{
    return CERT_MODE === 'server' ? 'server' : 'webhotel';
}

/** Webhotel: overvågning er altid slået til. Server: kræver Simply-nøglen til DNS-valideringen. */
function certs_enabled(): bool
{
    return cert_mode() === 'webhotel' || SIMPLY_API_KEY !== '';
}

/** Værtsnavne, der må have et certifikat: <noget>.MAIN_DOMAIN */
function cert_host_allowed(string $host): bool
{
    return valid_domain($host) && str_ends_with($host, '.' . main_domain()) && strlen($host) <= 253;
}

/* ------------------------------------------------------------------ */
/* HTTP                                                                */
/* ------------------------------------------------------------------ */

/** @return array{0:int,1:array<string,string>,2:string} status, headere (små bogstaver), krop */
function cert_http(string $method, string $url, ?string $body = null, array $headers = []): array
{
    $http = ['method' => $method, 'timeout' => 30, 'ignore_errors' => true, 'follow_location' => 0,
             'header' => implode("\r\n", $headers), 'user_agent' => 'klatremusen-certs'];
    if ($body !== null) {
        $http['content'] = $body;
    }
    $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
    if (ACME_CA_FILE !== '') {
        $ssl['cafile'] = ACME_CA_FILE;
    }
    $res = @file_get_contents($url, false, stream_context_create(['http' => $http, 'ssl' => $ssl]));
    if ($res === false && empty($http_response_header)) {
        $err = error_get_last()['message'] ?? 'ukendt fejl';
        throw new CertError("Kunne ikke kontakte $url: " . preg_replace('/^.*?: /', '', $err));
    }
    $status = 0;
    $h = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int)$m[1];
            $h = [];   // kun headerne fra det sidste svar
        } elseif (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $h[strtolower(trim($k))] = trim($v);
        }
    }
    return [$status, $h, (string)$res];
}

/* ------------------------------------------------------------------ */
/* Simply.com DNS (efter certbot-dns-simply)                           */
/* ------------------------------------------------------------------ */

const ACME_CHALLENGE_TTL = 60;

function simply_request(string $method, string $endpoint, ?array $data = null): array
{
    [$st, , $body] = cert_http($method, rtrim(SIMPLY_API_URL, '/') . $endpoint,
        $data === null ? null : json_encode($data),
        ['Authorization: Bearer ' . SIMPLY_API_KEY, 'Content-Type: application/json', 'Accept: application/json']);
    $json = json_decode($body, true);
    if ($st < 200 || $st >= 300) {
        $msg = is_array($json) ? ($json['error'] ?? $json['message'] ?? null) : null;
        if (is_array($msg)) {
            $msg = json_encode($msg, JSON_UNESCAPED_UNICODE);
        }
        throw new CertError("Simply.com API-fejl ($method $endpoint, HTTP $st): " . ($msg ?: (trim($body) ?: 'intet svar')));
    }
    if (!is_array($json)) {
        throw new CertError("Simply.com svarede ikke med JSON ($method $endpoint)");
    }
    return $json;
}

/** "a.b.c" → ["a.b.c", "b.c", "c"] (som certbot's base_domain_name_guesses) */
function base_domain_name_guesses(string $domain): array
{
    $parts = explode('.', $domain);
    $out = [];
    for ($i = 0; $i < count($parts); $i++) {
        $out[] = implode('.', array_slice($parts, $i));
    }
    return $out;
}

/** @return array{0:string,1:string} [produkt-id, zone] for det mest specifikke produkt, der har domænet */
function simply_find_product(string $domain): array
{
    $products = simply_request('GET', '/my/products/')['products'] ?? [];
    foreach (base_domain_name_guesses($domain) as $guess) {
        foreach ($products as $p) {
            $names = [$p['domain']['name'] ?? null, $p['domain']['name_idn'] ?? null, $p['object'] ?? null];
            foreach ($names as $n) {
                if (is_string($n) && strcasecmp($n, $guess) === 0) {
                    return [(string)$p['object'], $guess];
                }
            }
        }
    }
    throw new CertError('Intet produkt på Simply.com-kontoen passer til ' . $domain . ' (prøvede ' . implode(', ', base_domain_name_guesses($domain)) . ')');
}

function simply_add_txt(string $domain, string $name, string $value): void
{
    [$product] = simply_find_product($domain);
    simply_request('POST', '/my/products/' . rawurlencode($product) . '/dns/records/',
        ['name' => $name, 'type' => 'TXT', 'data' => $value, 'priority' => 0, 'ttl' => ACME_CHALLENGE_TTL]);
}

function simply_del_txt(string $domain, string $name, string $value): int
{
    [$product, $zone] = simply_find_product($domain);
    $records = simply_request('GET', '/my/products/' . rawurlencode($product) . '/dns/records/')['records'] ?? [];
    // API'et giver navne relativt til zonen (_acme-challenge.foo), så begge former accepteres
    $accepted = [$name, str_ends_with($name, '.' . $zone) ? substr($name, 0, -strlen('.' . $zone)) : $name];
    $n = 0;
    foreach ($records as $r) {
        if (($r['type'] ?? '') === 'TXT' && in_array($r['name'] ?? '', $accepted, true) && ($r['data'] ?? '') === $value) {
            simply_request('DELETE', '/my/products/' . rawurlencode($product) . '/dns/records/' . rawurlencode((string)$r['record_id']) . '/');
            $n++;
        }
    }
    return $n;
}

/** Webhotellets subdomæner: [fqdn => mappe], eller null uden API-nøgle */
function simply_subdomains(string $domain): ?array
{
    if (SIMPLY_API_KEY === '') {
        return null;
    }
    [$product] = simply_find_product($domain);
    $out = [];
    foreach (simply_request('GET', '/my/products/' . rawurlencode($product) . '/subdomains/')['subdomains'] ?? [] as $s) {
        $out[strtolower((string)($s['fqdn'] ?? ''))] = (string)($s['folder'] ?? '');
    }
    return $out;
}

/* ------------------------------------------------------------------ */
/* ACME (Let's Encrypt)                                                */
/* ------------------------------------------------------------------ */

function b64url(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

final class AcmeClient
{
    private array $dir;
    private ?string $nonce = null;
    private ?string $kid = null;
    private OpenSSLAsymmetricKey $key;
    private array $jwk;
    /** @var callable */
    private $log;

    public function __construct(private string $directoryUrl, private string $stateDir, ?callable $log = null)
    {
        $this->log = $log ?? static function (string $s): void {};
        [$st, , $body] = cert_http('GET', $directoryUrl);
        $dir = json_decode($body, true);
        if ($st !== 200 || !is_array($dir) || empty($dir['newOrder'])) {
            throw new CertError("ACME-serveren svarede ikke korrekt ($directoryUrl, HTTP $st)");
        }
        $this->dir = $dir;
        $this->loadAccountKey();
    }

    /** Kontonøglen (RSA 2048) og konto-URL'en gemmes pr. ACME-server i CERT_DIR */
    private function loadAccountKey(): void
    {
        $base = $this->stateDir . '/account-' . substr(hash('sha256', $this->directoryUrl), 0, 12);
        if (is_file($base . '.key')) {
            $key = openssl_pkey_get_private((string)file_get_contents($base . '.key'));
            if (!$key) {
                throw new CertError("Kan ikke læse kontonøglen $base.key");
            }
        } else {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            openssl_pkey_export($key, $pem);
            cert_write_file($base . '.key', $pem, 0600);
        }
        $this->key = $key;
        $d = openssl_pkey_get_details($key)['rsa'];
        $this->jwk = ['e' => b64url($d['e']), 'kty' => 'RSA', 'n' => b64url($d['n'])];   // sorteret til thumbprint
        $this->kid = is_file($base . '.json') ? (json_decode((string)file_get_contents($base . '.json'), true)['kid'] ?? null) : null;
        if ($this->kid === null) {
            $payload = ['termsOfServiceAgreed' => true];
            if (ACME_EMAIL !== '') {
                $payload['contact'] = ['mailto:' . ACME_EMAIL];
            }
            [$st, $h] = $this->post($this->dir['newAccount'], $payload, true);
            if (($st !== 200 && $st !== 201) || empty($h['location'])) {
                throw new CertError('Kunne ikke oprette konto hos ACME-serveren');
            }
            $this->kid = $h['location'];
            cert_write_file($base . '.json', json_encode(['kid' => $this->kid, 'directory' => $this->directoryUrl]), 0600);
            ($this->log)('ACME-konto oprettet: ' . $this->kid);
        }
    }

    public function thumbprint(): string
    {
        return b64url(hash('sha256', json_encode($this->jwk), true));
    }

    private function newNonce(): string
    {
        [, $h] = cert_http('HEAD', $this->dir['newNonce']);
        if (empty($h['replay-nonce'])) {
            throw new CertError('ACME-serveren gav ingen nonce');
        }
        return $h['replay-nonce'];
    }

    /**
     * Signeret POST. $payload null = POST-as-GET.
     * @return array{0:int,1:array<string,string>,2:string,3:?array}
     */
    public function post(string $url, ?array $payload, bool $useJwk = false, string $accept = 'application/json'): array
    {
        for ($try = 0; ; $try++) {
            $protected = ['alg' => 'RS256', 'nonce' => $this->nonce ?? $this->newNonce(), 'url' => $url];
            $this->nonce = null;
            if ($useJwk) {
                $protected['jwk'] = $this->jwk;
            } else {
                $protected['kid'] = $this->kid;
            }
            $p64 = b64url(json_encode($protected, JSON_UNESCAPED_SLASHES));
            $pl64 = $payload === null ? '' : b64url($payload === [] ? '{}' : json_encode($payload, JSON_UNESCAPED_SLASHES));
            if (!openssl_sign($p64 . '.' . $pl64, $sig, $this->key, OPENSSL_ALGO_SHA256)) {
                throw new CertError('Kunne ikke signere ACME-forespørgslen');
            }
            [$st, $h, $body] = cert_http('POST', $url, json_encode(['protected' => $p64, 'payload' => $pl64, 'signature' => b64url($sig)]),
                ['Content-Type: application/jose+json', 'Accept: ' . $accept]);
            $this->nonce = $h['replay-nonce'] ?? null;
            $json = json_decode($body, true);
            $json = is_array($json) ? $json : null;
            if ($st === 400 && ($json['type'] ?? '') === 'urn:ietf:params:acme:error:badNonce' && $try < 5) {
                continue;   // gammel nonce – prøv igen med den nye
            }
            if ($st >= 400) {
                throw new CertError('ACME-fejl (HTTP ' . $st . '): ' . ($json['detail'] ?? trim($body)));
            }
            return [$st, $h, $body, $json];
        }
    }

    /** Vent, til objektet ikke længere er "pending"/"processing" */
    private function poll(string $url, array $done, int $maxSeconds = 120): array
    {
        $until = time() + $maxSeconds;
        while (true) {
            [, $h, , $j] = $this->post($url, null);
            if (in_array($j['status'] ?? '', $done, true) || time() > $until) {
                return $j ?? [];
            }
            $wait = max(1, min(10, (int)($h['retry-after'] ?? 2)));
            sleep($wait);
        }
    }

    /**
     * Hent et certifikat til $host. $setTxt/$clearTxt opretter og sletter TXT-posten.
     * @return array{0:string,1:string} [certifikatkæde (PEM), privat nøgle (PEM)]
     */
    public function issue(string $host, callable $setTxt, callable $clearTxt, int $propagation): array
    {
        [$st, $h, , $order] = $this->post($this->dir['newOrder'], ['identifiers' => [['type' => 'dns', 'value' => $host]]]);
        $orderUrl = $h['location'] ?? '';
        if ($st !== 201 || !$orderUrl || !$order) {
            throw new CertError('ACME-serveren oprettede ingen ordre');
        }
        $pending = [];
        foreach ($order['authorizations'] as $authUrl) {
            [, , , $auth] = $this->post($authUrl, null);
            if (($auth['status'] ?? '') === 'valid') {
                continue;   // allerede valideret for nylig
            }
            $ch = null;
            foreach ($auth['challenges'] ?? [] as $c) {
                if ($c['type'] === 'dns-01') {
                    $ch = $c;
                }
            }
            if (!$ch) {
                throw new CertError('ACME-serveren tilbød ingen dns-01-validering');
            }
            $name = '_acme-challenge.' . $auth['identifier']['value'];
            $value = b64url(hash('sha256', $ch['token'] . '.' . $this->thumbprint(), true));
            $pending[] = ['auth' => $authUrl, 'challenge' => $ch['url'], 'domain' => $auth['identifier']['value'], 'name' => $name, 'value' => $value];
        }
        $set = [];
        try {
            foreach ($pending as $p) {
                $setTxt($p['domain'], $p['name'], $p['value']);
                $set[] = $p;
                ($this->log)("TXT-post oprettet: {$p['name']}");
            }
            if ($pending && $propagation > 0) {
                ($this->log)("Venter $propagation sekunder på DNS …");
                sleep($propagation);
            }
            foreach ($pending as $p) {
                $this->post($p['challenge'], []);
                $auth = $this->poll($p['auth'], ['valid', 'invalid']);
                if (($auth['status'] ?? '') !== 'valid') {
                    $err = '';
                    foreach ($auth['challenges'] ?? [] as $c) {
                        $err .= $c['error']['detail'] ?? '';
                    }
                    throw new CertError('Valideringen af ' . $p['domain'] . ' fejlede: ' . ($err ?: ($auth['status'] ?? 'ukendt')));
                }
            }
        } finally {
            foreach ($set as $p) {
                try {
                    $clearTxt($p['domain'], $p['name'], $p['value']);
                } catch (Throwable $e) {
                    ($this->log)('Kunne ikke slette TXT-posten ' . $p['name'] . ': ' . $e->getMessage());
                }
            }
        }

        [$csr, $keyPem] = cert_make_csr($host);
        [, , , $order] = $this->post($order['finalize'], ['csr' => $csr]);
        if (($order['status'] ?? '') !== 'valid') {
            $order = $this->poll($orderUrl, ['valid', 'invalid']);
        }
        if (($order['status'] ?? '') !== 'valid' || empty($order['certificate'])) {
            throw new CertError('Ordren blev ikke gyldig (' . ($order['status'] ?? 'ukendt') . ')');
        }
        [, , $chain] = $this->post($order['certificate'], null, false, 'application/pem-certificate-chain');
        if (!str_contains($chain, '-----BEGIN CERTIFICATE-----')) {
            throw new CertError('ACME-serveren leverede intet certifikat');
        }
        return [trim($chain) . "\n", $keyPem];
    }
}

/** Ny EC-nøgle (P-256) og CSR med værtsnavnet som CN og subjectAltName. @return array{0:string,1:string} [CSR (base64url DER), nøgle (PEM)] */
function cert_make_csr(string $host): array
{
    $cnf = tempnam(sys_get_temp_dir(), 'kmcsr');
    file_put_contents($cnf, "[req]\ndistinguished_name=dn\nreq_extensions=ext\n[dn]\n[ext]\nsubjectAltName=DNS:$host\n");
    try {
        $opts = ['config' => $cnf, 'digest_alg' => 'sha256', 'req_extensions' => 'ext'];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $csr = openssl_csr_new(['commonName' => $host], $key, $opts);
        if (!$key || !$csr) {
            throw new CertError('Kunne ikke lave nøgle og CSR: ' . openssl_error_string());
        }
        openssl_csr_export($csr, $csrPem);
        openssl_pkey_export($key, $keyPem);
    } finally {
        @unlink($cnf);
    }
    $der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $csrPem));
    return [b64url($der), $keyPem];
}

/* ------------------------------------------------------------------ */
/* Filer og webserver                                                  */
/* ------------------------------------------------------------------ */

function cert_write_file(string $path, string $content, int $mode = 0644): void
{
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new CertError("Kan ikke oprette mappen $dir");
    }
    $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $content) === false) {
        throw new CertError("Kan ikke skrive $path");
    }
    chmod($tmp, $mode);
    rename($tmp, $path);
}

function cert_live_dir(string $host): string
{
    return rtrim(CERT_DIR, '/') . '/live/' . $host;
}

function cert_vhost(string $host): string
{
    $live = cert_live_dir($host);
    return "# Lavet af klatremusen (bin/certs.php) – rettelser overskrives\n"
        . "<VirtualHost *:443>\n"
        . "    ServerName $host\n"
        . "    SSLEngine on\n"
        . "    SSLCertificateFile $live/fullchain.pem\n"
        . "    SSLCertificateKeyFile $live/privkey.pem\n"
        . (CERT_VHOST_INCLUDE !== '' ? '    Include ' . CERT_VHOST_INCLUDE . "\n" : '')
        . "</VirtualHost>\n";
}

/** Gem certifikatet: live/<host>/{fullchain,cert,chain,privkey}.pem (+ Apache-vhost) */
function cert_install(string $host, string $fullchain, string $keyPem): void
{
    preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $fullchain, $m);
    $live = cert_live_dir($host);
    cert_write_file($live . '/privkey.pem', $keyPem, 0600);
    cert_write_file($live . '/cert.pem', ($m[0][0] ?? '') . "\n");
    cert_write_file($live . '/chain.pem', implode("\n", array_slice($m[0], 1)) . "\n");
    cert_write_file($live . '/fullchain.pem', $fullchain);
    if (CERT_VHOST_DIR !== '') {
        cert_write_file(rtrim(CERT_VHOST_DIR, '/') . '/' . $host . '.conf', cert_vhost($host));
    }
}

function cert_uninstall(string $host): void
{
    if (!cert_host_allowed($host)) {
        return;   // aldrig slet uden for CERT_DIR
    }
    $live = cert_live_dir($host);
    foreach (['privkey.pem', 'cert.pem', 'chain.pem', 'fullchain.pem'] as $f) {
        @unlink($live . '/' . $f);
    }
    @rmdir($live);
    if (CERT_VHOST_DIR !== '') {
        @unlink(rtrim(CERT_VHOST_DIR, '/') . '/' . $host . '.conf');
    }
}

/* ------------------------------------------------------------------ */
/* Bestillinger (tabellen certificates)                               */
/* ------------------------------------------------------------------ */

function cert_find(string $host): ?array
{
    $st = control_db()->prepare('SELECT * FROM certificates WHERE hostname = ?');
    $st->execute([$host]);
    return $st->fetch() ?: null;
}

/** Bestil (eller genbestil) et certifikat. Et gyldigt certifikat fornyes kun med $force. */
function cert_request(string $host, ?int $installationId = null, bool $force = false): void
{
    if (!cert_host_allowed($host)) {
        throw new CertError('Certifikater kan kun laves til værtsnavne under ' . main_domain() . '.');
    }
    $db = control_db();
    $c = cert_find($host);
    if (!$c) {
        $db->prepare("INSERT INTO certificates (hostname, installation_id, status, requested_at, updated_at) VALUES (?,?,'pending',?,?)")
            ->execute([$host, $installationId, now(), now()]);
        return;
    }
    if ($c['status'] === 'valid') {
        // Gyldigt certifikat: behold det og dets fornyelsestidspunkt, medmindre der bedes om fornyelse nu
        $db->prepare('UPDATE certificates SET installation_id = COALESCE(?, installation_id), force_renew = GREATEST(force_renew, ?),
                      requested_at = ?, updated_at = ? WHERE id = ?')->execute([$installationId, $force ? 1 : 0, now(), now(), $c['id']]);
        return;
    }
    $db->prepare("UPDATE certificates SET status = 'pending', installation_id = COALESCE(?, installation_id), force_renew = 0, attempts = 0,
                  next_attempt_at = NULL, last_error = NULL, requested_at = ?, updated_at = ? WHERE id = ?")
        ->execute([$installationId, now(), now(), $c['id']]);
}

/** Markér til fjernelse – bin/certs.php sletter filerne og vhost'en */
function cert_release(string $host): void
{
    control_db()->prepare("UPDATE certificates SET status = 'remove', installation_id = NULL, updated_at = ? WHERE hostname = ?")
        ->execute([now(), $host]);
}

function control_setting(string $k): ?string
{
    $st = control_db()->prepare('SELECT v FROM control_settings WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}

function control_setting_set(string $k, string $v): void
{
    control_db()->prepare('INSERT INTO control_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]);
}

function cert_backoff(int $attempts): string
{
    $min = min(24 * 60, 15 * (2 ** max(0, $attempts - 1)));   // 15 min, 30, 60 … højst et døgn
    return date('Y-m-d H:i:s', time() + $min * 60);
}

/**
 * Hent, forny og fjern certifikater. Køres af bin/certs.php (cron). Kun én ad gangen (lås).
 * @return string[] loglinjer
 */
function certs_run(?string $only = null, ?callable $log = null): array
{
    $lines = [];
    $log ??= static function (string $s) use (&$lines): void { $lines[] = $s; };
    if (!certs_enabled()) {
        $log('SSL-certifikater er slået fra (SIMPLY_API_KEY er tom).');
        return $lines;
    }
    if (!is_dir(CERT_DIR) && !@mkdir(CERT_DIR, 0700, true)) {
        throw new CertError('Kan ikke oprette CERT_DIR (' . CERT_DIR . ')');
    }
    if (cert_mode() === 'webhotel') {
        return certs_check_webhotel($only, $log, $lines);
    }
    $lock = fopen(rtrim(CERT_DIR, '/') . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        $log('Et andet certifikatjob kører allerede.');
        return $lines;
    }
    try {
        $db = control_db();
        control_setting_set('certs_last_run', now());
        // Kontrolpanelet skal altid have et certifikat
        if (!cert_find(control_host())) {
            cert_request(control_host());
        }
        $changed = false;
        foreach ($db->query("SELECT * FROM certificates WHERE status = 'remove'")->fetchAll() as $c) {
            if ($only !== null && $c['hostname'] !== $only) {
                continue;
            }
            cert_uninstall($c['hostname']);
            $db->prepare('DELETE FROM certificates WHERE id = ?')->execute([$c['id']]);
            $log("{$c['hostname']}: fjernet");
            $changed = true;
        }
        // next_attempt_at er for et gyldigt certifikat tidspunktet for fornyelse (eller næste forsøg efter en fejl)
        $st = $db->prepare("SELECT * FROM certificates WHERE force_renew = 1
                OR (status IN ('pending','failed','valid') AND (next_attempt_at IS NULL OR next_attempt_at <= ?)) ORDER BY id");
        $st->execute([now()]);
        $due = array_filter($st->fetchAll(), fn($c) => $only === null || $c['hostname'] === $only);
        if ($due) {
            $acme = new AcmeClient(ACME_DIRECTORY, rtrim(CERT_DIR, '/'), $log);
            foreach ($due as $c) {
                $host = $c['hostname'];
                $log("$host: henter certifikat …");
                try {
                    [$chain, $key] = $acme->issue($host, 'simply_add_txt', 'simply_del_txt', (int)CERT_PROPAGATION_SECONDS);
                    $info = openssl_x509_parse($chain);
                    if (!$info) {
                        throw new CertError('Certifikatet kunne ikke læses');
                    }
                    cert_install($host, $chain, $key);
                    $to = (int)$info['validTo_time_t'];
                    $exp = date('Y-m-d H:i:s', $to);
                    // Forny CERT_RENEW_DAYS før udløb – dog tidligst, når en tredjedel af levetiden er tilbage
                    $renew = date('Y-m-d H:i:s', $to - (int)min(CERT_RENEW_DAYS * 86400, ($to - (int)$info['validFrom_time_t']) / 3));
                    $db->prepare("UPDATE certificates SET status = 'valid', expires_at = ?, issued_at = ?, attempts = 0, last_error = NULL,
                                  next_attempt_at = ?, force_renew = 0, updated_at = ? WHERE id = ?")->execute([$exp, now(), $renew, now(), $c['id']]);
                    $log("$host: OK, gyldigt til $exp");
                    $changed = true;
                } catch (Throwable $e) {
                    $n = (int)$c['attempts'] + 1;
                    $db->prepare("UPDATE certificates SET status = ?, attempts = ?, last_error = ?, next_attempt_at = ?, force_renew = 0, updated_at = ? WHERE id = ?")
                        ->execute([$c['status'] === 'valid' ? 'valid' : 'failed', $n, mb_substr($e->getMessage(), 0, 1000), cert_backoff($n), now(), $c['id']]);
                    $log("$host: FEJL: " . $e->getMessage());
                }
            }
        }
        if ($changed && CERT_RELOAD_COMMAND !== '') {
            exec(CERT_RELOAD_COMMAND . ' 2>&1', $out, $code);
            $log('Webserveren genindlæst' . ($code === 0 ? '' : " – FEJL ($code): " . implode(' ', $out)));
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $lines;
}

/* ------------------------------------------------------------------ */
/* Webhotel: tjek af subdomæne og HTTPS                                */
/* ------------------------------------------------------------------ */

/** Hvilket certifikat serverer værtsnavnet? @return array{ok:bool,expires:?string,issuer:string,error:string} */
function cert_tls_check(string $host): array
{
    $ssl = ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true, 'capture_peer_cert' => true, 'SNI_enabled' => true];
    if (ACME_CA_FILE !== '') {
        $ssl['cafile'] = ACME_CA_FILE;
    }
    // OpenSSL-fejlen kommer i en tidligere advarsel end "Unable to connect", så alle samles
    $warnings = [];
    set_error_handler(static function (int $no, string $str) use (&$warnings): bool { $warnings[] = $str; return true; });
    try {
        $c = stream_socket_client('ssl://' . $host . ':' . (int)CERT_CHECK_PORT, $errno, $errstr, 15, STREAM_CLIENT_CONNECT,
            stream_context_create(['ssl' => $ssl]));
    } finally {
        restore_error_handler();
    }
    if (!$c) {
        $msg = implode(' ', $warnings) . ' ' . $errstr;
        $msg = preg_match('/did not match|certificate verify failed|unable to get|self.signed/i', $msg)
            ? 'serveren viser ikke et gyldigt certifikat til ' . $host
            : (preg_match('/getaddrinfo|resolve/i', $msg) ? $host . ' findes ikke i DNS' : 'ingen forbindelse på port ' . (int)CERT_CHECK_PORT);
        return ['ok' => false, 'expires' => null, 'issuer' => '', 'error' => $msg];
    }
    $cert = stream_context_get_params($c)['options']['ssl']['peer_certificate'] ?? null;
    fclose($c);
    $info = $cert ? openssl_x509_parse($cert) : false;
    if (!$info) {
        return ['ok' => false, 'expires' => null, 'issuer' => '', 'error' => 'certifikatet kunne ikke læses'];
    }
    return ['ok' => true, 'expires' => date('Y-m-d H:i:s', (int)$info['validTo_time_t']),
            'issuer' => (string)($info['issuer']['O'] ?? $info['issuer']['CN'] ?? ''), 'error' => ''];
}

/** Tjek ét værtsnavn. @return array{0:string,1:?string,2:?string} [status, udløb, problem] */
function webhotel_check_host(string $host, ?array $subs, string $apiError = ''): array
{
    $label = substr($host, 0, -strlen('.' . main_domain()));
    if ($subs !== null) {
        if (!isset($subs[$host])) {
            return ['pending', null, "Subdomænet \"$label\" er ikke oprettet hos Simply."];
        }
        $want = rtrim(WEBHOTEL_FOLDER, '/');
        if ($want !== '' && rtrim($subs[$host], '/') !== $want) {
            return ['pending', null, "Subdomænet peger på mappen {$subs[$host]}, men skal pege på $want. Mappen kan ikke ændres – slet subdomænet hos Simply og opret det igen."];
        }
    }
    $t = cert_tls_check($host);
    if (!$t['ok']) {
        return ['pending', null, 'HTTPS virker ikke endnu: ' . $t['error'] . '.' . ($apiError !== '' ? ' (Simply-API: ' . $apiError . ')' : '')];
    }
    if ($t['expires'] < date('Y-m-d H:i:s', time() + 14 * 86400)) {
        return ['valid', $t['expires'], 'Certifikatet udløber snart. Tjek Let\'s Encrypt under HTTPS-beskyttelse hos Simply.'];
    }
    return ['valid', $t['expires'], null];
}

function certs_check_webhotel(?string $only, callable $log, array &$lines): array
{
    $dir = __DIR__ . '/../data';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $lock = fopen($dir . '/certs.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        $log('Et andet certifikatjob kører allerede.');
        return $lines;
    }
    try {
        $db = control_db();
        control_setting_set('certs_last_run', now());
        if (!cert_find(control_host())) {
            cert_request(control_host());
        }
        foreach ($db->query("SELECT * FROM certificates WHERE status = 'remove'")->fetchAll() as $c) {
            if ($only === null || $c['hostname'] === $only) {
                $db->prepare('DELETE FROM certificates WHERE id = ?')->execute([$c['id']]);
                $log("{$c['hostname']}: fjernet fra listen – husk at slette subdomænet hos Simply");
            }
        }
        $st = $db->prepare('SELECT * FROM certificates WHERE force_renew = 1 OR next_attempt_at IS NULL OR next_attempt_at <= ? ORDER BY id');
        $st->execute([now()]);
        $due = array_filter($st->fetchAll(), fn($c) => $only === null || $c['hostname'] === $only);
        if (!$due) {
            return $lines;
        }
        $subs = null;
        $apiError = '';
        try {
            $subs = simply_subdomains(main_domain());
        } catch (Throwable $e) {
            $apiError = $e->getMessage();
            $log('Simply-API: ' . $apiError);
        }
        foreach ($due as $c) {
            [$status, $exp, $problem] = webhotel_check_host($c['hostname'], $subs, $apiError);
            // Klar: tjek igen om 6 timer. Mangler opsætning: om 5 minutter.
            $next = date('Y-m-d H:i:s', time() + ($status === 'valid' ? 6 * 3600 : 300));
            $db->prepare('UPDATE certificates SET status = ?, expires_at = ?, last_error = ?, next_attempt_at = ?, force_renew = 0, attempts = 0, updated_at = ? WHERE id = ?')
                ->execute([$status, $exp, $problem, $next, now(), $c['id']]);
            $log($c['hostname'] . ': ' . ($status === 'valid' ? 'HTTPS OK, certifikatet gælder til ' . $exp : 'mangler opsætning') . ($problem ? " – $problem" : ''));
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $lines;
}

/** Til kontrolpanelet */
function cert_public(?array $c): ?array
{
    if (!$c) {
        return null;
    }
    return ['hostname' => $c['hostname'], 'status' => $c['status'], 'expires_at' => $c['expires_at'], 'issued_at' => $c['issued_at'],
            'last_error' => $c['last_error'], 'attempts' => (int)$c['attempts'], 'next_attempt_at' => $c['next_attempt_at'],
            'installation_id' => $c['installation_id'] === null ? null : (int)$c['installation_id'], 'force_renew' => (bool)$c['force_renew']];
}
