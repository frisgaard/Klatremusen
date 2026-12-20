<?php
// Grundlæggende indstillinger for klatremusen.
// Alle kan i stedet sættes i config.local.php (fx const MAIN_DOMAIN = '...';), som ikke er i git
// og derfor ikke overskrives ved en opdatering. Se readme.md.
defined('APP_NAME') || define('APP_NAME', 'klatremusen');
defined('APP_TIMEZONE') || define('APP_TIMEZONE', 'Europe/Copenhagen');

/*
 * Domæner. Kontrolpanelet ligger på https://MAIN_DOMAIN/control/, og hver klub får sit eget
 * subdomæne, fx https://klatreklubben.MAIN_DOMAIN/. DNS skal have en wildcard-post (*.MAIN_DOMAIN),
 * og webserveren skal sende både hoveddomænet og alle subdomæner til denne mappe.
 */
defined('MAIN_DOMAIN') || define('MAIN_DOMAIN', 'klatremusen.frisgard.dk');
defined('PUBLIC_SCHEME') || define('PUBLIC_SCHEME', 'https');
defined('PUBLIC_PORT') || define('PUBLIC_PORT', '');   // kun hvis der ikke bruges 443/80, fx '8080'

// Hemmelig nøgle (mindst 32 tegn) til kryptering af klubbernes databaseadgangskoder.
// Lav en med: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"  – og mist den ikke.
defined('APP_KEY') || define('APP_KEY', '');

// Kontrolpanelets database (installationer, globale administratorer og support-adgange)
defined('CONTROL_DB_HOST') || define('CONTROL_DB_HOST', '127.0.0.1');
defined('CONTROL_DB_PORT') || define('CONTROL_DB_PORT', 3306);
defined('CONTROL_DB_NAME') || define('CONTROL_DB_NAME', '');
defined('CONTROL_DB_USER') || define('CONTROL_DB_USER', '');
defined('CONTROL_DB_PASS') || define('CONTROL_DB_PASS', '');

// Hvor klubbernes databaser ligger. Hver klub får sin egen database og databasebruger
// (TENANT_DB_PREFIX + subdomænet), som kun har adgang til den database.
defined('TENANT_DB_HOST') || define('TENANT_DB_HOST', '127.0.0.1');
defined('TENANT_DB_PORT') || define('TENANT_DB_PORT', 3306);
defined('TENANT_DB_PREFIX') || define('TENANT_DB_PREFIX', 'km_');
defined('TENANT_DB_USER_HOST') || define('TENANT_DB_USER_HOST', 'localhost');   // værten i 'bruger'@'vært'

// En MySQL-bruger med ret til at oprette databaser og brugere (CREATE, CREATE USER, GRANT OPTION),
// så kontrolpanelet kan oprette nye klubber. Tom = databasen og brugeren oprettes i hånden og
// angives, når klubben oprettes.
defined('PROVISION_DB_USER') || define('PROVISION_DB_USER', '');
defined('PROVISION_DB_PASS') || define('PROVISION_DB_PASS', '');

// Support: engangslinket gælder så mange minutter, og en support-session så mange minutter
defined('SUPPORT_LINK_MINUTES') || define('SUPPORT_LINK_MINUTES', 15);
defined('SUPPORT_SESSION_MINUTES') || define('SUPPORT_SESSION_MINUTES', 120);

// Afsenderadresse til mails, fx 'klatremusen <noreply@example.dk>'.
// Tom = der sendes ingen mails; administratoren får i stedet et link, som kan kopieres.
defined('MAIL_FROM') || define('MAIL_FROM', '');

// Log brugeren ud efter så mange sekunders inaktivitet
defined('SESSION_IDLE_TIMEOUT') || define('SESSION_IDLE_TIMEOUT', 8 * 3600);

// Minimumslængde for adgangskoder
defined('PASSWORD_MIN_LENGTH') || define('PASSWORD_MIN_LENGTH', 10);
