# klatremusen – en simpel, selvhostet Doodle-erstatning

Skrevet i PHP (8.1+) med MySQL/MariaDB og jQuery. Ingen build-step og ingen Composer.

Én installation kan køre mange klubber: et **globalt kontrolpanel** på hoveddomænet opretter
klubberne, og hver klub får sit eget subdomæne (`<siteID>.klatremusen.frisgard.dk`), sin egen
database og sin egen databasebruger. En klub kan aldrig se en anden klubs data.

## Brugere og roller
| Rolle | Kan |
|---|---|
| **Bruger** | stemme og kommentere (kræver login) |
| **Koordinator** | det samme + oprette og administrere sine egne afstemninger |
| **Administrator** | det hele + administrere alle afstemninger og alle brugere |

- Kun **administratorer** kan invitere brugere og ændre andre brugeres rolle, navn og e-mail. De kan også sende links til ny adgangskode, nulstille sikkerhedsnøgler og slette brugere.
- Man kan **ikke slette sig selv** eller ændre sin egen rolle, og **den sidste administrator** kan hverken slettes eller degraderes.
- **Administratorer og koordinatorer skal bruge to-faktor-login:** adgangskode + **FIDO2/WebAuthn-sikkerhedsnøgle** (YubiKey, Windows Hello, Touch ID eller en passkey på telefonen). De får desuden **10 backup-koder**, som hver kun virker én gang. Første nøgle registreres ved første login. Indtil da har kontoen kun adgang til siden "Min konto".
- **Invitationer** gælder i 7 dage og kan kun bruges én gang. Er `MAIL_FROM` sat (i `config.local.php`), sendes de som e-mail. Ellers får administratoren et link, der kan kopieres.
- Når en brugers rolle eller adgangskode ændres, eller nøglerne nulstilles, bliver brugeren logget ud på alle enheder.
- Login er beskyttet mod gætteforsøg (8 forkerte forsøg pr. konto pr. 15 minutter).
- Afstemninger deles stadig via link, men man skal være logget ind for at se dem og stemme.

### Første opstart af en klub
Klubbens første administrator oprettes ikke på klubbens side, men inviteres fra kontrolpanelet, når klubben oprettes (se nedenfor). Invitationen gælder i 7 dage.

### FIDO2 kræver HTTPS
Sikkerhedsnøgler virker kun over **HTTPS** (eller på `localhost` under udvikling). Nøgler er bundet til det domæne, brugeren står på – klubbens subdomæne eller dens eget domæne. Skifter en klub domæne, skal nøglerne registreres igen.

### Nødadgang (kommandolinje)
Hvis klubbens eneste administrator har mistet både nøgle og backup-koder (vælg klubben med `--club=`):
```
php bin/admin.php --club=klatreklubben list
php bin/admin.php --club=klatreklubben reset-2fa anne@firma.dk     # fjerner nøgler, så en ny kan registreres
php bin/admin.php --club=klatreklubben reset-link anne@firma.dk    # link til ny adgangskode
php bin/admin.php --club=klatreklubben make-admin kim@firma.dk
php bin/admin.php --club=klatreklubben create-admin ny@firma.dk "Navn"
```

## Kontrolpanel og klubber
Kontrolpanelet ligger på `https://<MAIN_DOMAIN>/control/` og bruges kun af **globale administratorer**. De logger ind med adgangskode **og altid passkey**.

Den første globale administrator oprettes på serveren:
```
php bin/control.php create-admin dig@example.dk "Dit navn"
```
Kommandoen giver et link, hvor du vælger adgangskode og registrerer din passkey. Derefter kan du invitere flere globale administratorer fra kontrolpanelet. Mister du din passkey: `php bin/control.php reset-passkeys dig@example.dk`.

