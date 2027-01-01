<?php
declare(strict_types=1);

/*
 * Support: en global administrator får adgang til en klub.
 *
 *  1. I kontrolpanelet laver den globale administrator et engangslink til klubben (med en
 *     begrundelse). Linket udløber efter SUPPORT_LINK_MINUTES minutter.
 *  2. Linket åbnes på klubbens subdomæne og skal bekræftes med den globale administrators
 *     passkey. Først da bruges linket op, og der startes en support-session med LÆSEADGANG.
 *     Klubbens administratorer får besked på mail.
 *  3. Skriveadgang kræver, at en af klubbens administratorer godkender det via et engangslink
 *     i en mail. Indtil da afvises alt, der ændrer noget.
 *  4. Sessionen slutter efter SUPPORT_SESSION_MINUTES minutter, når support afslutter den, eller
 *     når klubbens administrator afbryder den. Alle handlinger logges.
 */

/** Handlinger der kun læser (tilladt med læseadgang) */
const SUPPORT_READ_ACTIONS = ['get_poll', 'levels_list', 'categories_list', 'schedules_list', 'single_list', 'check_conflicts', 'users_list'];

/** Personlige handlinger, som support aldrig kan udføre (support er ikke et medlem af klubben) */
const SUPPORT_NEVER_ACTIONS = ['save_vote', 'assign_cancel', 'cancel_takeover', 'add_comment', 'account_get', 'account_update',
    'account_password', 'key_register_options', 'key_register', 'key_delete', 'codes_regenerate',
    'mfa_options', 'mfa_verify_key', 'mfa_verify_code'];

function support_grant(int $id): ?array
{
    $st = control_db()->prepare('SELECT g.*, a.name AS admin_name, a.email AS admin_email FROM support_grants g
                                 JOIN global_admins a ON a.id = g.admin_id WHERE g.id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function support_grant_by_token(string $raw, string $column = 'token_hash'): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $raw) || !in_array($column, ['token_hash', 'write_token_hash'], true)) {
        return null;
    }
    $st = control_db()->prepare("SELECT id FROM support_grants WHERE $column = ?");
    $st->execute([hash('sha256', $raw)]);
    $id = $st->fetchColumn();
    return $id ? support_grant((int)$id) : null;
}

function support_grant_active(array $g): bool
{
    return $g['used_at'] !== null && $g['ended_at'] === null && $g['session_expires_at'] > now();
}

/** Den aktive support-session i denne klub, eller null (en udløbet/afbrudt session ryddes) */
function support_session(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $cache = null;
    $id = (int)($_SESSION['support']['grant'] ?? 0);
    $inst = current_installation();
    if ($id <= 0 || !$inst) {
        return null;
    }
    $g = support_grant($id);
    if (!$g || (int)$g['installation_id'] !== (int)$inst['id'] || !support_grant_active($g)) {
        unset($_SESSION['support']);
        return null;
    }
    return $cache = $g;
}

/** Support optræder som en administrator uden bruger-id i klubben */
function support_user(array $g): array
{
    return [
        'id' => null, 'email' => $g['admin_email'], 'name' => 'Support: ' . $g['admin_name'], 'role' => 'admin',
        'session_version' => 0, 'trainee_mode' => null, 'trainee_courses' => null, 'trainee_until' => null,
        'trainee_since' => null, 'support' => true, 'support_write' => (int)$g['write_approved'] === 1,
    ];
}

function is_support(?array $u): bool
{
    return $u !== null && !empty($u['support']);
}

function support_log(int $grantId, string $action, string $detail = ''): void
{
    control_db()->prepare('INSERT INTO support_log (grant_id, at, action, detail) VALUES (?,?,?,?)')
        ->execute([$grantId, now(), mb_substr($action, 0, 60), mb_substr($detail, 0, 500)]);
}

/** Kan support udføre API-handlingen? Kaster en fejl, hvis ikke. */
function support_check_action(array $user, string $action): void
{
    $g = support_session();
    if (!$g) {
        throw new ApiError('Support-sessionen er udløbet.', 401);
    }
    if (in_array($action, SUPPORT_NEVER_ACTIONS, true)) {
        throw new ApiError('Det kan ikke gøres i en support-session.', 403);
    }
    $read = in_array($action, SUPPORT_READ_ACTIONS, true);
    if (!$read && (int)$g['write_approved'] !== 1) {
        throw new ApiError('Support har kun læseadgang. Skriveadgang skal godkendes af klubbens administrator (se Support i toppen).', 403);
    }
    if (!$read) {
        support_log((int)$g['id'], $action);
    }
}

function tenant_admins(): array
{
    return db()->query("SELECT * FROM users WHERE role = 'admin' ORDER BY name")->fetchAll();
}

function support_mail_admins(string $subject, string $body): int
{
    $n = 0;
    foreach (tenant_admins() as $a) {
        if (send_mail($a['email'], $subject, "Hej {$a['name']}\n\n" . $body)) {
            $n++;
        }
    }
    return $n;
}

function support_end(array $g, string $by): void
{
    control_db()->prepare('UPDATE support_grants SET ended_at = ?, ended_by = ? WHERE id = ? AND ended_at IS NULL')
        ->execute([now(), $by, $g['id']]);
    support_log((int)$g['id'], 'end', $by);
}
