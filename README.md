# BIMoblak

Samostojna aplikacija CakePHP 5.4 za vodenje projektov in skupno podatkovno okolje. Podatki o projektih, uporabnikih in revizijah so v MySQL ali MariaDB. Projektne datoteke ostanejo na Synology File Station.

## Namestitev

Uporabite PHP 8.4 ali novejši z OpenSSL in PDO MySQL, Composer in za predoglede PDF še Poppler (pdftoppm in pdftotext). Za teste vključite PDO SQLite. Spletni strežnik usmerite v mapo `webroot`. Samo mapi `tmp` in `logs` potrebujeta pravico pisanja. V produkciji uporabite HTTPS. Posredujte glavo Authorization za MCP.

Za novo namestitev ustvarite namensko bazo `bimoblak` s kodiranjem `utf8mb4`, primerjavo `utf8mb4_unicode_ci` in ločenim uporabnikom. Kopirajte `config/app_local.example.php` v `config/app_local.php`. Nastavite geslo in enkrat ustvarite stalno naključno sol z ukazom `php -r "echo bin2hex(random_bytes(48));"`. Sprememba soli razveljavi javne povezave.

```sh
composer install
php bin/cake.php migrations migrate
php bin/cake.php oauth_keys
php bin/cake.php admin skrbnik@example.com "Ime Priimek"
```

Zadnji ukaz ustvari prvega sistemskega skrbnika in enkrat izpiše začetno geslo. Po prijavi ga spremenite v razdelku **Moj račun**. Novo geslo mora vsebovati najmanj 8 znakov, vsaj eno veliko črko in eno številko. Prijava je na `/login`.

## Podjetja in projekti

1. Sistemski skrbnik doda podjetje v razdelku **Podjetja**. Odpre njegove uporabnike in doda skrbnika podjetja. Sistemski skrbnik lahko upravlja vsa podjetja in njihove projekte.
2. Skrbnik podjetja v razdelku **Uporabniki** doda člane in v razdelku **Projekti** ustvari projekt. Dostop skrbnika podjetja je samodejen samo za njegovo podjetje.
3. V meniju z zobnikom odprite **Projekt in člani** in izberite **Dodaj sodelavca** in člana podjetja ali kodo zunanjega uporabnika. Kodo dobi sodelavec v **Moj račun**. Dodelite mu vlogo, faze in pri projektantu še disciplino. Tudi skrbnika drugega podjetja omejuje ta dodelitev. Odstranitev članstva odvzame dostop prek portala in MCP. Povezovanje osebnih računov DSM je omejeno na domače podjetje.
4. Za delo z datotekami nastavite File Station in za vsako podjetje ločeno nepokrivajočo se korensko mapo v `Cde.roots`, vezano na UUID iz seznama podjetij. Izberite **Ustvari mapo CDE** ali **Poveži obstoječo mapo**. Preverite [navodila za CDE](docs/CDE.md) in [pravice NAS](nas/README.md).
5. Arhiviran projekt ostane na voljo za branje. Deaktiviranje podjetja onemogoči prijavo njegovih uporabnikov in skrije njegove projekte. Članstva se ohranijo za ponovno aktiviranje.

### Pregled projekta

Povezava »Pregled projekta« odpre vse dostopne faze na naslovu `/projects/overview/{id}`. Za prikaz posamezne faze dodajte na primer `?stage=DPP`. Stare povezave s parametrom `tab=overview` ohranijo izbiro faze.

Pregled šteje vsak viden dokument enkrat v posamezni kategoriji. Dokument je lahko hkrati v skupni rabi in objavljen. Odprte naloge so združene po revizijah. Skrbniki, ki lahko upravljajo člane projekta, vidijo celotno ekipo, ostali pa svojo dodelitev. Navodila za registracijo so v registru dokumentov.

## MCP

Za OAuth nastavite `App.fullBaseUrl` na zunanji naslov aplikacije HTTPS brez zaključne poševnice. Lokalna privzeta vrednost je `http://127.0.0.1:8765`. Ukaz `php bin/cake.php oauth_keys` zaženite enkrat ob namestitvi. Datoteko `config/oauth_local.php` varno shranite, omejite branje in jo izključite iz repozitorija. V odjemalcu izberite OAuth in naslov aplikacije s potjo `/mcp`. Dovoljenja potrdite ob prijavi in povezave upravljajte v razdelku **Moj račun**.

Za ročno povezavo v razdelku **Moj račun** ustvarite osebni žeton za branje ali branje in pisanje. Velja 90 dni. V bazi je shranjen njegov izvleček. Odjemalec pošlje zahtevo POST na `/mcp` z glavo `Authorization: Bearer <žeton>` in vsebino JSON-RPC. Strežnik podpira odjemalce brez brskalniške glave Origin. Pišoča orodja privzeto vrnejo predogled. [Seznam orodij in potek dela](docs/MCP.md).

## CDE scheduled tasks

Vzorci enot za systemd so v `config/systemd`. Prilagodite poti in uporabnika strežnika. Vsako minuto zaženite `php bin/cake.php cde scan` in `php bin/cake.php cde notify`. Za pošto nastavite `App.fullBaseUrl`, `App.fromEmail` in `EmailTransport`. Ponoči zaženite `php bin/cake.php cde verify`. Sinhronizacijo pravic SMB vklopite ločeno na NAS.

## Razvoj

`composer cs` preveri slog CakePHP v mapah `src`, `templates` in `tests`. `composer stan` izvede PHPStan na ravni 5 za `src`.

Slovenski prevodi so v `resources/locales/sl_SI/default.po`. Po spremembi prevodov osvežite predpomnilnik z `php bin/cake.php cache clear _cake_translations_`.

`composer test` zažene teste PHP z ločeno bazo SQLite v pomnilniku in simuliranim File Station. `npm ci` in `npm test` preverita IFC. Za ponovno gradnjo uporabite `npm run build:ifc` in `npm run build:css`. Prevedena sredstva so že vključena.
