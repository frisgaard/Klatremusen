<?php
declare(strict_types=1);

/*
 * Afsendelse af mails. Med SMTP_HOST sat sendes via SMTP med login (fx webhotellets
 * mailserver), ellers med PHP's mail(). Ingen eksterne biblioteker.
 *
 *   SMTP_HOST   'smtp.example.dk'      tom = brug mail()
 *   SMTP_PORT   587                    587 = STARTTLS, 465 = SSL fra start
 *   SMTP_SECURE 'tls'                  'tls' (STARTTLS), 'ssl' eller 'none'
 *   SMTP_USER   'noreply@example.dk'   tom = intet login
 *   SMTP_PASS   '…'
 */

/** Seneste fejl fra mail-afsendelsen (til fejlsøgning, fx bin/control.php mail-test) */
function mail_last_error(?string $set = null): string
{
    static $err = '';
    if ($set !== null) {
        $err = $set;
    }
    return $err;
}

/** Selve e-mailadressen i fx 'klatremusen <noreply@example.dk>' */
function mail_address(string $from): string
{
    if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $from, $m)) {
        return $m[1];
    }
    return trim($from);
}

/** From-headeren med navnet kodet korrekt, hvis det indeholder æøå */
function mail_from_header(string $from): string
{
    $addr = mail_address($from);
    $name = trim(preg_replace('/<[^>]*>/', '', $from), " \t\"");
    if ($name === '' || $name === $addr) {
        return $addr;
    }
    $name = preg_match('/[^\x20-\x7e]/', $name)
        ? mb_encode_mimeheader($name, 'UTF-8', 'B')
        : '"' . addcslashes($name, '"\\') . '"';
    return $name . ' <' . $addr . '>';
}

function mail_send(string $to, string $subject, string $body): bool
{
    mail_last_error('');
    $from = mail_address(MAIL_FROM);
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
        mail_last_error('MAIL_FROM er ikke en gyldig e-mailadresse');
        error_log('[klatremusen] mail: ' . mail_last_error());
        return false;
    }
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    $subjectH = mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n");
    $domain = substr($from, strpos($from, '@') + 1);
    $headers = [
        'Date: ' . date(DATE_RFC2822),
        'From: ' . mail_from_header(MAIL_FROM),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: quoted-printable',
        'Auto-Submitted: auto-generated',
    ];
    $qp = quoted_printable_encode(str_replace("\n", "\r\n", $body));

    if (SMTP_HOST === '') {
        // mail() sætter selv To og Subject. -f giver den rigtige afsenderadresse (Return-Path).
        $ok = @mail($to, $subjectH, $qp, implode("\r\n", $headers), '-f' . $from);
        if (!$ok) {
            mail_last_error('mail() fejlede – kræver webhotellet SMTP-login, så sæt SMTP_HOST, SMTP_USER og SMTP_PASS');
            error_log('[klatremusen] mail til ' . $to . ': ' . mail_last_error());
        }
        return $ok;
    }

    $data = 'To: ' . $to . "\r\n" . 'Subject: ' . $subjectH . "\r\n" . implode("\r\n", $headers) . "\r\n\r\n" . $qp;
    try {
        smtp_send($from, $to, $data);
        return true;
    } catch (Throwable $e) {
        mail_last_error($e->getMessage());
        error_log('[klatremusen] SMTP-mail til ' . $to . ' fejlede: ' . $e->getMessage());
        smtp_close(true);
        return false;
    }
}

/* -------------------------------------------------------------------- SMTP */

/** Forbindelsen genbruges, så mange mails i samme forespørgsel ikke giver mange logins */
function &smtp_conn()
{
    static $c = null;
    return $c;
}

function smtp_close(bool $broken = false): void
{
    $c = &smtp_conn();
    if (is_resource($c)) {
        if (!$broken) {
            @fwrite($c, "QUIT\r\n");
        }
        @fclose($c);
    }
    $c = null;
}

/** Læs et (evt. flerlinjet) svar og tjek koden */
function smtp_read($c, array $expect, string $what): string
{
    $resp = '';
    while (($line = fgets($c, 1024)) !== false) {
        $resp .= $line;
        if (strlen($line) < 4 || $line[3] !== '-') {
            break;
        }
    }
    if ($resp === '') {
        $meta = stream_get_meta_data($c);
        throw new RuntimeException($what . ': ' . (!empty($meta['timed_out']) ? 'serveren svarede ikke (timeout)' : 'forbindelsen blev lukket'));
    }
    if (!in_array((int)substr($resp, 0, 3), $expect, true)) {
        throw new RuntimeException($what . ': ' . trim(preg_replace('/\s+/', ' ', $resp)));
    }
    return $resp;
}

