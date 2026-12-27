<?php
// Grundlæggende indstillinger for klatremusen.
// Alle kan i stedet sættes i config.local.php (fx const MAIN_DOMAIN = '...';), som ikke er i git
// og derfor ikke overskrives ved en opdatering. Se readme.md.
defined('APP_NAME') || define('APP_NAME', 'klatremusen');
defined('APP_TIMEZONE') || define('APP_TIMEZONE', 'Europe/Copenhagen');

/*
 * Adresser. Subdomænerne under MAIN_DOMAIN kan deles med andre systemer; klatremusen ligger altid
 * under stien APP_PATH:
 *   kontrolpanelet:  https://CONTROL_SUBDOMAIN.MAIN_DOMAIN/musen/   (fx https://control.klatretech.dk/musen/)
 *   en klub:         https://<siteID>.MAIN_DOMAIN/musen/            (fx https://ojkk.klatretech.dk/musen/)
 * DNS skal have en wildcard-post (*.MAIN_DOMAIN), og webserveren skal sende APP_PATH på alle
 * subdomæner til denne mappe (se readme.md).
 */
defined('MAIN_DOMAIN') || define('MAIN_DOMAIN', 'klatretech.dk');
defined('CONTROL_SUBDOMAIN') || define('CONTROL_SUBDOMAIN', 'control');
defined('APP_PATH') || define('APP_PATH', '/musen');      // '' = i roden af subdomænet
defined('PUBLIC_SCHEME') || define('PUBLIC_SCHEME', 'https');
defined('PUBLIC_PORT') || define('PUBLIC_PORT', '');   // kun hvis der ikke bruges 443/80, fx '8080'

// Hemmelig nøgle (mindst 32 tegn) til kryptering af fx klubbernes Facebook-tokens.
// Lav en med: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"  – og mist den ikke.
defined('APP_KEY') || define('APP_KEY', '');

/*
 * Database. Alt ligger i én MySQL/MariaDB-database. Tabellerne har præfikser:
 *   kontrolpanelet:  TABLE_PREFIX . 'global_'          (fx klatremusen_global_installations)
 *   en klub:         TABLE_PREFIX . '<siteID>_'        (fx klatremusen_ojkk_users)
 * Bindestreger i et siteID bliver til understreger i tabelnavnene.
 */
defined('DB_HOST') || define('DB_HOST', '127.0.0.1');
defined('DB_PORT') || define('DB_PORT', 3306);
defined('DB_NAME') || define('DB_NAME', '');
defined('DB_USER') || define('DB_USER', '');
defined('DB_PASS') || define('DB_PASS', '');
defined('TABLE_PREFIX') || define('TABLE_PREFIX', 'klatremusen_');

/*
 * Subdomæner og HTTPS (se readme.md). bin/certs.php køres af cron.
 *   'webhotel': almindeligt Simply.com-webhotel. Subdomæner og Let's Encrypt sættes op i Simply's
 *               kontrolpanel (det kan API'et ikke); klatremusen viser vejledningen og tjekker, at
 *               subdomænet findes (via API'et, hvis SIMPLY_API_KEY er sat) og at HTTPS virker.
 *   'server':   egen server med root. klatremusen henter selv certifikater fra Let's Encrypt via
 *               DNS (dns-01) med Simply.com's API, skriver Apache-vhosts og genindlæser webserveren.
 */
// Fejlsøgning: true = vis PHP-fejl og detaljer om serverfejl i browseren og API-svar.
// Kun midlertidigt – detaljerne kan afsløre stier, SQL og data. false i drift.
defined('APP_DEBUG') || define('APP_DEBUG', false);
// Fejllog: '' = webserverens/PHP's egen log; ellers en fil, fx __DIR__ . '/data/error.log' (data/ kan ikke hentes udefra)
defined('ERROR_LOG_FILE') || define('ERROR_LOG_FILE', '');

defined('CERT_MODE') || define('CERT_MODE', 'webhotel');
// Cron via URL (fx Simply's cronsystem): https://control.MAIN_DOMAIN/musen/cron?key=CRON_KEY
// Tom = slået fra. Lav en lang tilfældig nøgle: php -r "echo bin2hex(random_bytes(24));"
defined('CRON_KEY') || define('CRON_KEY', '');
defined('WEBHOTEL_FOLDER') || define('WEBHOTEL_FOLDER', '');      // fx '/public_html': mappen alle subdomæner skal pege på
defined('CERT_CHECK_PORT') || define('CERT_CHECK_PORT', 443);
defined('SIMPLY_API_KEY') || define('SIMPLY_API_KEY', '');        // Simply.com: Konto → API-nøgler
defined('SIMPLY_API_URL') || define('SIMPLY_API_URL', 'https://api.simply.com/2');
defined('ACME_DIRECTORY') || define('ACME_DIRECTORY', 'https://acme-v02.api.letsencrypt.org/directory');
// Test: 'https://acme-staging-v02.api.letsencrypt.org/directory' (ikke-betroede certifikater, høje grænser)
defined('ACME_EMAIL') || define('ACME_EMAIL', '');                // Let's Encrypt skriver hertil om problemer
defined('ACME_CA_FILE') || define('ACME_CA_FILE', '');            // kun til test: ekstra CA for ACME-server og HTTPS-tjek
defined('CERT_DIR') || define('CERT_DIR', '/var/lib/klatremusen/certs');   // live/<værtsnavn>/fullchain.pem + privkey.pem
defined('CERT_VHOST_DIR') || define('CERT_VHOST_DIR', '');        // Apache: skriv <værtsnavn>.conf hertil ('' = nej)
defined('CERT_VHOST_INCLUDE') || define('CERT_VHOST_INCLUDE', '/etc/apache2/klatretech-common.conf');
defined('CERT_RELOAD_COMMAND') || define('CERT_RELOAD_COMMAND', '');   // fx 'apachectl configtest && apachectl graceful'
defined('CERT_PROPAGATION_SECONDS') || define('CERT_PROPAGATION_SECONDS', 60);   // ventetid efter TXT-posten
defined('CERT_RENEW_DAYS') || define('CERT_RENEW_DAYS', 30);      // forny så mange dage før udløb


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
