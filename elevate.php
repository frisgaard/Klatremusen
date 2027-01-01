<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

/* Koordinatorer og administratorer: aktivér eller afslut udvidede rettigheder (kun POST). */
require_page_login();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect('./');
}
check_form_csrf();
if (($_POST['mode'] ?? '') === 'end') {
    end_elevation();
} elseif (!start_elevation((string)($_POST['role'] ?? ''), (string)($_POST['hours'] ?? ''))) {
    http_response_code(403);
    exit('Du kan ikke aktivere den valgte rolle eller varighed.');
}
redirect(safe_next((string)($_POST['next'] ?? '')));