I kontrolpanelet kan du:
- **oprette en klub:** navn, subdomæne (siteID), evt. eget domæne og administratorens e-mail. Databasen `km_<siteID>` og en databasebruger med adgang til netop den database oprettes automatisk, og administratoren får en invitation på mail. Har du ikke en MySQL-bruger, der må oprette databaser, kan du i stedet angive en database og bruger, som du har oprettet i forvejen
- lukke og åbne en klub, invitere en ny administrator, sætte eget domæne og hente `.htaccess` til det
- **slette en klub** (skriv subdomænet for at bekræfte). En database, som kontrolpanelet selv har oprettet, slettes også
- give **support-adgang** til en klub (se nedenfor)

Fra kommandolinjen: `php bin/control.php list`, `create-installation <siteID> "<navn>" <admin-email> [--domain=…]` og `htaccess <siteID>`.

### Support-adgang
Globale administratorer har **ingen adgang** til klubbernes data, medmindre klubben godkender det:
1. I kontrolpanelet laver den globale administrator et **engangslink** til klubben med en begrundelse. Linket virker kun én gang og i 15 minutter (`SUPPORT_LINK_MINUTES`).
2. Linket åbnes på klubbens subdomæne og skal **bekræftes med den globale administrators passkey**. Det giver **læseadgang** i 2 timer (`SUPPORT_SESSION_MINUTES`). Klubbens administratorer får straks en mail om det.
3. Skal support **rette** noget, beder support om skriveadgang med en begrundelse. Klubbens administratorer får en **mail med et godkendelseslink**. Først når en af dem er logget ind og har godkendt, kan support skrive.
4. Support kan aldrig stemme, melde afbud, overtage vagter, kommentere eller ændre egne kontooplysninger på vegne af nogen.
5. Alt logges. Klubbens administratorer kan under **Support** se, hvem der har haft adgang, hvad der er sket, og afbryde en session med det samme.

### Klubbens eget domæne (proxy)
En klub kan bruge sit eget domæne, fx `booking.klatreklubben.dk`, så brugerne aldrig ser `<siteID>.klatremusen.frisgard.dk`:
1. Skriv domænet som **Eget domæne** på klubben i kontrolpanelet. Så peger links i mails på klubbens domæne, og passkeys bindes til det.
2. Tryk **Eget domæne** på klubben og hent den udfyldte `.htaccess` (eller kør `php bin/control.php htaccess <siteID>`). Skabelonen ligger i `proxy/htaccess.dist`, hvor `#klubbens-siteID#.klatremusen.frisgard.dk` er adressen, der proxy'es til.
3. Læg filen som `.htaccess` i webroden for klubbens domæne. Webserveren dér skal have `mod_rewrite`, `mod_proxy` og `mod_proxy_http`, **`SSLProxyEngine On`** i virtual host-konfigurationen (det kan ikke stå i `.htaccess`) og et TLS-certifikat til domænet. Mange webhoteller tillader ikke proxy i `.htaccess`, så spørg udbyderen.

klatremusen genkender klubbens domæne både via `X-Forwarded-Host` (som mod_proxy sætter) og via `Host` (hvis proxyen bruger `ProxyPreserveHost On`). Andre værdier i `X-Forwarded-Host` ignoreres.

### Flyt en gammel SQLite-installation
Den tidligere udgave brugte én SQLite-fil pr. installation. Flyt den over i en ny klub:
```
php bin/control.php import-sqlite klatreklubben "Klatreklubben" /sti/til/data/klatremusen.sqlite --domain=gammelt.domæne.dk
```
Filen ændres ikke. Brugere, adgangskoder, afstemninger, vagter og kurser kommer med. Passkeys virker kun, hvis klubben bruger det samme domæne som før – registrér det derfor som eget domæne med `--domain`. Facebook-oplysningerne skal indtastes igen under **Indstillinger**.