function smtp_cmd($c, string $cmd, array $expect, string $what): string
{
    if (@fwrite($c, $cmd . "\r\n") === false) {
        throw new RuntimeException($what . ': kunne ikke skrive til serveren');
    }
    return smtp_read($c, $expect, $what);
}

function smtp_ehlo_name(): string
{
    $h = (string)($_SERVER['SERVER_NAME'] ?? '') ?: (defined('MAIN_DOMAIN') ? MAIN_DOMAIN : '') ?: (gethostname() ?: 'localhost');
    return preg_replace('/[^A-Za-z0-9.\-]/', '', $h) ?: 'localhost';
}

function smtp_connect()
{
    $secure = strtolower(SMTP_SECURE);
    if (!in_array($secure, ['tls', 'ssl', 'none'], true)) {
        throw new RuntimeException("SMTP_SECURE skal være 'tls', 'ssl' eller 'none'");
    }
    if ($secure === 'none' && SMTP_USER !== '' && !in_array(SMTP_HOST, ['localhost', '127.0.0.1', '::1'], true)) {
        throw new RuntimeException('afviser at sende adgangskoden ukrypteret – brug SMTP_SECURE \'tls\' (port 587) eller \'ssl\' (port 465)');
    }
    $ctx = stream_context_create(['ssl' => [
        'verify_peer' => SMTP_VERIFY_PEER, 'verify_peer_name' => SMTP_VERIFY_PEER, 'allow_self_signed' => !SMTP_VERIFY_PEER,
        'peer_name' => SMTP_HOST,
    ]]);
    $target = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . SMTP_HOST . ':' . (int)SMTP_PORT;
    $c = @stream_socket_client($target, $errno, $errstr, SMTP_TIMEOUT, STREAM_CLIENT_CONNECT, $ctx);
    if (!$c) {
        throw new RuntimeException('kunne ikke forbinde til ' . SMTP_HOST . ':' . SMTP_PORT . " ($errstr)");
    }
    stream_set_timeout($c, SMTP_TIMEOUT);
    smtp_read($c, [220], 'Hilsen fra serveren');
    $ehlo = smtp_cmd($c, 'EHLO ' . smtp_ehlo_name(), [250], 'EHLO');
    if ($secure === 'tls') {
        if (stripos($ehlo, 'STARTTLS') === false) {
            throw new RuntimeException('serveren tilbyder ikke STARTTLS – prøv SMTP_SECURE = \'ssl\' med port 465');
        }
        smtp_cmd($c, 'STARTTLS', [220], 'STARTTLS');
        $method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
            $method |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        }
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
            $method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        }
        if (!@stream_socket_enable_crypto($c, true, $method)) {
            throw new RuntimeException('TLS-forbindelsen kunne ikke oprettes (certifikat?)');
        }
        $ehlo = smtp_cmd($c, 'EHLO ' . smtp_ehlo_name(), [250], 'EHLO efter STARTTLS');
    }
    if (SMTP_USER !== '') {
        if (preg_match('/^250[ -]AUTH[ =](.*)$/mi', $ehlo, $m) && stripos($m[1], 'PLAIN') !== false) {
            smtp_cmd($c, 'AUTH PLAIN ' . base64_encode("\0" . SMTP_USER . "\0" . SMTP_PASS), [235], 'Login (AUTH PLAIN)');
        } else {
            smtp_cmd($c, 'AUTH LOGIN', [334], 'Login (AUTH LOGIN)');
            smtp_cmd($c, base64_encode(SMTP_USER), [334], 'Login (brugernavn)');
            smtp_cmd($c, base64_encode(SMTP_PASS), [235], 'Login (adgangskode)');
        }
    }
    return $c;
}

function smtp_send(string $from, string $to, string $data): void
{
    $c = &smtp_conn();
    if (is_resource($c)) {
        // Genbrug forbindelsen, hvis den stadig lever
        try {
            smtp_cmd($c, 'RSET', [250], 'RSET');
        } catch (Throwable $e) {
            smtp_close(true);
        }
    }
    if (!is_resource($c)) {
        $c = smtp_connect();
        static $registered = false;
        if (!$registered) {
            register_shutdown_function('smtp_close');
            $registered = true;
        }
    }
    smtp_cmd($c, 'MAIL FROM:<' . $from . '>', [250], 'Afsender (MAIL FROM)');
    smtp_cmd($c, 'RCPT TO:<' . $to . '>', [250, 251], 'Modtager (RCPT TO)');
    smtp_cmd($c, 'DATA', [354], 'DATA');
    // Linjer der starter med punktum, fordobles (RFC 5321 4.5.2)
    $data = preg_replace('/^\./m', '..', $data);
    smtp_cmd($c, $data . "\r\n.", [250], 'Mailen blev afvist');
}
