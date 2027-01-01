<?php
declare(strict_types=1);

/*
 * Tilmeldingslink: en administrator laver ét link, der kan deles i en fælles besked. Alle med linket
 * kan skrive navn og e-mail. Det giver ingen adgang i sig selv: en administrator godkender og vælger
 * niveauer, og så sendes en almindelig invitation (rolle: bruger). Dermed bekræftes e-mailen også.
 *
 * Der er højst ét aktivt link. Det gemmes læsbart, så administratoren kan kopiere det igen.
 */

const SIGNUP_DAYS = [7, 30, 90];          // 0 = udløber ikke
const SIGNUP_MAX_PENDING = 300;
const SIGNUP_MAX_PER_IP = 40;             // pr. kvarter; rummeligt, da mange kan sidde på klubbens wifi

/** Det seneste link, også hvis det er udløbet; null = intet */
function signup_link(): ?array
{
    return db()->query('SELECT * FROM signup_links ORDER BY id DESC LIMIT 1')->fetch() ?: null;
}

function signup_link_active(?array $l): bool
{
    return $l !== null && ($l['expires_at'] === null || $l['expires_at'] > now());
}

/** Findes linket, og virker det stadig? */
function signup_token_valid(string $raw): bool
{
    $l = signup_link();
    return signup_link_active($l) && hash_equals($l['token'], $raw);
}

/** Til brugersiden */
function signup_link_public(): ?array
{
    $l = signup_link();
    return $l === null ? null : [
        'url' => app_url() . '/signup?token=' . $l['token'], 'created_at' => $l['created_at'],
        'expires_at' => $l['expires_at'], 'expired' => !signup_link_active($l),
    ];
}

/** Lav et nyt link. Det gamle holder op med at virke; ventende tilmeldinger bevares. */
function signup_link_create(int $days, int $by): void
{
    $db = db();
    $db->beginTransaction();
    try {
        $db->exec('DELETE FROM signup_links');
        $db->prepare('INSERT INTO signup_links (token, created_by, created_at, expires_at) VALUES (?,?,?,?)')
           ->execute([bin2hex(random_bytes(16)), $by, now(), $days > 0 ? date('Y-m-d H:i:s', strtotime('+' . $days . ' days')) : null]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

function signup_pending_count(): int
{
    return (int)db()->query('SELECT COUNT(*) FROM signup_requests')->fetchColumn();
}

/**
 * Gem en tilmelding. Har e-mailen allerede en konto eller en ventende tilmelding, sker der ingenting –
 * og siden svarer det samme, så linket ikke kan bruges til at se, hvem der er bruger.
 */
function signup_request_add(string $name, string $email): void
{
    $db = db();
    $st = $db->prepare('SELECT 1 FROM users WHERE email = ?');
    $st->execute([$email]);
    if ($st->fetchColumn()) {
        return;
    }
    $last = $db->query('SELECT MAX(created_at) FROM signup_requests')->fetchColumn();
    $st = $db->prepare('INSERT IGNORE INTO signup_requests (email, name, created_at) VALUES (?,?,?)');
    $st->execute([$email, $name, now()]);
    // En fælles besked kan give mange tilmeldinger på én gang: kun mail ved den første i en bølge
    if ($st->rowCount() === 1 && (!$last || $last < date('Y-m-d H:i:s', strtotime('-24 hours')))) {
        foreach ($db->query("SELECT * FROM users WHERE role = 'admin'")->fetchAll() as $a) {
            send_mail($a['email'], 'Nye tilmeldinger til ' . club_name(),
                "Hej {$a['name']}\n\n$name ($email) har tilmeldt sig via tilmeldingslinket og venter på godkendelse.\n\n"
                . "Godkend og vælg niveau her:\n" . app_url() . "/users\n\n"
                . "Kommer der flere lige efter, får du ikke en mail for hver.\n");
        }
    }
}