## Funktioner
- **To typer afstemninger:**
  - **Forslag til datoer:** vælg flere datoer i en klikbar kalender med et eller flere tidsrum pr. dato. Hele afstemningen har én titel og **én kursuskategori**. Overlapper en dato og et tidsrum med en anden afstemning, vises en advarsel, men afstemningen kan stadig oprettes
  - **Fast kursus i vagtplan:** én kategori og én dato og ét tidsrum **pr. gang** i en valgt vagtplan (kursustypen bestemmer, hvor mange gange kurset holdes). Datoerne skal ligge i vagtplanens periode, være forskellige, og tidsrummene må ikke overlappe noget andet kursus eller nogen anden afstemning – der kan kun være ét kursus ad gangen, uanset kategori. Vagterne skal tildeles senest på første kursusdag
  - **Alle kursusdatoer skal have et tidsrum** (både start og slut). Har kursustypen et standardtidsrum (fra start: Ny i klatring 18:00–21:00 og K1 17:00–21:00), står det forudfyldt og skal bruges eller erstattes af et andet tidsrum. Har kursustypen ikke et standardtidsrum, står **hele dagen** forudfyldt, og den kan erstattes af et tidsrum. Har kursustypen en **minimum varighed**, skal hvert tidsrum vare mindst så længe. Afsluttede afstemninger optager kun den dato, der blev valgt
  - **Kurser over flere gange:** afstemningen viser én kolonne pr. gang ("Gang 1/3" …). Kræver kursustypen **samme instruktør på alle gange**, tildeles instruktører og føl hele kurset på én gang, og kun dem, der har sagt ja (eller hvis nødvendigt) til alle gangene, kan vælges. Et afbud gælder så alle kommende gange: det tilbydes samlet ("hele kurset"), kun til dem der kan tage alle gangene, og godkendes eller afvises samlet. Uden kravet tildeles hver gang for sig
