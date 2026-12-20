<?php
declare(strict_types=1);

/*
 * FIDO2 / WebAuthn via lbuchs/WebAuthn (MIT, ligger i lib/vendor/webauthn).
 * Sikkerhedsnøgler bruges som andet login-trin for administratorer og koordinatorer.
 */

require_once __DIR__ . '/vendor/webauthn/webauthn.php';

use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthn;

/** Den origin browseren bruger (klubbens eget domæne bag en proxy, ellers værtsnavnet) */
function wa_origin(): string
{
    return request_origin();
}

function wa_rp_id(): string
{
    return (string)parse_url(request_origin(), PHP_URL_HOST);
}

/**
 * Klubbens brugere bruger klubbens eget værtsnavn som relying party, så deres nøgler kun virker
 * i deres egen klub. Globale administratorer bruger hoveddomænet (se lib/control_auth.php).
 */
function wa(?string $rpId = null): WebAuthn
{
    // Alle attesteringsformater accepteres; vi beder dog om 'none' (ingen attestering),
    // så brugeren ikke får en ekstra privatlivs-advarsel.
    return new WebAuthn(APP_NAME, $rpId ?? wa_rp_id(), null, true);
}

function b64url_encode(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function b64url_decode(string $s): string
{
    $bin = base64_decode(strtr($s, '-_', '+/'), true);
    if ($bin === false) {
        throw new ApiError('Ugyldige data fra sikkerhedsnøglen', 400);
    }
    return $bin;
}

function wa_store_challenge(string $purpose, ByteBuffer $challenge): void
{
    $_SESSION['wa'] = ['purpose' => $purpose, 'challenge' => $challenge->getBinaryString(), 'at' => time()];
}

function wa_take_challenge(string $purpose): string
{
    $c = $_SESSION['wa'] ?? null;
    unset($_SESSION['wa']); // en udfordring kan kun bruges én gang
    if (!$c || $c['purpose'] !== $purpose || time() - $c['at'] > 300) {
        throw new ApiError('Forespørgslen er udløbet. Prøv igen.', 400);
    }
    return $c['challenge'];
}

/** Ekstra stram kontrol af origin (biblioteket matcher kun på domæne-suffiks) */
function wa_check_client_data(string $clientDataJSON): void
{
    $cd = json_decode($clientDataJSON, true);
    if (!is_array($cd) || ($cd['origin'] ?? '') !== wa_origin()) {
        throw new ApiError('Sikkerhedsnøglen blev brugt fra en forkert adresse (' . wa_origin() . ' forventet).', 400);
    }
}

function wa_user_credentials(int $userId): array
{
    $st = db()->prepare('SELECT * FROM webauthn_credentials WHERE user_id = ? ORDER BY id');
    $st->execute([$userId]);
    return $st->fetchAll();
}

function wa_create_args(array $user): object
{
    $exclude = array_map(fn($c) => b64url_decode($c['credential_id']), wa_user_credentials((int)$user['id']));
    $w = wa();
    $args = $w->getCreateArgs(
        hash('sha256', 'klatremusen-user-' . $user['id'], true),
        $user['email'],
        $user['name'],
        120,
        false,       // resident key ikke nødvendig – nøglen er andet trin efter adgangskoden
        'preferred',
        null,        // både USB/NFC-nøgler og indbyggede (Touch ID, Windows Hello, passkeys)
        $exclude
    );
    $args->publicKey->attestation = 'none';
    wa_store_challenge('create', $w->getChallenge());
    return $args;
}

function wa_finish_create(array $user, array $in, string $name): void
{
    $challenge = wa_take_challenge('create');
    $clientDataJSON = b64url_decode((string)($in['clientDataJSON'] ?? ''));
    $attestation = b64url_decode((string)($in['attestationObject'] ?? ''));
    wa_check_client_data($clientDataJSON);
    try {
        $data = wa()->processCreate($clientDataJSON, $attestation, $challenge, false, true, false);
    } catch (Throwable $e) {
        error_log('[klatremusen] webauthn create: ' . $e->getMessage());
        throw new ApiError('Sikkerhedsnøglen kunne ikke registreres: ' . $e->getMessage(), 400);
    }
    $credId = b64url_encode($data->credentialId);
    $st = db()->prepare('SELECT 1 FROM webauthn_credentials WHERE credential_id = ?');
    $st->execute([$credId]);
    if ($st->fetchColumn()) {
        throw new ApiError('Denne sikkerhedsnøgle er allerede registreret.', 409);
    }
    db()->prepare('INSERT INTO webauthn_credentials (user_id, credential_id, public_key, sign_count, name, created_at)
                   VALUES (?,?,?,?,?,?)')
        ->execute([$user['id'], $credId, $data->credentialPublicKey, (int)$data->signatureCounter, $name, now()]);
}

function wa_get_args(array $user): object
{
    $ids = array_map(fn($c) => b64url_decode($c['credential_id']), wa_user_credentials((int)$user['id']));
    if (!$ids) {
        throw new ApiError('Der er ingen sikkerhedsnøgler registreret.', 400);
    }
    $w = wa();
    $args = $w->getGetArgs($ids, 120, true, true, true, true, true, 'preferred');
    wa_store_challenge('get', $w->getChallenge());
    return $args;
}

function wa_finish_get(array $user, array $in): void
{
    $challenge = wa_take_challenge('get');
    $credId = (string)($in['id'] ?? '');
    $st = db()->prepare('SELECT * FROM webauthn_credentials WHERE credential_id = ? AND user_id = ?');
    $st->execute([$credId, $user['id']]);
    $cred = $st->fetch();
    if (!$cred) {
        throw new ApiError('Sikkerhedsnøglen er ikke registreret til din konto.', 403);
    }
    $clientDataJSON = b64url_decode((string)($in['clientDataJSON'] ?? ''));
    wa_check_client_data($clientDataJSON);
    $w = wa();
    try {
        $w->processGet(
            $clientDataJSON,
            b64url_decode((string)($in['authenticatorData'] ?? '')),
            b64url_decode((string)($in['signature'] ?? '')),
            $cred['public_key'],
            $challenge,
            (int)$cred['sign_count'],
            false,
            true
        );
    } catch (Throwable $e) {
        error_log('[klatremusen] webauthn get: ' . $e->getMessage());
        throw new ApiError('Sikkerhedsnøglen kunne ikke bekræftes.', 403);
    }
    db()->prepare('UPDATE webauthn_credentials SET sign_count = ?, last_used_at = ? WHERE id = ?')
        ->execute([(int)($w->getSignatureCounter() ?? $cred['sign_count']), now(), $cred['id']]);
}
