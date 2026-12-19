<?php
// Grundlæggende indstillinger for klatremusen.
// Alle kan i stedet sættes i config.local.php (fx const APP_URL = '...';), som ikke er i git
// og derfor ikke overskrives ved en opdatering. Se readme.md.
defined('APP_NAME') || define('APP_NAME', 'klatremusen');
defined('APP_TIMEZONE') || define('APP_TIMEZONE', 'Europe/Copenhagen');

// Den offentlige adresse, fx 'https://klatremusen.example.dk' (uden / til sidst).
// Bruges i invitationslinks og til FIDO2/WebAuthn. Bør sættes i produktion.
// Tom = udledes af forespørgslen.
defined('APP_URL') || define('APP_URL', '');

// Afsenderadresse til invitationer og nulstillingslinks, fx 'klatremusen <noreply@example.dk>'.
// Tom = der sendes ingen mails; administratoren får i stedet et link, som kan kopieres.
defined('MAIL_FROM') || define('MAIL_FROM', '');

// Log brugeren ud efter så mange sekunders inaktivitet
defined('SESSION_IDLE_TIMEOUT') || define('SESSION_IDLE_TIMEOUT', 8 * 3600);

// Minimumslængde for adgangskoder
defined('PASSWORD_MIN_LENGTH') || define('PASSWORD_MIN_LENGTH', 10);

// SQLite-databasen oprettes automatisk. Mappen skal være skrivbar for webserveren
// og bør ligge uden for webroden i produktion (data/ er spærret i .htaccess).
defined('DB_PATH') || define('DB_PATH', __DIR__ . '/data/klatremusen.sqlite');