- **Svarfrist og tildeling af vagter** er påkrævet på alle afstemninger. Tildelingsdatoen kan ikke ligge før svarfristen, og for faste kurser senest på kursusdagen
- **Vagtplaner** (`schedules.php`): koordinatorer og administratorer opretter vagtplaner for en måned eller et halvår. Navnet dannes af perioden (fx *Marts 2027* eller *1. halvår 2027*) og er unikt. Siden viser de tilknyttede faste kurser med svar, tildelinger og frister. En vagtplan kan kun slettes, når den ikke har kurser. Generering af færdige vagtplaner kommer senere
- Afstemninger oprettet før typerne fandtes, beholder deres kursus pr. dato (og tekstafstemninger virker stadig)
- **Kurser** (`categories.php`): kursuskategorierne med navn, farve, standardtidsrum og det **instruktørniveau** kurset kræver (højst ét, valgt i en rulleliste – vælg det laveste niveau, der kan undervise på kurset), ønsket antal instruktører, max antal føl om **hjælpere med sikringskursus** er tilladt, **minimum varighed** (i hele og halve timer), og om kurset **holdes over flere gange** (antal gange, 2–20) – og i så fald om det **skal være samme instruktør på alle gangene**. Koordinatorer og administratorer kan se siden, men kun administratorer kan rette
- **Niveauer** (`levels.php`): instruktørniveauerne. Koordinatorer kan se dem, kun administratorer kan oprette, rette og slette. Niveauerne tildeles den enkelte bruger under **Brugere → Niveauer**
- **Hierarkiske niveauer:** hvert niveau kan **arve fra** ét andet niveau og kan så alt det niveau kan – og alt det, det selv arver, osv. Arver *Instruktør 3* fra *Instruktør 2*, som arver fra *Instruktør 1*, kan en bruger med Instruktør 3 dække kurser, der kræver et hvilket som helst af de tre. Tildel derfor kun brugerens højeste niveau, og lad kurser kræve det laveste niveau, der kan undervise på dem. Et niveau kan ikke arve fra sig selv eller sine egne underniveauer. Slettes et niveau i midten, arver dets underniveauer fra det slettede niveaus forælder
- **Bemanding pr. kursus:** hvert kursus kan have et **ønsket antal instruktører** og et **max antal føl**. Kolonnehovedet på hver dato viser fx *Instr. 1/2* og *Føl 0/1*. Det ønskede antal instruktører er et mål – flere kan stadig svare ja. Max føl er et loft: når det er nået, kan flere føl ikke svare ja på den dato (tomt felt = ingen grænse). Felterne tager kun hele tal fra 1. Begge værdier kan **overskrives for det enkelte kursus** (den enkelte dato) under **Bemanding** på afstemningen – tomt felt bruger kursuskategoriens standard, og overskrevne værdier markeres med ✎ i kolonnehovedet. Max kan ikke sættes lavere end antallet af allerede tildelte føl
- **Føl:** en administrator kan under **Brugere → Føl** markere en bruger som føl – indtil det fjernes, til brugeren er tildelt et antal kurser, eller indtil en dato. Status ophæves automatisk, når antallet er nået, eller på datoen. Føl tæller ikke som instruktører, og de vises med et Føl-mærke. Føl skal stadig have de krævede instruktørniveauer for at se afstemningerne
- **Tildeling:** arrangøren tildeler instruktører og føl til hver dato med **Tildel** under svarskemaet. Man kan tildele alle, der har svaret, og dialogen viser deres svar og hvor mange instruktører og føl, der er valgt. Hver tildeling tæller som ét kursus. Tildelte vises i rækken *Tildelt* og med blå ramme i skemaet, og den tildelte ser et banner øverst på afstemningen
- **Afbud:** kan en tildelt instruktør eller et føl alligevel ikke, trykker vedkommende **Meld fra** i banneret øverst på afstemningen (med valgfri begrundelse). **Alle afbud skal godkendes** – indtil da er personen stadig tildelt vagten. Godkendelsen kan ske på to måder:
  - **Mindst 7 dage før vagten** tilbydes vagten automatisk alle, der kan se afstemningen, ikke allerede har vagten og ikke har svaret *nej* på datoen (også dem, der slet ikke har svaret). De får en mail og ser vagten under **Ledige vagter du kan tage** på forsiden og øverst på afstemningen. Den første, der trykker **Tag vagten**, bliver tildelt (og står med *ja*), og afbuddet er dermed godkendt. Et føl kan kun overtage en føl-plads
  - En **administrator eller koordinator** kan altid **godkende** eller **afvise** et ventende afbud i rækken *Tildelt*. Under 7 dage før er det den eneste måde
  - Ventende afbud vises øverst på forsiden for administratorer og koordinatorer (med *tilbudt andre*, hvis vagten er udbudt) og på vagtplansiden. Arrangøren får en mail ved afbud, og den der meldte fra får en mail, når afbuddet er godkendt, afvist eller vagten er overtaget. Fjerner arrangøren selv personen fra vagten med **Tildel**, regnes et ventende afbud som godkendt. Afbud er den eneste rettelse, der laves i vagterne – datoer og tider på faste kurser rettes ikke. Et godkendt afbud trækkes fra et føls antal kurser
- **Bemandingstjek (kræver cron, se nedenfor):** **4 dage før** et event tjekkes, om det har nok instruktører. Et event er et fast kursus, den valgte dato i en afsluttet afstemning eller en dato med tildelte vagter. Kravet er kursets *ønskede antal instruktører* (eller 1, hvis det ikke er angivet). **Føl og hjælpere tæller med, så længe der også er mindst én instruktør, der ikke er føl**, på vagten. Uden en sådan instruktør må føl og hjælpere kun stå alene, hvis de er **mindst 2**, og en administrator eller koordinator har **godkendt** det (knappen **Bemanding** i rækken *Tildelt*, hvor man også registrerer antal hjælpere med sikringskursus). Godkendelsen nulstilles, når tildelingerne eller antallet af hjælpere ændres. Tildelte med et ventende afbud tæller ikke. Mangler der instruktører:
  - er **hjælpere med sikringskursus tilladt** på kurset (sættes under *Kurser*), **og** er der mindst én instruktør, der ikke er føl, på vagten, lægges en efterlysning på **klubbens Facebook-side**, og administratorer og koordinatorer får besked på mail. Fejler opslaget, får de teksten på mail, så den kan deles manuelt
  - ellers får alle **administratorer og koordinatorer en advarsel pr. mail** – også når hjælpere er tilladt, men der ingen instruktør er, for hjælpere må ikke stå alene uden godkendelse
  - Der sendes kun én besked pr. event. Bliver eventet fuldt bemandet igen, nulstilles det, så et nyt frafald giver en ny besked. Arrangøren kan se advarslen i rækken *Tildelt*
