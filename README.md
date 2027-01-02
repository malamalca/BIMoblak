# BIMoblak

Samostojna aplikacija CakePHP 5.4 za vodenje projektov in skupno podatkovno okolje. Podatki o projektih, uporabnikih in revizijah so v MySQL ali MariaDB. Projektne datoteke ostanejo v [lokalni ali omrežni mapi SMB](connector/README.md), na Synology File Station, v Nextcloudu, SharePointu, Dropboxu, storitvi [Google Drive](docs/CDE.md#google-drive) ali [shrambi, združljivi s S3](docs/S3.md).

## Namestitev

Uporabite PHP 8.4 ali novejši z OpenSSL in PDO MySQL, Composer in za predoglede PDF še Poppler (pdftoppm in pdftotext). Za teste vključite PDO SQLite. Spletni strežnik usmerite v mapo `webroot`. Samo mapi `tmp` in `logs` potrebujeta pravico pisanja. V produkciji uporabite HTTPS. Posredujte glavo Authorization za MCP.

Za novo namestitev ustvarite namensko bazo `bimoblak` s kodiranjem `utf8mb4`, primerjavo `utf8mb4_unicode_ci` in ločenim uporabnikom. Kopirajte `config/app_local.example.php` v `config/app_local.php`. Nastavite geslo in enkrat ustvarite stalno naključno sol z ukazom `php -r "echo bin2hex(random_bytes(48));"`. Sprememba soli razveljavi javne povezave in shranjena gesla shramb.

```sh
composer install
php bin/cake.php migrations migrate
php bin/cake.php cache clear_all
php bin/cake.php oauth_keys
php bin/cake.php admin skrbnik@example.com "Ime Priimek"
```

Zadnji ukaz ustvari prvega sistemskega skrbnika in enkrat izpiše začetno geslo. Po prijavi ga spremenite v razdelku **Moj račun**. Novo geslo mora vsebovati najmanj 8 znakov, vsaj eno veliko črko in eno številko. Prijava je na `/login`.

Po vsaki nadgradnji zaženite `migrations migrate` in nato `cache clear_all`. V produkciji aplikacija hrani strukturo tabel in prevode v predpomnilniku.

### Posodobitev na strežniku

Za prvo namestitev sledite [navodilom za Ubuntu](docs/Ubuntu.md). Za nadgradnjo obstoječe namestitve kot lastnik kode s pravicami sudo uporabite [bin/deploy.sh](bin/deploy.sh).

```bash
cd /var/www/bimoblak.com
bash bin/deploy.sh --pull
```

Možnost `--pull` izvede `git pull --ff-only` in zahteva namestitev iz Gita. Če ste kodo že prenesli sami, zaženite `bash bin/deploy.sh`. Skripta začasno ustavi aktivne časovnike BIMoblaka, počaka na tekoča opravila, namesti odvisnosti, izvede migracije, počisti predpomnilnike, ponovno naloži PHP in preveri odziv `/login` na `App.fullBaseUrl`.

Po uspehu skripta znova zažene enote, ki jih je ustavila, ter omogočene časovnike BIMoblaka, ki so ostali ustavljeni po prejšnji napaki. Enako velja za ročno ustavljene časovnike, če so še vedno omogočeni. Možnost `--no-restart` pusti enote pri miru. Vse možnosti izpiše `bash bin/deploy.sh --help`.

### Preverjanje namestitve

```bash
cd /var/www/bimoblak.com
sudo -u www-data php bin/cake.php smoke_check
```

Ukaz preveri aplikacijo in pet parov časovnikov ter servisov BIMoblaka. Za samostojen pregled opravil uporabite `bin/cake smoke_check --scope systemd`. Pri preimenovanih enotah dodajte `--unit-prefix IME`. Pregled samo bere stanje. Na sistemih brez systemd izpiše opozorilo.

Skripta za nadgradnjo po migracijah in čiščenju predpomnilnikov preveri aplikacijo (`--scope app`), vključno s stolpci za BIMcomposites in BIMquants ter nastavitvami map Synology. Opravila preveri po ponovnem zagonu časovnikov. `WARN` je opozorilo, pri `FAIL` se skripta konča z napako. Možnost `--no-smoke` izpusti oba pregleda, `--no-check` pa samo preverjanje HTTP. Za [ponastavitev pravic na Ubuntuju](docs/Ubuntu.md#13-ponastavitev-pravic-in-preverjanje-namestitve) kot lastnik kode zaženite `bash bin/reset-permissions.sh`.

Testna pošta in obvestila CDE uporabljajo istega pošiljatelja. V `config/app_local.php` nastavite en naslov v `Email.default.from`. Če naslova v tej datoteki ne nastavite, osnovna konfiguracija prebere `MAIL_FROM`.

```php
'Email' => [
    'default' => ['transport' => 'default', 'from' => ['info@domena.si' => 'BIMoblak']],
],
```

Za preizkus pošte zamenjajte naslov v spodnjem ukazu s svojim. Ukaz pošlje eno sporočilo. Čakajoča obvestila ostanejo v vrsti. Prejem preverite v nabiralniku.

```bash
sudo -u www-data php bin/cake.php send test email ime@domena.si
```

### Strežnik

- **HTTPS:** `App.fullBaseUrl` nastavite na javni naslov `https://…`. Piškotki so potem označeni kot varni.
- **Posrednik (proxy):** če HTTPS zaključi posrednik, njegov točni naslov IP vpišite v `TRUSTED_PROXIES` (več naslovov ločite z vejico) ali `App.trustedProxies`. Brez tega aplikacija vidi le naslov posrednika. Omejitev prijav bi veljala za vse uporabnike skupaj, agent NAS pa bi dobil odgovor 403. Posrednik mora naslov odjemalca dodati v `X-Forwarded-For` in nastaviti `X-Forwarded-Proto`.
- **Prijava:** po 8 neuspelih poskusih za isti račun in naslov je prijava zaklenjena do 10 minut. Z enega naslova je skupaj dovoljenih 60 neuspelih poskusov (`App.loginAddressLimit`).
- **Nalaganje:** aplikacija dovoli datoteke do 256 MiB. V PHP nastavite `upload_max_filesize=256M` in `post_max_size=260M`, enako omejitev nastavite tudi v spletnem strežniku. Za nalaganje prek MCP (do 20 MB) nastavite `memory_limit` na vsaj 256M.
- **Prostor:** v `tmp/cde_files` je do 2 GiB preverjenih kopij datotek projektov. Velikost določa `Cde.cacheBytes`.

## Javne strani

Neprijavljen obiskovalec na naslovu `/` vidi predstavitev z opisom funkcij, prijavljen uporabnik pa svoje projekte. Strani so še na `/funkcije`, `/cenik`, `/namestitev` in `/zasebnost`. Predloge so v `templates/Site`, postavitev v `templates/layout/site.php`. Slog je ločen od portala v `webroot/css/site.css` in se ne prevaja. Pisava Bricolage Grotesque v `webroot/font` ima licenco OFL.

Nastavitve so v razdelku `Site` v `config/app_local.php`:

- `enabled` (`PUBLIC_SITE`): vklopi javne strani. Na svojem strežniku nastavite `false`, da naslov `/` odpre prijavo.
- `email` (`SITE_EMAIL`): naslov za naročila gostovanja. Brez njega je postopek naročila skrit.
- `operator` (`SITE_OPERATOR`): ime in naslov upravljavca na strani o zasebnosti.

## Podjetja in projekti

1. Sistemski skrbnik doda podjetje v razdelku **Podjetja**. Odpre njegove uporabnike in doda skrbnika podjetja. Sistemski skrbnik lahko upravlja vsa podjetja in njihove projekte.
2. Skrbnik podjetja v razdelku **Uporabniki** doda člane in v razdelku **Projekti** ustvari projekt. Dostop skrbnika podjetja je samodejen samo za njegovo podjetje.
3. V meniju z zobnikom odprite **Projekt in člani** in izberite **Dodaj sodelavca** in člana podjetja ali kodo zunanjega uporabnika. Kodo dobi sodelavec v **Moj račun**. Dodelite mu vlogo, faze in pri projektantu še disciplino. Tudi skrbnika drugega podjetja omejuje ta dodelitev. Odstranitev članstva odvzame dostop prek portala in MCP. Povezovanje osebnih računov DSM je omejeno na domače podjetje.
4. Skrbnik podjetja v razdelku **Shramba** izbere [ponudnika shrambe](docs/CDE.md#storage-settings) in mapo podjetja. Za [lokalno shrambo ali SMB](connector/README.md) najprej nastavite Apache in zaženite `bin/cake connector_server`. Vsako podjetje ima svojo povezavo. Nato pri projektu izberite **Ustvari mapo CDE** ali **Poveži obstoječo mapo**. Strežnik preverite z ukazom [`cde check_storage`](docs/CDE.md#check-the-storage-server). Preverite [navodila za CDE](docs/CDE.md) in [pravice NAS](nas/README.md).
5. Seznam **Projekti** privzeto prikazuje samo aktivne projekte. Skrbnik lahko ob projektu izbere **Upravljaj** in nato **Arhiviraj projekt**. Člani v zavihku **Arhiv** ohranijo dostop do dokumentacije za branje. Skrbnik lahko tam prek **Upravljaj** projekt ponovno aktivira.
6. Za trajni izbris izberite **Upravljaj** in **Izbriši projekt** ter vpišite oznako projekta. Brisanje odstrani članstva, register dokumentov, zgodovino revizij, komentarje in dnevnik dejavnosti iz BIMoblaka. Datoteke v zunanji shrambi se ohranijo.
7. Deaktiviranje podjetja onemogoči prijavo njegovih uporabnikov in skrije njegove projekte. Članstva se ohranijo za ponovno aktiviranje.

### Pregled projekta

Povezava »Pregled projekta« odpre vse dostopne faze na naslovu `/projects/overview/{id}`. Za prikaz posamezne faze dodajte na primer `?stage=DPP`. Stare povezave s parametrom `tab=overview` ohranijo izbiro faze.

Pregled šteje vsak viden dokument enkrat v posamezni kategoriji. Dokument je lahko hkrati v skupni rabi in objavljen. Odprte naloge so združene po revizijah. Skrbniki, ki lahko upravljajo člane projekta, vidijo celotno ekipo, ostali pa svojo dodelitev. Navodila za registracijo so v registru dokumentov.

## Preverjanje kolizij v modelih IFC

V predogledu IFC ali IFCZIP v razdelku **Modeli** označite modele za primerjavo in kliknite **Preveri kolizije**. Izberite zadetek za ogled preseka v 3D ali prenesite seznam s **Izvozi CSV**. [Obseg pregleda, nastavitve in omejitve](docs/IFC.md).

## BIMcomposites

V registru lahko povežete seznam konstrukcij iz BIMcomposites. Vsaka izdaja postane nova revizija istega dokumenta brez izvoza datotek na NAS. [Nastavitev povezave in navodila za uporabo](docs/BIMcomposites.md).

## MCP

Za OAuth nastavite `App.fullBaseUrl` na zunanji naslov aplikacije HTTPS brez zaključne poševnice. Lokalna privzeta vrednost je `http://127.0.0.1:8765`. Ukaz `php bin/cake.php oauth_keys` zaženite enkrat ob namestitvi. Datoteko `config/oauth_local.php` varno shranite, omejite branje in jo izključite iz repozitorija. V odjemalcu izberite OAuth in naslov aplikacije s potjo `/mcp`. Dovoljenja potrdite ob prijavi in povezave upravljajte v razdelku **Moj račun**.

Za ročno povezavo v razdelku **Moj račun** ustvarite osebni žeton za branje ali branje in pisanje. Velja 90 dni. V bazi je shranjen njegov izvleček. Odjemalec pošlje zahtevo POST na `/mcp` z glavo `Authorization: Bearer <žeton>` in vsebino JSON-RPC. Strežnik podpira odjemalce brez brskalniške glave Origin. Pišoča orodja privzeto vrnejo predogled. [Seznam orodij in potek dela](docs/MCP.md).

## CDE scheduled tasks

Vzorci enot za systemd so v `config/systemd`. Prilagodite poti in uporabnika strežnika. Vsako minuto zaženite `php bin/cake.php cde scan` in `php bin/cake.php cde notify`. Za pošto nastavite `App.fullBaseUrl`, `Email.default.from` in `EmailTransport`. Vsako minuto zaženite tudi `php bin/cake.php cde verify --requested`, ki izvede preverjanja, zahtevana v portalu. Ponoči zaženite `php bin/cake.php cde verify` in `php bin/cake.php cleanup`. Zadnji pobriše potekle povezave OAuth in MCP ter stare datoteke predpomnilnika. Sinhronizacijo pravic SMB vklopite ločeno na NAS.

## Razvoj

[Predlog povezave z Archicadom](docs/Archicad.md) opisuje dodatek za oddajo načrtov, povezovanje revizij in paketov izdaj ter prenos pripomb v Archicad.

`composer cs` preveri slog CakePHP v mapah `src`, `templates` in `tests`. `composer stan` izvede PHPStan na ravni 5 za `src`.

Slovenski prevodi so v `resources/locales/sl_SI/default.po`. Po spremembi prevodov osvežite predpomnilnik z `php bin/cake.php cache clear _cake_translations_`.

`composer test` zažene teste PHP z ločeno bazo SQLite v pomnilniku in simuliranim File Station. `npm ci` in `npm test` preverita IFC, Markdown in anotacije. Za ponovno gradnjo uporabite `npm run build:ifc`, `npm run build:markdown`, `npm run build:review` in `npm run build:css`. Prevedena sredstva so že vključena.

## Licenca

BIMoblak je na voljo pod [licenco MIT](LICENSE).
