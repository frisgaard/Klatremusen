<?php
/**
 * Færdigmelding af afstemninger og vagtplaner.
 *
 * Nye afstemninger er kladder, som kun administratorer og koordinatorer kan se. Når en
 * afstemning – eller en hel vagtplan – meldes færdig, bliver den synlig, og alle brugere med de
 * krævede instruktørniveauer får én samlet mail om de afstemninger, der er klar til dem.
 */
declare(strict_types=1);

/** Dato(er) for en afstemning til mails, fx "tirsdag 6. april 2027, 17:00–21:00 – K1" */
function poll_dates_text(array $poll, int $max = 8): array
{
    $opts = fetch_options($poll);
    $lines = array_map(fn($o) => option_label($o, $poll['type']), array_slice($opts, 0, $max));
    if (count($opts) > $max) {
        $lines[] = '… og ' . (count($opts) - $max) . ' mere';
    }
    return $lines;
}

/**
 * Meld afstemningerne færdige og send mail til de brugere, der kan se dem.
 * Returnerer [antal færdigmeldt, antal brugere der fik mail].
 */
function publish_polls(array $pollIds, array $by, ?array $schedule = null): array
{
    $db = db();
    $published = [];
    $st = $db->prepare('UPDATE polls SET published_at = ?, published_by = ?, updated_at = ? WHERE id = ? AND published_at IS NULL');
    foreach ($pollIds as $id) {
        $st->execute([now(), $by['id'], now(), $id]);
        if ($st->rowCount() && ($p = find_poll($id))) {
            $published[] = $p;
        }
    }
    if ($schedule) {
        $db->prepare('UPDATE schedules SET published_at = COALESCE(published_at, ?), published_by = COALESCE(published_by, ?) WHERE id = ?')
           ->execute([now(), $by['id'], $schedule['id']]);
    }
    // Kun åbne afstemninger, der stadig kan svares på, nævnes i mailen
    $open = array_values(array_filter($published, fn($p) => !$p['closed'] && !deadline_passed($p)));
    usort($open, fn($a, $b) => strcmp((string)(fetch_options($a)[0]['date'] ?? ''), (string)(fetch_options($b)[0]['date'] ?? ''))
        ?: compare_titles($a['title'], $b['title']));
    $mailed = 0;
    if ($open) {
        foreach ($db->query('SELECT * FROM users ORDER BY name')->fetchAll() as $u) {
            if ((int)$u['id'] === (int)$by['id']) {
                continue;
            }
            $mine = array_values(array_filter($open, fn($p) => can_view_poll($p, $u)));
            if (!$mine) {
                continue;
            }
            send_mail($u['email'], publish_subject($mine, $schedule), publish_body($u, $mine, $schedule, $by));
            $mailed++;
        }
    }
    return [count($published), $mailed];
}

function find_schedule_row(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM schedules WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Mail når en vagtplan meldes færdig: prioritér kurserne (1 = primær) inden vagtplanens svarfrist */
function schedule_publish_body(array $u, array $polls, array $s): string
{
    $n = count($polls);
    [$d, $t] = array_pad(explode('T', (string)$s['deadline']), 2, '');
    $frist = option_label(['date' => $d, 'start_time' => null, 'category_id' => null], 'date') . ($t !== '' ? " kl. $t" : '');
    $body = "Hej {$u['name']}\n\nVagtplanen {$s['name']} er meldt færdig, og " . ($n === 1 ? 'der er et kursus' : "der er $n kurser")
        . " du kan tage:\n";
    foreach ($polls as $p) {
        $cat = category_label($p['category_id'] ?? null);
        $body .= "\n• {$p['title']}" . ($cat !== '' && !str_contains($p['title'], $cat) ? " ($cat)" : '') . "\n";
        foreach (poll_dates_text($p) as $line) {
            $body .= "  $line\n";
        }
    }
    return $body . "\nPrioritér de kurser, du kan tage – 1 er dit førstevalg (primær), 2 dit næste osv.:\n"
        . app_url() . '/prioritize?schedule=' . (int)$s['id'] . "\n\nSvarfrist: $frist\n"
        . "Vagterne fordeles efter prioritet, så flest muligt får deres førstevalg. Som hovedregel får man højst én vagt pr. måned.\n";
}

function publish_subject(array $polls, ?array $schedule): string
{
    $n = count($polls);
    if ($schedule) {
        return 'Vagtplan ' . $schedule['name'] . ' er klar – ' . $n . ($n === 1 ? ' afstemning' : ' afstemninger');
    }
    return $n === 1 ? 'Ny afstemning klar: ' . $polls[0]['title'] : $n . ' nye afstemninger er klar';
}

function publish_body(array $u, array $polls, ?array $schedule, array $by): string
{
    $n = count($polls);
    if ($schedule && ($schedule = find_schedule_row((int)$schedule['id'])) && $schedule['deadline']) {
        return schedule_publish_body($u, $polls, $schedule);
    }
    $body = "Hej {$u['name']}\n\n"
        . ($schedule ? "Vagtplanen {$schedule['name']} er meldt færdig" : $by['name'] . ' har meldt ' . ($n === 1 ? 'en afstemning' : "$n afstemninger") . ' færdig')
        . ', og ' . ($n === 1 ? 'der er en afstemning' : "der er $n afstemninger") . " klar til dig:\n";
    foreach ($polls as $p) {
        $cat = category_label($p['category_id'] ?? null);
        $body .= "\n• {$p['title']}" . ($cat !== '' && !str_contains($p['title'], $cat) ? " ($cat)" : '') . "\n";
        foreach (poll_dates_text($p) as $line) {
            $body .= "  $line\n";
        }
        if ($p['deadline']) {
            [$d, $t] = array_pad(explode('T', $p['deadline']), 2, '');
            $body .= '  Svarfrist: ' . option_label(['date' => $d, 'start_time' => null, 'category_id' => null], 'date') . ($t !== '' ? " kl. $t" : '') . "\n";
        }
        $body .= '  ' . app_url() . '/poll?id=' . rawurlencode($p['id']) . "\n";
    }
    return $body . "\nSvar venligst inden fristen.\n";
}