- **Synlighed:** en almindelig bruger ser kun afstemninger, hvor vedkommende har det krævede niveau for **hver** dato – direkte eller gennem arv. Andre afstemninger vises ikke på forsiden, og linket giver "ingen adgang". Kræver et kursus ingen niveauer, kan alle se det. Koordinatorer og administratorer ser altid alle afstemninger
- Svarene **Ja / Hvis nødvendigt / Nej**. "Hvis nødvendigt" kan slås fra
- Deltagere kan **rette og slette deres eget svar** fra enhver enhed, fordi svaret hører til deres konto
- **Arrangørpanel** for ejeren og administratorer: redigér titel og indstillinger, tilføj eller slet muligheder, slet svar og kommentarer
- **Kladde og færdigmelding:** en ny afstemning er en **kladde**, som kun administratorer og koordinatorer kan se. Når den er klar, trykker en administrator eller koordinator **📣 Meld færdig** på afstemningen – eller melder en hel **vagtplan** færdig på vagtplansiden, så alle dens kladder bliver synlige på én gang. Derefter får alle brugere med de krævede instruktørniveauer **én samlet mail** med de afstemninger, der er klar til dem (titel, datoer, svarfrist og link). Kurser, der lægges i en vagtplan efter færdigmeldingen, er kladder, indtil de meldes færdige enkeltvis eller med *Meld N nye færdig*. Afstemninger, der fandtes før opdateringen, regnes som færdigmeldte
- **Sletning af afstemninger:** administratorer og koordinatorer (også dem, der ikke har oprettet den) kan slette en afstemning, så længe **ingen har svaret** på den. Når der er svar, kan den kun lukkes
- **Vælg endeligt tidspunkt** og luk afstemningen → deltagerne kan hente en **.ics-kalenderfil**
- **Skjulte resultater** (kun arrangøren ser svarene)
- **Begrænsning af antal "ja" pr. mulighed** (fx tilmelding til tider med få pladser)
- **Svarfrist**
- Kommentarer, **CSV-eksport** (åbner korrekt i dansk Excel), "Send på mail"-link
- Forsiden viser "Åbne afstemninger" (som man ikke har svaret på endnu), "Mine afstemninger" og "Afstemninger jeg har svaret på". Administratorer ser desuden alle andre afstemninger
- Mobilvenligt layout, hvor navnekolonnen bliver stående når man scroller vandret
- Sikkerhed: CSRF-token, prepared statements, output-escaping, CSP-headere og `Referrer-Policy`, så arrangørnøglen ikke lækker

