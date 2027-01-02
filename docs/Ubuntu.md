# BIMoblak na Ubuntu Server 26.04 LTS

Postopek za **prvo namestitev** na namenski strežnik. Nginx sprejema HTTPS neposredno, PHP-FPM 8.5 poganja CakePHP, MariaDB je na istem strežniku. Za prijavo zadostujejo koraki 1–8. Za projektne datoteke in obvestila dokončaj še korake 9–11.

- Uporabi navadnega uporabnika SSH s pravico `sudo`. V DNS usmeri zapis A domene na strežnik. Če imaš AAAA, mora isti strežnik odgovarjati tudi prek IPv6.
- V požarnem zidu ohrani svoj dostop SSH in dovoli TCP 80 ter 443. Baze ne odpiraj internetu. Strežnik mora za delo z datotekami doseči Synology po HTTPS, po možnosti po zasebnem omrežju ali VPN.
- Za Ubuntu 24.04 teh ukazov za pakete ne uporabi neposredno. Zaklenjene odvisnosti potrebujejo vsaj PHP 8.4.1. [Ubuntu 26.04 ima PHP-FPM 8.5](https://packages.ubuntu.com/resolute/php-fpm).
- Ukaze izvajaj po sklopih v isti seji Bash. Ob napaki se ustavi. Pri selitvi obstoječe namestitve ohrani bazo, sol, ključe in konfiguracijo. Zanje preskoči ustvarjanje novih vrednosti.

## 1. Prenesi kodo iz Windows

V PowerShellu vpiši svoj SSH račun in domeno. Če že imaš pripravljen `bimoblak.tar.gz`, nastavi `$dir` na mapo z njim in preskoči izdelavo paketa.

```powershell
$server = 'ubuntu@bim.example.si'
```

Za izdelavo novega paketa v PowerShellu uporabi spodnje ukaze. Vključijo tudi še neobjavljene datoteke v izbranih mapah. Pred prenosom preglej seznam `files.txt`. `config/app_local.php` in `config/oauth_local.php` ostaneta na računalniku.

```powershell
Set-Location 'D:\Webdev\htdocs\bimoblak'
$dir = Join-Path $env:TEMP 'bimoblak-deploy'
New-Item -ItemType Directory -Force -Path $dir | Out-Null
$files = @(git ls-files --cached --others --exclude-standard -- bin config/Migrations config/systemd config/app.php config/app_local.example.php config/bootstrap.php config/paths.php config/plugins.php config/routes.php resources src templates webroot composer.json composer.lock)
if ($LASTEXITCODE -ne 0 -or $files -notcontains 'webroot/index.php') { throw 'Preveri mapo projekta.' }
if ($files -match '(app_local\.php|oauth_local\.php|\.env|\.pem|\.key|\.sql|\.bak)$') { throw 'Preveri zasebne datoteke.' }
$files | Set-Content -Encoding ascii -LiteralPath "$dir\files.txt"
tar.exe -czf "$dir\bimoblak.tar.gz" -T "$dir\files.txt"
if ($LASTEXITCODE -ne 0) { throw 'Pakiranje ni uspelo.' }
Get-FileHash "$dir\bimoblak.tar.gz" -Algorithm SHA256 | Format-List Hash
```

Prenesi paket in se poveži.

```powershell
Get-FileHash "$dir\bimoblak.tar.gz" -Algorithm SHA256 | Format-List Hash
scp "$dir\bimoblak.tar.gz" "${server}:bimoblak.tar.gz"
ssh $server
```

## 2. Preveri strežnik in nastavi podatke

Od tu naprej izvajaj ukaze na Ubuntuju. Spremeni prve štiri vrednosti. Domena mora biti brez `https://`, poti in končne poševnice. Uporabi veljaven poštni naslov za skrbnika in naslov pošiljatelja, ki ga dovoljuje tvoj ponudnik SMTP.

```bash
DOMAIN='bim.example.si'
ADMIN_EMAIL='skrbnik@example.si'
ADMIN_NAME='Ime Priimek'
MAIL_FROM='bimoblak@example.si'
APP=/var/www/bimoblak.com
. /etc/os-release
echo "$PRETTY_NAME"
sha256sum "$HOME/bimoblak.tar.gz"
getent ahosts "$DOMAIN"
sudo -v
```

Preveri izdajo 26.04, naslov strežnika in ujemanje SHA256 s PowerShellom. Velikost črk v izpisu SHA256 ni pomembna.

## 3. Namesti pakete

```bash
sudo apt update
sudo apt install -y nginx mariadb-server composer unzip curl ca-certificates \
  php8.5-cli php8.5-fpm php8.5-mysql php8.5-intl php8.5-mbstring \
  php8.5-xml php8.5-curl php8.5-gd php8.5-zip poppler-utils certbot nano
sudo systemctl enable --now nginx mariadb php8.5-fpm
systemctl is-active nginx mariadb php8.5-fpm
php -v
command -v pdftoppm pdftotext
```

Pričakuj trikrat `active` in PHP 8.5. Če APT ne najde paketov, preveri, ali je med komponentami virov Ubuntu vključen `universe`. Node.js ni potreben, saj so prevedeni CSS, JavaScript in WASM že v paketu.

## 4. Razpakiraj in namesti odvisnosti

Uporabi prazno pot. Prvi ukaz `mkdir` za aplikacijo namerno odpove, če mapa že obstaja. Composer zaženi kot uporabnik SSH.

```bash
sudo mkdir -p /var/www
sudo mkdir "$APP" &&
sudo chown "$(id -un):www-data" "$APP" &&
cd "$APP" &&
tar -xzf "$HOME/bimoblak.tar.gz" --no-same-owner &&
mkdir -p tmp logs plugins &&
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction &&
composer check-platform-reqs --no-dev
```

Če želiš pozneje uporabljati `bash bin/deploy.sh --pull`, lahko **namesto razpakiranja** namestiš kodo neposredno iz Gita. Uporabi to možnost šele, ko so v veji `main` objavljene vse želene spremembe, vključno z `bin/deploy.sh`, in ima uporabnik SSH dostop do repozitorija. V tem primeru pri 1. in 2. koraku izpusti izdelavo, prenos in preverjanje paketa. Za prazno namestitveno pot uporabi spodnji blok namesto prejšnjega.

```bash
sudo apt install -y git
sudo mkdir -p /var/www
sudo mkdir "$APP" &&
sudo chown "$(id -un):www-data" "$APP" &&
git clone --branch main https://github.com/malamalca/BIMoblak.git "$APP" &&
cd "$APP" &&
mkdir -p tmp logs plugins &&
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction &&
composer check-platform-reqs --no-dev
```

## 5. Ustvari bazo in zasebno konfiguracijo

Izberi **`utf8mb4_unicode_ci`**. To nastavitev uporabljata povezava in migracijski sistem v [config/app.php](../config/app.php). Če si bazo že ustvaril v nadzorni plošči, preveri njeno ime in primerjavo.

```bash
sudo mariadb -e "SELECT SCHEMA_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='bimoblak';"
sudo mariadb -e "SELECT User, Host FROM mysql.user WHERE User='bimoblak';"
```

Če **baze še ni**, jo ustvari z ukazom [CREATE DATABASE](https://mariadb.com/docs/server/reference/sql-statements/data-definition/create/create-database).

```bash
sudo mariadb <<'SQL'
CREATE DATABASE bimoblak CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
SQL
```

Če si **prazno** bazo že ustvaril z `utf8mb4_general_ci`, namesto prejšnjega bloka uporabi spodnjega. [ALTER DATABASE](https://mariadb.com/docs/server/reference/sql-statements/data-definition/alter/alter-database) spremeni privzeto vrednost za nove tabele. Obstoječe tabele ohranijo svoje nastavitve. Če ima baza že pravilno primerjavo, preskoči oba bloka.

```bash
sudo mariadb -e "ALTER DATABASE bimoblak CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

Če **uporabnika še ni**, ustvari naključno geslo in račun za lokalno povezavo TCP. Ohrani isto sejo do konca tega koraka.

```bash
DB_PASS=$(php -r 'echo bin2hex(random_bytes(32));')
sudo mariadb <<SQL
CREATE USER 'bimoblak'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON bimoblak.* TO 'bimoblak'@'127.0.0.1';
SQL
```

Če že imaš uporabnika z dostopom do te baze prek `127.0.0.1`, **namesto prejšnjega bloka** vnesi njegovo geslo z `read -rsp 'Geslo baze: ' DB_PASS` in pritisni Enter. Če ima drugo ime, spodaj popravi `username`.

Naslednji blok zapiše geslo ter enkrat ustvari sol. Obstoječe konfiguracije ne prepiše. PHP-FPM in opravila systemd bodo brali isto datoteko.

```bash
cd "$APP"
(
  set -eu
  umask 077
  export DOMAIN MAIL_FROM DB_PASS
  : "${DB_PASS:?Manjka geslo baze}" "${DOMAIN:?}" "${MAIL_FROM:?}"
  php <<'PHP'
<?php
$config = [
    'debug' => false,
    'Security' => ['salt' => bin2hex(random_bytes(48))],
    'Datasources' => ['default' => [
        'host' => '127.0.0.1', 'username' => 'bimoblak',
        'database' => 'bimoblak', 'password' => getenv('DB_PASS'),
    ]],
    'App' => [
        'fullBaseUrl' => 'https://' . getenv('DOMAIN'),
        'trustedProxies' => [],
    ],
    'Email' => [
        'default' => ['transport' => 'default', 'from' => [getenv('MAIL_FROM') => 'BIMoblak']],
    ],
    // Javne strani s cenikom so namenjene samo bimoblak.com.
    'Site' => ['enabled' => false],
];
$file = fopen('config/app_local.php', 'xb');
if (!$file) { exit(1); }
$data = "<?php\nreturn " . var_export($config, true) . ";\n";
if (fwrite($file, $data) !== strlen($data)) { exit(1); }
fclose($file);
PHP
  php -l config/app_local.php
)
unset DB_PASS
```

## 6. Pripravi ključe, pravice, tabele in skrbnika

Ključe OAuth ustvari kot lastnik kode, dokler lahko piše v `config` in `tmp`. Nato dovoli uporabniku `www-data` pisanje samo v `tmp` in `logs` znotraj aplikacije.

```bash
cd "$APP"
php bin/cake.php oauth_keys &&
bash bin/reset-permissions.sh
```

Po izpisu `Permissions OK` zaženi migracije. `--no-lock` preskoči izdelavo razvojne datoteke s shemo v `config/Migrations`. V tej različici so vse migracije CDE že v glavni aplikaciji. Ukaz s `-p Cde` iz starejših navodil izpusti.

```bash
sudo -u www-data php bin/cake.php migrations migrate --no-lock &&
sudo -u www-data php bin/cake.php cache clear_all &&
sudo -u www-data php bin/cake.php migrations status
```

Vse vrstice morajo imeti stanje `up`. Nato ustvari prvega skrbnika in shrani enkrat izpisano geslo v upravljalnik gesel.

```bash
sudo -u www-data php bin/cake.php admin "$ADMIN_EMAIL" "$ADMIN_NAME"
```

## 7. Nastavi PHP in pridobi certifikat

Nastavitve veljajo za namenski strežnik. Omejitev za posamezno datoteko je 256 MiB. Začasne datoteke in predpomnilnik CDE potrebujejo dodaten prostor.

```bash
sudo tee /etc/php/8.5/fpm/conf.d/99-bimoblak.ini >/dev/null <<'INI'
display_errors = Off
log_errors = On
expose_php = Off
upload_max_filesize = 256M
post_max_size = 260M
memory_limit = 512M
max_execution_time = 300
max_input_time = 300
INI
sudo php-fpm8.5 -t && sudo systemctl restart php8.5-fpm
test -S /run/php/php8.5-fpm.sock && echo 'PHP-FPM OK'
df -h /var/www /tmp
```

Na vratih 80 naj Nginx streže le [preverjanje domene za Certbot](https://eff-certbot.readthedocs.io/en/stable/using.html#webroot) in vse drugo preusmeri na HTTPS. Te ukaze uporabi za novo spletno mesto. Če že imaš konfiguracijo s tem imenom, jo pred spremembami preglej.

```bash
sudo install -d -m 755 /var/www/letsencrypt
sudo tee /etc/nginx/sites-available/bimoblak >/dev/null <<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name $DOMAIN;
    location ^~ /.well-known/acme-challenge/ { root /var/www/letsencrypt; }
    location / { return 301 https://$DOMAIN\$request_uri; }
}
NGINX
sudo ln -s /etc/nginx/sites-available/bimoblak /etc/nginx/sites-enabled/bimoblak
sudo nginx -t && sudo systemctl reload nginx
sudo certbot certonly --webroot -w /var/www/letsencrypt \
  --cert-name "$DOMAIN" -d "$DOMAIN" --email "$ADMIN_EMAIL"
```

Preberi pogoje in odgovori na vprašanja Certbota. Če izdaja ne uspe, najprej preveri DNS, IPv6 in dostop z interneta na vrata 80. Nadaljuj šele, ko imaš `fullchain.pem` in `privkey.pem`.

## 8. Vklopi HTTPS in preveri prijavo

Naslednji blok **dodaj samo enkrat**. Nginx streže `webroot`, izvaja le `index.php` in [posreduje zahteve PHP-FPM](https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html). Poti `/.well-known/oauth-…` morajo ostati dostopne za MCP.

```bash
sudo tee -a /etc/nginx/sites-available/bimoblak >/dev/null <<NGINX
server {
    listen 443 ssl;
    listen [::]:443 ssl;
    server_name $DOMAIN;
    ssl_certificate /etc/letsencrypt/live/$DOMAIN/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/$DOMAIN/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    if (\$host != "$DOMAIN") { return 404; }

    root /var/www/bimoblak.com/webroot;
    index index.php;
    client_max_body_size 260m;
    client_body_timeout 300s;

    location / { try_files \$uri /index.php?\$query_string; }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root/index.php;
        fastcgi_param HTTP_AUTHORIZATION \$http_authorization;
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_read_timeout 310s;
    }
    location ~* \.php { return 404; }
    location ~ /\.(?!well-known/) { return 404; }
    location ~ \.mjs\$ { types { application/javascript mjs; } }
    location ~ \.wasm\$ { types { application/wasm wasm; } }
}
NGINX
sudo nginx -t && sudo systemctl reload nginx
```

Nastavi ponovno branje certifikata po obnovi in preveri obnovo.

```bash
sudo install -d -m 755 /etc/letsencrypt/renewal-hooks/deploy
sudo tee /etc/letsencrypt/renewal-hooks/deploy/bimoblak-nginx >/dev/null <<'SH'
#!/bin/sh
/usr/sbin/nginx -t && /usr/bin/systemctl reload nginx
SH
sudo chmod 755 /etc/letsencrypt/renewal-hooks/deploy/bimoblak-nginx
sudo systemctl enable --now certbot.timer
sudo certbot renew --cert-name "$DOMAIN" --dry-run
```

```bash
curl -sSI "http://$DOMAIN/login" | head -n 5
curl -fsS -o /dev/null -w 'Prijava HTTP %{http_code}\n' "https://$DOMAIN/login"
curl -fsS "https://$DOMAIN/.well-known/oauth-authorization-server"
echo
curl -sS -o /dev/null -w 'Konfiguracija HTTP %{http_code}\n' "https://$DOMAIN/config/app_local.php"
echo "https://$DOMAIN/login"
```

Pričakuj preusmeritev 301, prijavo 200, dokument JSON s pravilno domeno in 404 za zasebno konfiguracijo. Na zadnjem izpisanem naslovu se prijavi in v **Moj račun** takoj zamenjaj začetno geslo.

Če HTTPS zaključuje drug posrednik, prilagodi koraka 7 in 8 svoji postavitvi. V `App.trustedProxies` dodaj samo dejanske naslove posrednika. Posrednik naj nastavi `X-Forwarded-Proto` in `X-Forwarded-For` ter ohrani `Authorization`.

## 9. Poveži shrambo in pošto

V **Podjetja** ustvari podjetje. Za Synology pripravi namenski račun File Station z dostopom do ustrezne mape. Za [Nextcloud](CDE.md#nextcloud), [SharePoint](CDE.md#sharepoint), [Dropbox](CDE.md#dropbox), [Google Drive](CDE.md#google-drive) ali [S3](CDE.md#s3) uporabi ločena navodila. Loči mape podjetij. Povezavo vnesi v portalu pod **Podjetja → Shramba**. Preveri dosegljivost in veljavnost certifikata s strežnika Ubuntu.

```bash
cd "$APP"
curl -sS -o /dev/null -w 'DSM HTTP %{http_code}\n' https://nas.example.si:5001/
nano config/app_local.php
```

Pred izvedbo zamenjaj naslov NAS. V datoteko dodaj `EmailTransport` znotraj zunanjega polja `return array ( … );`. Uporabi svoje vrednosti. Primer pošte je za STARTTLS na vratih 587. V PHP nizih v enojnih narekovajih zapiši apostrof kot `\'` in poševnico nazaj kot `\\`.

```php
'EmailTransport' => [
    'default' => [
        'className' => \Cake\Mailer\Transport\SmtpTransport::class,
        'host' => 'smtp.example.si',
        'port' => 587,
        'tls' => true,
        'username' => 'bimoblak@example.si',
        'password' => 'GESLO_SMTP',
    ],
],
```

```bash
sudo chgrp www-data config/app_local.php
chmod 640 config/app_local.php
sudo -u www-data php -l config/app_local.php &&
sudo systemctl reload php8.5-fpm
```

V portalu ustvari preizkusni projekt in izberi **Ustvari mapo CDE** ali **Poveži obstoječo mapo**. Preveri nalaganje in predogled PDF. Za nastavitev uporabi [pot File Station](CDE.md#synology) brez `/volume1` in brez `/webapi`. Sinhronizacija [pravic SMB](../nas/README.md) je ločeno opravilo na NAS. Po potrebi nastavi še [BIMcomposites](BIMcomposites.md).

## 10. Vklopi samodejna opravila

Datoteke v projektu že uporabljajo `/var/www/bimoblak.com` in `www-data`. Vsako minuto se izvajajo pregled izvozov, obvestila in zahtevana preverjanja. Nočno čiščenje je ob 01.30, pregled celovitosti po 02.30 po uri strežnika.

```bash
  cd "$APP"
  timedatectl
  sudo install -m 644 config/systemd/bimoblak-*.service config/systemd/bimoblak-*.timer /etc/systemd/system/
  sudo systemctl daemon-reload
  sudo systemctl enable --now bimoblak-cleanup.timer
```

Po povezavi prvega projekta preveri dostop do NAS. Nočno preverjanje brez povezanega projekta javi napako.

```bash
sudo -u www-data php bin/cake.php cde scan &&
sudo -u www-data php bin/cake.php cde verify &&
sudo systemctl enable --now bimoblak-cde-scan.timer \
  bimoblak-cde-verify-requested.timer bimoblak-cde-verify.timer
```

Po nastavitvi SMTP preizkusi pošiljanje na svoj naslov. Zamenjaj naslov v ukazu in preveri prejem v nabiralniku. Testno sporočilo ne sproži pošiljanja čakajočih obvestil.

```bash
sudo -u www-data php bin/cake.php send test email ime@domena.si
```

Nato vklopi obvestila. Ukaz `cde notify` pošlje čakajoča obvestila.

```bash
sudo -u www-data php bin/cake.php cde notify &&
sudo systemctl enable --now bimoblak-cde-notify.timer
systemctl list-timers --all 'bimoblak-*'
sudo -u www-data php bin/cake.php smoke_check --scope systemd
```

Pregled preveri pet časovnikov BIMoblaka in njihove servise. Servis vrste `oneshot` po uspešni izvedbi običajno miruje. Oznaka `WARN` opozori na izklopljeno opravilo ali manjkajoč podatek o zadnjem zagonu. Ustavljen omogočen časovnik ali neuspešen servis vklopljenega opravila dobi oznako `FAIL`. Za podrobnosti uporabi na primer `journalctl -u bimoblak-cde-scan.service`.

## 11. Varnostne kopije in diagnostika

Pred uporabo s pravimi podatki nastavi redno šifrirano kopiranje baze, obeh zasebnih datotek in projektov na NAS v ločeno shrambo. Preizkusi obnovitev. Sprememba soli razveljavi javne povezave. Primer enkratne lokalne kopije baze in nastavitev za prenos v varno shrambo je spodaj.

```bash
(
  set -euo pipefail
  umask 077
  cd /var/www/bimoblak.com
  BACKUP=$(mktemp -d "$HOME/bimoblak-backup.XXXXXXXX")
  sudo mariadb-dump --single-transaction --quick bimoblak | gzip > "$BACKUP/bimoblak.sql.gz"
  gzip -t "$BACKUP/bimoblak.sql.gz"
  tar -czf "$BACKUP/config.tar.gz" config/app_local.php config/oauth_local.php
  echo "$BACKUP"
)
```

Po nadgradnji kode in namestitvi odvisnosti vedno ponovi migracije in čiščenje predpomnilnika iz 6. koraka. Ohrani obe zasebni datoteki. Ob težavah preveri dnevnike.

```bash
sudo nginx -t
sudo journalctl -u php8.5-fpm -u nginx -u mariadb -n 60 --no-pager
sudo journalctl -u 'bimoblak-*' -n 60 --no-pager
sudo tail -n 40 /var/log/nginx/error.log
sudo tail -n 40 /var/www/bimoblak.com/logs/{error,cli-error}.log
```

Datoteki z napakami aplikacije lahko do prve napake manjkata. Pri 502 preveri PHP-FPM in pot do vtičnice, pri 413 pa omejitve velikosti na vseh posrednikih, v Nginxu in PHP.

## 12. Naslednje nadgradnje

Pred nadgradnjo naredi varnostno kopijo in izberi termin brez aktivnih uporabnikov. Skripta med posodobitvijo ne blokira spletnega prometa. Uporabi račun SSH, ki je lastnik kode. Ohrani `config/app_local.php`, `config/oauth_local.php`, `tmp` in `logs`.

Če je strežnik nameščen iz **paketa** iz 1. koraka, po prenosu posodobljene kode uporabi spodnja ukaza.

```bash
cd /var/www/bimoblak.com
bash bin/deploy.sh
```

Če je mapa **Git repozitorij** z nastavljeno sledeno vejo, uporabi spodnja ukaza. Skripta ustavi časovnike pred `git pull --ff-only`. Paket iz 1. koraka ne vsebuje `.git`.

```bash
cd /var/www/bimoblak.com
bash bin/deploy.sh --pull
```

Skripta privzeto uporabi `/usr/bin/php`, pripadajoči PHP-FPM in naslov `App.fullBaseUrl`. Te vrednosti lahko spremeniš z `PHP_BIN`, `PHP_FPM` in `APP_URL`. Če ročno upravljaš opravila in PHP, uporabi `--no-restart`. Na voljo sta tudi `--no-composer` in `--no-check`. Vse možnosti izpiše `bash bin/deploy.sh --help`.

Če nadgradnja odpove, odpravi napako in ponovi nadgradnjo. Po uspehu skripta samodejno zažene tudi ustavljene časovnike BIMoblaka s stanjem `enabled` ali `enabled-runtime`. To velja tudi za ročno ustavljene časovnike. Če želiš časovnik trajno izključiti, ga ustavi in onemogoči z `sudo systemctl disable --now IME.timer`. Možnost `--no-restart` preskoči tudi obnovitev časovnikov. Stanje preveri z `systemctl list-timers --all 'bimoblak-*'`.

### Če Composer po nadgradnji javi »Permission denied«

Od različice 1.2.0 skripta po namestitvi odvisnosti uskladi skupino in pravice lokalnega imenika `vendor` s pravicami iz 13. koraka. Uporabi primarno skupino uporabnika `APP_USER` (privzeto `www-data`). Pred migracijami preveri, ali lahko ta uporabnik naloži `vendor/autoload.php`. Skripta ne sledi simbolnim povezavam v imeniku odvisnosti.

Če se je Composer že uspešno zaključil, nato pa se je nadgradnja ustavila pri nalaganju datoteke iz `vendor`, uporabi posodobljeno skripto. Če si novo kodo prenesel s starejšo skripto prek `--pull`, jo zaženi še enkrat iz posodobljene mape.

```bash
cd /var/www/bimoblak.com &&
bash bin/deploy.sh --no-composer &&
systemctl list-timers --all 'bimoblak-*'
```

Če se je zataknilo že med namestitvijo odvisnosti, ponovi nadgradnjo brez `--no-composer`. Če težava ostane, preveri dostop do nadrejenih imenikov z `namei -l` in uporabi 13. korak.

## 13. Ponastavitev pravic in preverjanje namestitve

Za namensko namestitev z običajnimi lokalnimi imeniki zaženi spodnji blok kot uporabnik SSH, ki izvaja `git pull`. Skripta sama uporabi `sudo`. Ohrani vsebino datotek, ponastavi pa lastnike in pravice. Uporabi jo ob prvi namestitvi ali težavah s pravicami. Ukaz `oauth_keys` je samo za prvo namestitev.

```bash
cd /var/www/bimoblak.com
bash bin/reset-permissions.sh &&
sudo -u www-data php bin/cake.php smoke_check
```

| Pot | Lastnik in skupina | Pravice |
|---|---|---|
| Imeniki kode | uporabnik SSH in www-data | 2750 |
| Koda in lokalna konfiguracija | uporabnik SSH in www-data | 0640 |
| `bin/cake`, `bin/deploy.sh` in programi v `vendor/bin` | uporabnik SSH in www-data | 0750 |
| .git | uporabnik SSH in njegova skupina | dostop samo za lastnika |
| tmp in logs | www-data in primarna skupina uporabnika SSH | 0750 |
| Obstoječe podmape in datoteke v tmp in logs | www-data in www-data | 0700 in 0600 |

Bit [setgid na imeniku](https://man7.org/linux/man-pages/man2/mkdir.2.html) prenese skupino na nove datoteke in podimenike. Deploy že nastavi [umask](https://man7.org/linux/man-pages/man2/umask.2.html) na `0027`. Za ročno posodobitev uporabi `(umask 0027 && git pull --ff-only)`. Privzeti ACL lahko spremeni rezultat.

Če po starejši ponastavitvi pravic `git diff` za `bin/cake` in `bin/deploy.sh` pokaže samo spremembo načina iz `100755` v `100644`, kot lastnik kode zaženi `chmod 0750 bin/cake bin/deploy.sh`. Nato ponovi nadgradnjo. Git pri teh datotekah spremlja pravico izvajanja.

Za samostojen pregled zaženi samo `sudo -u www-data php bin/cake.php smoke_check`. Preveri PHP CLI, lokalne nastavitve, pravice, migracije, dejanske tabele in ključne stolpce, preslikavo podjetij na mape NAS ter opravila systemd iz 10. koraka. Ne pošilja e-pošte in ne preverja prijave v zunanje storitve. Za PHP-FPM in delovanje spletne strani uporabi še preverjanja iz 8. koraka.

`WARN` omogoča nadaljevanje. `FAIL` vrne izhodno kodo 1 in ustavi nadgradnjo pred ponovnim zagonom časovnikov. Možnost `--no-smoke` izpusti ta pregled, `--no-check` pa izpusti le zahtevo HTTP na `/login`.
