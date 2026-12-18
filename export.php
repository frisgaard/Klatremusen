<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

$user = require_page_login();

$poll = find_poll((string)($_GET['id'] ?? ''));
if (!$poll) {
    http_response_code(404);
    exit('Afstemningen findes ikke.');
}
if (!can_view_poll($poll, $user)) {
    http_response_code(403);
    exit('Du har ikke de instruktørniveauer, som denne afstemning kræver.');
}
$admin = can_manage_poll($poll, $user);
$format = (string)($_GET['format'] ?? 'csv');
$options = fetch_options($poll);
$slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $poll['title']) ?: 'afstemning')), '-') ?: 'afstemning';

if ($format === 'ics') {
    if ($poll['type'] !== 'date') {
        http_response_code(400);
        exit('Kalenderfil kan kun laves for dato-afstemninger.');
    }
    $oid = (int)($_GET['option'] ?? $poll['final_option_id'] ?? 0);
    $opt = null;
    foreach ($options as $o) {
        if ((int)$o['id'] === $oid) {
            $opt = $o;
        }
    }
    if (!$opt) {
        http_response_code(404);
        exit('Tidspunktet findes ikke.');
    }
    $esc = fn(string $s) => str_replace(["\\", ';', ',', "\r\n", "\n"], ["\\\\", '\;', '\,', '\n', '\n'], $s);
    $tz = new DateTimeZone(APP_TIMEZONE);
    $utc = new DateTimeZone('UTC');
    $lines = [
        'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//klatremusen//DA', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
        'BEGIN:VEVENT',
        'UID:' . $poll['id'] . '-' . $opt['id'] . '@klatremusen',
        'DTSTAMP:' . (new DateTimeImmutable('now', $utc))->format('Ymd\THis\Z'),
    ];
    if ($opt['start_time']) {
        $start = new DateTimeImmutable($opt['date'] . ' ' . $opt['start_time'], $tz);
        $end = $opt['end_time'] ? new DateTimeImmutable($opt['date'] . ' ' . $opt['end_time'], $tz) : $start->modify('+1 hour');
        $lines[] = 'DTSTART:' . $start->setTimezone($utc)->format('Ymd\THis\Z');
        $lines[] = 'DTEND:' . $end->setTimezone($utc)->format('Ymd\THis\Z');
    } else {
        $d = new DateTimeImmutable($opt['date']);
        $lines[] = 'DTSTART;VALUE=DATE:' . $d->format('Ymd');
        $lines[] = 'DTEND;VALUE=DATE:' . $d->modify('+1 day')->format('Ymd');
    }
    $lines[] = 'SUMMARY:' . $esc($poll['title'] . (category_label($opt['category_id']) !== '' ? ' – ' . category_label($opt['category_id']) : ''));
    if ($poll['description'] !== '') {
        $lines[] = 'DESCRIPTION:' . $esc($poll['description']);
    }
    if ($poll['location'] !== '') {
        $lines[] = 'LOCATION:' . $esc($poll['location']);
    }
    $lines[] = 'END:VEVENT';
    $lines[] = 'END:VCALENDAR';
    // Fold lange linjer (RFC 5545: maks. 75 oktetter)
    $out = '';
    foreach ($lines as $line) {
        while (strlen($line) > 74) {
            $cut = 74;
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--; // klip ikke midt i et UTF-8-tegn
            }
            $out .= substr($line, 0, $cut) . "\r\n";
            $line = ' ' . substr($line, $cut);
        }
        $out .= $line . "\r\n";
    }
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $slug . '.ics"');
    echo $out;
    exit;
}

// CSV
if ($poll['hide_results'] && !$admin) {
    http_response_code(403);
    exit('Resultaterne er skjulte.');
}
$st = db()->prepare('SELECT p.id, COALESCE(u.name, p.name) AS name FROM participants p LEFT JOIN users u ON u.id = p.user_id
                     WHERE p.poll_id = ? ORDER BY p.created_at, p.id');
$st->execute([$poll['id']]);
$participants = $st->fetchAll();
$st = db()->prepare('SELECT v.* FROM votes v JOIN participants p ON p.id = v.participant_id WHERE p.poll_id = ?');
$st->execute([$poll['id']]);
$votes = [];
foreach ($st->fetchAll() as $v) {
    $votes[$v['participant_id']][$v['option_id']] = (int)$v['value'];
}
$labels = [0 => 'Nej', 1 => 'Hvis nødvendigt', 2 => 'Ja'];

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $slug . '.csv"');
$fh = fopen('php://output', 'w');
fwrite($fh, "\xEF\xBB\xBF"); // BOM, så Excel læser UTF-8 korrekt
$safe = fn(string $s) => preg_match('/^[=+\-@\t\r]/', $s) ? "'" . $s : $s; // undgå formel-injektion
fputcsv($fh, array_merge(['Navn'], array_map(fn($o) => $safe(option_label($o, $poll['type'])), $options)), ';');
$yes = $maybe = [];
foreach ($participants as $p) {
    $row = [$safe($p['name'])];
    foreach ($options as $o) {
        $v = $votes[$p['id']][$o['id']] ?? 0;
        $row[] = $labels[$v];
        if ($v === 2) $yes[$o['id']] = ($yes[$o['id']] ?? 0) + 1;
        if ($v === 1) $maybe[$o['id']] = ($maybe[$o['id']] ?? 0) + 1;
    }
    fputcsv($fh, $row, ';');
}
fputcsv($fh, array_merge(['Antal ja'], array_map(fn($o) => $yes[$o['id']] ?? 0, $options)), ';');
if ($poll['allow_maybe']) {
    fputcsv($fh, array_merge(['Antal hvis nødvendigt'], array_map(fn($o) => $maybe[$o['id']] ?? 0, $options)), ';');
}
fclose($fh);