## Installation
1. **DNS:** en A-post for hoveddomænet (`klatremusen.frisgard.dk`) og en wildcard-post (`*.klatremusen.frisgard.dk`) til serveren.
2. **TLS:** et certifikat, der dækker både hoveddomænet og `*.klatremusen.frisgard.dk` (wildcard-certifikater fra Let's Encrypt kræver DNS-validering).
3. **Webserver:** PHP 8.1+ med `pdo_mysql`, `mbstring`, `openssl` og `sodium`. Hoveddomænet og alle subdomæner skal pege på samme mappe, fx i Apache:
   ```
   <VirtualHost *:443>
       ServerName  klatremusen.frisgard.dk
       ServerAlias *.klatremusen.frisgard.dk
       DocumentRoot /var/www/klatremusen
       <Directory /var/www/klatremusen>
           AllowOverride All
       </Directory>
       # SSLEngine on + certifikat …
   </VirtualHost>
   ```
4. **MySQL/MariaDB:** opret kontrolpanelets database og en bruger, der må oprette klubbernes databaser og brugere:
   ```sql
   CREATE DATABASE klatremusen_control CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'klatremusen'@'localhost' IDENTIFIED BY 'lang-tilfældig-kode';
   GRANT ALL ON klatremusen_control.* TO 'klatremusen'@'localhost';
   -- kun til at oprette/slette klubber (kan være samme bruger):
   GRANT ALL ON `km\_%`.* TO 'klatremusen'@'localhost' WITH GRANT OPTION;
   GRANT CREATE USER ON *.* TO 'klatremusen'@'localhost';
   ```
   Hver klub får sin egen database (`km_<siteID>`) og sin egen databasebruger, som kun har adgang til den database. Adgangskoderne gemmes krypteret med `APP_KEY`.
5. Opret `config.local.php` (se nedenfor), og kør `php bin/control.php create-admin dig@example.dk "Dit navn"`.
6. Sæt cron op (se nedenfor).

Tabellerne oprettes og opdateres automatisk. `data/` bruges kun til fx `mail.log` og `cron.log`.

### Indstillinger: `config.local.php`
Ret ikke i `config.php`. Opret i stedet `config.local.php` i roden – den er ikke i git (så `git pull` overskriver den ikke) og er spærret for webben. Alt, der ikke står i den, får standardværdien:
```php
<?php
const MAIN_DOMAIN = 'klatremusen.frisgard.dk';           // kontrolpanel her, klubber på *.MAIN_DOMAIN
const APP_KEY     = '…64 hex-tegn…';                     // php -r "echo bin2hex(random_bytes(32));" – mist den ikke
const MAIL_FROM   = 'klatremusen <noreply@example.dk>';  // tom = der sendes ingen mails

const CONTROL_DB_HOST = '127.0.0.1';
const CONTROL_DB_NAME = 'klatremusen_control';
const CONTROL_DB_USER = 'klatremusen';
const CONTROL_DB_PASS = '…';

const TENANT_DB_HOST    = '127.0.0.1';                    // hvor klubbernes databaser oprettes
const TENANT_DB_PREFIX  = 'km_';
const PROVISION_DB_USER = 'klatremusen';                  // må oprette databaser og brugere (tom = i hånden)
const PROVISION_DB_PASS = '…';

const CANCEL_NOTICE_DAYS  = 7;   // afbud mindst så mange dage før tilbydes andre
const STAFFING_ALERT_DAYS = 4;   // standard for bemandingstjekket (klubben kan ændre det under Indstillinger)

// const MAIL_LOG_FILE = __DIR__ . '/data/mail.log';     // skriv alle mails i en logfil (fx til test)
```

### Cron (bemandingstjek)
Bemandingstjekket køres af `bin/cron.php` for alle aktive klubber (eller kun én med `--club=<siteID>`). Den kan kun køres fra kommandolinjen. Læg den i webserverbrugerens crontab, fx én gang i timen:
```
17 * * * *  php /sti/til/klatremusen/bin/cron.php >> /sti/til/klatremusen/data/cron.log 2>&1
```
Uden cron sendes der hverken Facebook-opslag eller advarsler. Kør den gerne én gang i hånden for at se, at den virker.

### Facebook-siden
Hver klub sætter selv Facebook op under **Indstillinger** (kun klubbens administratorer):
- **Slå efterlysning til/fra.** Slået fra får administratorer og koordinatorer i stedet en mail med teksten, så de selv kan dele den.
- **Antal dage før kurset**, bemandingen tjekkes (standard 4).
- **Teksten i opslaget** med pladsholdere som `{kursus}`, `{tidspunkt}`, `{, sted}`, `{antal_tekst}` og `{klub}`.
- **Side-id og sideadgangstoken** (Page Access Token med `pages_manage_posts`).
- **App-id og app-hemmelighed** fra klubbens app på developers.facebook.com. Med dem signeres alle kald (`appsecret_proof`), og man kan indsætte et kortvarigt brugertoken fra Graph API Explorer og få gemt et **sidetoken, der ikke udløber**.
- **Test forbindelsen** viser navnet på den side, opslagene lægges på.

Token og app-hemmelighed gemmes krypteret (med `APP_KEY`) i klubbens database og vises aldrig igen. Opslag laves via Graph API (`POST /{side-id}/feed`). Fejler et opslag, får administratorer og koordinatorer teksten på mail.

### Adgangsspærring
**Apache:** al spærring står i `.htaccess` i roden. Den kræver `mod_rewrite` og `AllowOverride All` for mappen. Den spærrer:
- mapperne `data/`, `lib/`, `bin/` og `proxy/`
- alle skjulte filer og mapper (`.git`, `.gitignore`, `.htaccess`, `.env` …), undtagen `.well-known` til fx Let's Encrypt
- `config.php`, `config.local.php`, `readme.md` og filer som `*.sqlite`, `*.bak`, `*.log`, `*.sql`
- mappeoversigter

Mangler `mod_rewrite`, giver siden fejl 500 i stedet for at åbne for alt. Er `AllowOverride` slået fra, ignorerer Apache filen helt. Tjek derfor efter installationen, at fx `https://dit-domæne/data/` og `https://dit-domæne/.git/config` svarer 403.

**nginx:** `.htaccess` virker ikke. Tilføj i stedet i `server`-blokken:
```
location ~ ^/(data|lib|bin|proxy)(/|$) { deny all; }
location ~ /\.(?!well-known/) { deny all; }
location ~ ^/(config(\.local)?\.php|readme\.md)$ { deny all; }
location ~ \.(sqlite|sqlite-wal|sqlite-shm|db|bundle|log|bak|old|orig|swp|dist|sql|sh|ini|md)$ { deny all; }
```

## Filer
| Fil | Indhold |
|---|---|
| `index.php` | Oversigt over afstemninger |
| `assets/create.js` | Formularen til at oprette en afstemning |
| `poll.php` / `assets/poll.js` | Afstemningsside (deltager og arrangør) |
| `api.php` | JSON-API, som jQuery kalder |
| `export.php` | CSV- og ICS-eksport |
| `lib/bootstrap.php` | Valg af klub ud fra værtsnavnet, sessioner og hjælpefunktioner |
| `lib/db.php` | MySQL-forbindelse og skemaer for klubberne og kontrolpanelet |
| `lib/tenant.php` | Klubber: opslag, oprettelse af database og bruger, eget domæne, proxy-`.htaccess` |
| `lib/support.php` / `support.php` | Support-adgang: engangslink, passkey, skriveadgang og log |
| `lib/control_auth.php` | Globale administratorer: login, passkeys og invitationer |
| `control/` / `assets/control.js` | Det globale kontrolpanel |
| `bin/control.php` | Kontrolpanelet fra kommandolinjen (første admin, klubber, import af SQLite) |
| `proxy/htaccess.dist` | Skabelon til proxy fra klubbens eget domæne |
| `settings.php` | Klubbens indstillinger: bemandingstjek og Facebook (til/fra, tekst, side, app, token) |
| `lib/legacy_sqlite.php` | Den gamle SQLite-udgaves migreringer (kun til import) |
| `lib/auth.php` | Sessioner, roller, 2FA-tilstand, invitationer, backup-koder, rate limiting |
| `lib/shifts.php` | Afbud, overtagelse af vagter og bemandingstjek (Facebook/mail) |
| `bin/cron.php` | Bemandingstjekket, køres af cron |
| `lib/webauthn.php` + `lib/vendor/webauthn/` | FIDO2 via [lbuchs/WebAuthn](https://github.com/lbuchs/WebAuthn) (MIT) |
| `login.php`, `accept.php`, `logout.php` | Login (inkl. andet trin), invitationer og ny adgangskode |
| `users.php` / `assets/users.js` | Brugeradministration |
| `account.php` / `assets/account.js` | Min konto: navn, adgangskode, sikkerhedsnøgler, backup-koder |
| `new.php` | Opret afstemning (koordinatorer og administratorer) |
| `bin/admin.php` | Nødværktøj til kommandolinjen |
| `assets/common.js` | Fælles jQuery-hjælpere (api, toast, modal, datoformat) |
