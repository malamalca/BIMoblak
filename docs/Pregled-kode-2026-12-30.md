# Pregled kode BIMoblak

Datum pregleda: 30. 12. 2026, stanje približno ob 16.30. Popravki so bili izvedeni isti dan po pregledu. Opisi ugotovitev spodaj veljajo za stanje pred popravki.

> **Koda se je med pregledom spreminjala.** Med 16.27 in 16.31 je drug postopek ali oseba urejala predloge, `src`, prevode in teste. Številke vrstic ustrezajo stanju ob 16.30 in se lahko zamaknejo. Pri iskanju se opri na ime metode.

## Stanje popravkov

| Št. | Stanje | Kaj je narejeno |
|---|---|---|
| P1 | Urejeno | Preverjene kopije so v `tmp/cde_files` (`src/Lib/FileCache.php`). Branje po kosih prenese datoteko z NAS enkrat, pravice preveri ob vsakem klicu. Dnevnik zabeleži branje, ne vsakega kosa. |
| P2 | Urejeno | Seja se sprosti takoj po preverjanju dostopa (`PortalController::openProject`). |
| P3 | Urejeno | Nepričakovane napake MCP, sinhronizacije, File Station in ukazov so v dnevniku. |
| P4 | Urejeno | Omejitev šteje pred preverjanjem gesla, ločeno po računu in po naslovu. Naslov posrednika določa `App.trustedProxies`. |
| P5 | Delno | Oddaja in kopiranje v drugo fazo prenašata pred transakcijo. V transakciji oddaje ostane samo premik že preverjene kopije. Pri umiku je preverjanje pred zaklepom. **Izdaja (`Workflow::release`) namenoma še vedno prenaša pod zaklepom dokumenta.** Brez njega bi lahko sočasni izdaji pustili vsebino ene in kazalec druge. |
| P6 | Urejeno | Gumb in orodje MCP preverjanje uvrstita v vrsto, izvede ga `cde verify --requested`. |
| P7 | Urejeno | Nalaganje prek MCP je omejeno na 20 MB, prevelika zahteva je zavrnjena pred branjem JSON. |
| O1 | Urejeno | Števec se ustavi pri 100 in prikaže »99+«. |
| O2 | Delno | Seznami prikažejo po 100 vrstic, arhiv v SQL izloči trenutne izdaje. Filtri iščejo po oddanih metapodatkih in pravicah, zato se vrstice faze še vedno preberejo iz baze. |
| O3 | Urejeno | Števec pripomb se znova izračuna šele po spremembi. |
| O4 | Urejeno | Do 50 referenčnih revizij in iskanje po vseh. Izvorni dokumenti so v SQL omejeni na stroko. |
| O5 | Delno | Stanje filtrira SQL, povzetki se sestavijo samo za prikazano stran. Skupno število še vedno zahteva branje vseh ustreznih vrstic. |
| O6 | Urejeno | Struktura tabel je v produkciji v predpomnilniku. Po migraciji je treba zagnati `cache clear_all`. |
| O7 | Urejeno | Metapodatki za sličice veljajo 30 sekund. |
| O8 | Urejeno | Zaščitene revizije in javne povezave podpirajo `Range`. Prvi prenos še vedno počaka na celo datoteko, ker se pred pošiljanjem preveri kontrolna vsota. |
| O9 | Urejeno | Razmik med poskusi se podaljšuje od 1 do 60 minut. |
| M1 | Urejeno | Nov ukaz `cleanup` in časovnik. |
| M2 | Urejeno | 60 prenosov na povezavo in naslov v 10 minutah. |
| M3, M4, M5 | Urejeno | Varni piškotki, varnostne glave s CSP in HTTPS za zaupanja vrednim posrednikom. |
| M6 | **Čaka na skrbnika** | `App.fullBaseUrl` mora vpisati skrbnik. |
| M7 | Dokumentirano | Zahtevane nastavitve PHP so v `README.md`. Strežnika nisem spreminjal. |
| M8 | Urejeno | Paket ZIP je sestavljen znova in primerjan z izvornimi datotekami. |
| M9 | Urejeno | Zadnja uporaba se zapiše največ enkrat na uro in je vidna v razdelku Moj račun. |
| M10 | Urejeno | Migracija doda pet tujih ključev. Če najde osirotele zapise, se ustavi in ničesar ne pobriše. |
| M11 | Urejeno | Ikona strani je dodana, pričakovane napake 403, 404 in 405 se ne zapisujejo. |
| M12 | Urejeno | Testi pišejo v `logs/test-*.log`. Velika datoteka je razdeljena na sedem razredov. |
| M13 | Urejeno zunaj teh popravkov | Nastavitve in opise je med pregledom dopolnil nekdo drug. PHPStan zdaj ne javi napak. |
| M14 | Delno | Repozitorij git je med popravki ustvaril skrbnik. Prva objava že vsebuje popravke kode, stanja pred njimi v zgodovini ni. Ostanki v `tmp` niso izbrisani, git jih ne spremlja. |
| Vprašanje 1 | Urejeno | Strežnik avtorju pri neodvisnem pregledu zavrne vse odločitve in pripombe. |
| Vprašanje 2 | **Čaka na odločitev** | Ponastavitev gesla zunanjih sodelavcev ni spremenjena. |

**Dodatna ugotovitev.** Predloge so nalagale PDF.js iz `webroot/js/vendor/pdfjs`, ki je manjkal, zato pregledovalnik PDF ni deloval. V prvem pregledu tega nisem opazil. Knjižnica (Apache 2.0) je kopirana iz sosednjega projekta `arhint4`.

### Pred uporabo popravkov

1. Naredi varnostno kopijo baze in zaženi `php bin/cake.php migrations migrate`. Tri nove migracije dodajo stolpce `verify_requested`, `read_failures` in `retry_at` ter tuje ključe. Brez njih gumb »Preveri datoteke« ne deluje.
2. Zaženi `php bin/cake.php cache clear_all`.
3. Na strežniku vklopi časovnika `bimoblak-cde-verify-requested` in `bimoblak-cleanup`. Brez prvega zahtevana preverjanja čakajo na nočni zagon.
4. Vpiši `App.fullBaseUrl` in po potrebi `App.trustedProxies`.

### Preverjanje popravkov

| Preverjanje | Rezultat |
|---|---|
| PHPUnit, SQLite | 104 testi uspešni, od tega 17 novih |
| PHPUnit, začasna MariaDB 10.4 z vsemi migracijami | 104 testi uspešni |
| PHPStan, raven 5 | brez napak |
| PHPCS | brez napak, eno opozorilo (namerno utišan `unlink`) |
| Agent NAS, IFC | 13 testov in `npm test` uspešni |
| Brskalnik z lažnim NAS | prijava, PDF, IFC, seznam datotek, zahteva za preverjanje in odjava delujejo s CSP |
| Prenos datoteke 40 MB | cel in delni prenos se ujemata z izvirnikom |

Ni preverjeno: pravi Synology NAS, PHP 8.4, prava baza, posrednik HTTPS in obremenitev z velikim projektom. Pred objavo na pravem NAS preizkusi oddajo revizije, ker zdaj uporablja mapo `_STAGING` in premik.

## Povzetek

Osnova je dobra. Pri pregledu nisem našel poti, po kateri bi uporabnik prišel do datotek tujega projekta, faze ali stroke. Glavne težave so zmogljivost pri velikih datotekah, čakanje na NAS in napake, ki ne pustijo sledi v dnevniku.

Najprej predlagam:

1. **P1:** branje datoteke prek MCP za vsak kos znova prenese celo datoteko z NAS.
2. **P2:** počasen prenos blokira vse druge zahteve istega uporabnika.
3. **P3:** nepričakovane napake MCP, sinhronizacije in ukazov se ne zapišejo v dnevnik.
4. **P4:** omejitev prijav je mogoče obiti, za posrednikom (proxy) pa tudi zlorabiti za zaklep računa.

Oznake dokazov:

- **izmerjeno**: preverjeno z zagonom,
- **iz kode**: izhaja iz branja kode, v delujoči aplikaciji ni bilo ponovljeno.

## Pomembnejše ugotovitve

### P1. Branje prek MCP za vsak kos prenese celo datoteko

- **Kje:** `src/Mcp/FileToolsTrait.php:91` (`readFile`), omejitev dolžine v `src/Event/CdeMcpEvents.php:54`
- **Dokaz:** iz kode, število klicev je izračunano

Orodji `read_cde_file` in `read_cde_revision` vrneta privzeto 24 KiB in največ 48 KiB na klic. Vsak klic se prijavi v NAS, prenese celo datoteko, izračuna SHA-256, vrne kos in zapiše vrstico v dnevnik aktivnosti. Pri PDF vsakič znova izlušči besedilo vseh strani.

Datoteka s 100 MiB zahteva najmanj 2134 klicev, torej približno 208 GiB prometa z NAS in 2134 vrstic v dnevniku.

**Predlog:** preverjeno datoteko začasno shrani v predpomnilnik po kontrolni vsoti in naslednje kose beri od tam. Pravice preveri ob vsakem klicu. V dnevnik zapiši samo prvi kos (`offset = 0`).

### P2. Dolga zahteva blokira druge zahteve istega uporabnika

- **Kje:** `config/app.php:136` (`Session`), `src/Authenticator/AccountAuthenticator.php`, `src/Controller/FilesController.php`
- **Dokaz:** iz kode

Seje so v datotekah PHP, ki med odprto sejo ostanejo zaklenjene. Aplikacija seje nikjer ne zapre predčasno. CakePHP jo zapre šele po koncu krmilnika, ta pa pred tem prenese celo datoteko z NAS. Med prenosom velikega modela zato čakajo vsi drugi zavihki in sličice istega uporabnika.

**Predlog:** v dejanjih za prenos in predogled po preverjanju pravic pokliči `$this->request->getSession()->close()`. Pazi na poti, ki ob napaki uporabijo `Flash`, ker ta potrebuje sejo. Druga možnost je hramba sej, ki ne zaklepa.

### P3. Nepričakovane napake izginejo brez sledi

- **Dokaz:** iz kode

| Mesto | Kaj se zgodi |
|---|---|
| `src/Mcp/CdeTool.php:204` (`execute`) | Vsak `Throwable` postane splošno sporočilo. Izvirna izjema je priložena, a je `McpController::call` ne zapiše. |
| `src/Controller/SyncController.php:57` (`exchange`) | Vsaka napaka postane 503, brez zapisa. |
| `src/Lib/FileStation.php:60` (`run`) | Napaka povezave se zamenja s splošno, brez izvirne izjeme (`previous`). |
| `src/Command/ScanCommand.php:63` | Izpiše le »Scan failed«. |
| `src/Command/NotifyCommand.php:70` | Izpiše le razred izjeme. |

Napaka v bazi, potekel certifikat NAS in programska napaka so za skrbnika videti enako.

**Predlog:** izjemo na teh mestih zapiši z `Log::error()`, uporabniku pa še naprej vrni splošno sporočilo. Pri File Station ne zapisuj parametrov zahteve, ker vsebujejo geslo in oznako seje.

### P4. Omejitev prijav je pomanjkljiva

- **Kje:** `src/Controller/UsersController.php:30` (`login`), podobno `src/Controller/OAuthController.php:113` (`registrationAllowed`)
- **Dokaz:** iz kode

- Števec velja za par IP in e-naslov. Napadalec lahko z enega naslova preizkuša isto geslo na poljubno mnogo računih.
- Branje in pisanje števca nista atomarna, zato sočasni poskusi presežejo mejo osmih.
- Pri neobstoječem e-naslovu se geslo ne preverja, zato je odgovor hitrejši in razkrije, kateri računi obstajajo. Razlike nisem izmeril.
- Aplikacija nikjer ne nastavi `trustProxy`. Za posrednikom imajo vsi uporabniki isti IP, zato lahko kdor koli z osmimi napačnimi poskusi za deset minut zaklene znan račun. Omejitev registracij OAuth (privzeto 20 na uro) si takrat delijo vsi.

**Predlog:** dodaj ločen števec za IP in uporabi atomarno povečevanje. Pri neznanem računu preveri nadomestno zgoščeno vrednost. Za posrednikom nastavi `trustProxy` in seznam zaupanja vrednih naslovov.

### P5. Prenosi z NAS potekajo znotraj transakcije

- **Kje:** `src/Lib/Workflow.php` (`carry`, vrstica 92; `submit`, 222; `release`, 385), `src/Lib/Review.php:143` (`withdraw`)
- **Dokaz:** iz kode

Nalaganje, premik in ponovno preverjanje kopije tečejo med odprto transakcijo. Vrstica dokumenta ostane zaklenjena ves čas prenosa, ki lahko zajema do 256 MiB. Druge spremembe istega dokumenta čakajo in lahko presežejo `innodb_lock_wait_timeout` (v MySQL privzeto 50 s).

Vrstni red je nameren, ker preprečuje dvojno številko revizije. Preprosta prestavitev prenosa iz transakcije bi to zaščito pokvarila.

**Predlog:** najprej izmeri trajanje pri največjih datotekah. Če je težava resnična, v kratki transakciji rezerviraj številko, prenesi datoteko in revizijo potrdi v drugi kratki transakciji. Za prekinjene rezervacije je potrebno čiščenje.

### P6. Preverjanje celovitosti teče v spletni zahtevi

- **Kje:** `src/Controller/ProjectsController.php:411` (`verify`), orodje MCP `verify_cde_storage` v `src/Mcp/SettingsToolsTrait.php`
- **Dokaz:** iz kode

Gumb »Preveri datoteke« prenese in zgosti vsako revizijo ter vsako trenutno izdajo projekta. Nočna storitev ima za isto delo dovoljene štiri ure (`TimeoutStartSec=14400`). V brskalniku bo večji projekt presegel časovno omejitev, poročilo pa se ne bo shranilo.

**Predlog:** uporabi enak vzorec kot pri pregledu izvozov: gumb shrani zahtevo, izvede jo ukaz `cde verify`.

### P7. Nalaganje prek MCP lahko porabi ves pomnilnik

- **Kje:** `src/Mcp/FileToolsTrait.php:189` (`workingFile`), `src/Controller/McpController.php:71`
- **Dokaz:** izmerjeno na posnemanih korakih, ne s pravim klicem

Datoteka pride kot base64 v JSON in je v celoti v pomnilniku. Dovoljena je velikost do 256 MiB.

| Velikost datoteke | Najmanjša poraba pomnilnika |
|---|---|
| 20 MB | 86 MB |
| 50 MB | 206 MB |
| 64 MB | 260 MB |
| 100 MB | 404 MB |

V aplikaciji je poraba še višja, ker se JSON razčleni dvakrat. Pri `memory_limit` 256M se zahteva zato prekine že pri datotekah pod 64 MB.

**Predlog:** za MCP določi ločeno, precej nižjo mejo (na primer 20 MB) in jo navedi v opisu orodja.

## Optimizacije

Vpliva na velikih projektih nisem meril. Vse izhaja iz kode.

| Št. | Kje | Težava | Predlog |
|---|---|---|---|
| O1 | `src/Controller/PortalController.php:54` (`beforeRender`) | Vsaka stran projekta naloži vsa neprebrana obvestila z revizijami in dokumenti, brez omejitve. | Omeji na primer na 100 in prikaži »99+«. |
| O2 | `src/Controller/StageViewTrait.php:72` (`stageData`) | Zavihki `archive`, `activity` in `catalog` naložijo celotno zgodovino faze brez strani. | Ostranjevanje v SQL. |
| O3 | `src/Controller/StageViewTrait.php:123` (`annotationList`) | Števec pripomb na vsakem zavihku znova prebere pripombe vseh faz. | Štetje v SQL ali kratek predpomnilnik. |
| O4 | `src/Lib/ProjectAccessTrait.php:207` (`references`), `:176` (`relatedFiles`) | Kartica dokumenta naloži vse izdane revizije projekta in vse dokumente faze. | Izbirnik z iskanjem in omejenim številom zadetkov. |
| O5 | `src/Mcp/Workspace.php:191` (`catalog`) | Orodji MCP za sezname sestavita vse vrstice in stran izrežeta šele v PHP. | Omejitev prenesi v poizvedbo, kjer pravice to dovoljujejo. |
| O6 | `config/app.php:102` | `cacheMetadata` je `false`, zato se strukture tabel berejo iz baze ob vsaki zahtevi. | V produkciji vklopi in ob migraciji počisti predpomnilnik. |
| O7 | `src/Controller/FilesController.php:112` (`download`) | Sličica delovne datoteke zahteva prijavo in metapodatke NAS, tudi ko je že v predpomnilniku. | Kratkotrajen predpomnilnik metapodatkov. |
| O8 | `src/Lib/FileStation.php:471` (`download`) | Odgovor se začne šele, ko je cela datoteka na strežniku. Prekinjenega prenosa ni mogoče nadaljevati (ni `Range`). | Predpomnilnik zaščitenih revizij po kontrolni vsoti, nato `Range`. Uporabi ga tudi za P1. |
| O9 | `src/Lib/Register.php:409` (`scan`) | Datoteka, ki je ni mogoče prebrati, se poskusi prenesti ob vsakem pregledu, torej vsako minuto. | Postopno podaljševanje razmika med poskusi. |

## Manjše ugotovitve

| Št. | Kje | Ugotovitev in predlog |
|---|---|---|
| M1 | Tabele `oauth_tokens`, `mcp_grants`, `mcp_clients`, `mcp_tokens` | Potekli zapisi se nikoli ne pobrišejo. Registracija odjemalca OAuth je javna, zato lahko tabela raste brez prijave. Dodaj ukaz za čiščenje. Uporabljene žetone ohrani, dokler velja povezava, ker z njimi zaznavaš ponovno uporabo. |
| M2 | `src/Controller/LinksController.php:58` | Javna povezava nima omejitve števila prenosov. Vsak klic prenese datoteko z NAS in zapiše vrstico v dnevnik. Dodaj omejitev na povezavo in IP. |
| M3 | `src/Application.php:48` | Piškotek CSRF nima oznake `Secure`. Piškotek seje jo dobi samodejno le, če PHP zazna HTTPS. V produkciji obe nastavi izrecno. |
| M4 | `src/Application.php` (`middleware`) | Strani nimajo glav `Content-Security-Policy`, `X-Frame-Options`, `Strict-Transport-Security` in splošnega `nosniff`. Izmerjeno na lokalni strani za prijavo. Brez zaščite pred okvirji je izpostavljena tudi stran za potrditev dostopa OAuth, razen če jo ščiti spletni strežnik. |
| M5 | `src/Controller/SyncController.php:39` | Zahteva HTTPS. Če ga zaključi posrednik in PHP tega ne ve, agent NAS dobi 403. Rešitev je ista kot pri P4. |
| M6 | `config/app_local.php`, `src/Service/OAuthService.php:73` | Lokalno `App.fullBaseUrl` ni nastavljen. `cde notify` se zato ustavi, OAuth pa uporablja `http://127.0.0.1:8765`. Pred namestitvijo nastavi javni naslov HTTPS. |
| M7 | PHP v ukazni vrstici | `upload_max_filesize` je 2M in `post_max_size` 8M, aplikacija pa dovoljuje 256 MiB. Preveri nastavitvi spletnega PHP. |
| M8 | `nas/Cde-Synology-Sync.zip` | Paket vsebuje starejši `cde_sync.py` od tistega v mapi. Razlika je le naslov `/cde/sync/exchange`, ki še deluje prek združljivostne poti. Paket sestavi znova. |
| M9 | `mcp_grants.last_used` | Stolpec se nikoli ne zapiše. Uporabnik ne vidi, katera povezava je v rabi. Zapisuj ga največ enkrat na uro ali ga odstrani. |
| M10 | Migracije `cde_*` | `project_id` v `cde_spaces`, `cde_entries`, `cde_documents`, `cde_activity_logs` in `cde_stage_links` nima tujega ključa. Baza ne prepreči osirotelih zapisov. |
| M11 | `config/app.php:63` | `skipLog` je prazen, zato se pričakovane napake 403 in 404 zapisujejo s celotno sledjo klicev. V `error.log` je 11 od zabeleženih napak manjkajoči `favicon.ico`. Dodaj ikono in izloči pričakovane izjeme. |
| M12 | `tests` | Testi pišejo v običajni `logs/cli-error.log` (2,6 MB). `DocumentsControllerTest.php` je ena zelo velika datoteka. Smiselni sta ločen dnevnik in delitev po področjih. |
| M13 | `phpstan.neon` | PHPStan javi 1045 napak, od tega 1028 zaradi nepoznanih lastnosti, metod in funkcije `__d`. Prave napake se v tem izgubijo. Dodaj funkcije CakePHP, razširitev za CakePHP in opise lastnosti entitet. |
| M14 | Korenska mapa | Mapa ni repozitorij git, čeprav ima `.gitignore`. Brez zgodovine sprememb ni mogoče varno razveljaviti. V `tmp` so ostale kopije `.bak` in `login-check.png`. |

## Vprašanja za odločitev

1. **Neodvisni pregled.** Ob vklopljeni možnosti vmesnik avtorju skrije odločanje. Strežnik (`decideReview`, `src/Lib/ProjectActionsTrait.php:288`) mu vseeno dovoli lastno revizijo vrniti, zavrniti ali komentirati z neposredno zahtevo ali prek MCP. Odobritev in objava sta pravilno blokirani. Dokumentacija obljublja samo slednje. Ali naj strežnik zavrne tudi ostalo?
2. **Gesla zunanjih sodelavcev.** Skrbnik podjetja lahko ponastavi geslo svojega člana in tako pride do projektov drugih podjetij, kjer ta sodeluje. Ali je to sprejemljivo? Druga možnost je ponastavitev prek e-pošte.

## Izvedena preverjanja pred popravki

| Preverjanje | Rezultat |
|---|---|
| PHPUnit, PHP 8.5.8, SQLite, zadnji zagon ob 16.30 | 87 testov, vsi uspešni. Ob 16.28 je med zunanjim urejanjem začasno padel `AccessTest::testAdministration` zaradi preloma vrstice v predlogi. |
| Testi agenta NAS | 13 uspešnih |
| `npm test` (IFC) | uspešno |
| Sintaksa PHP | brez napak |
| `composer audit`, `npm audit` | brez znanih ranljivosti |
| `composer validate` | veljavno, manjka le podatek o licenci |
| PHPStan, raven 5, ob 16.27 | 1045 napak, skoraj vse zaradi nastavitev (M13) |
| PHPCS, ob 16.27 | 97 napak in 5 opozoril, večinoma manjkajoči opisi metod |

Kot ustrezno sem ocenil: omejitev dostopa na projekt, fazo in stroko, preverjanje poti datotek, zaščito pred sočasnimi spremembami, PKCE in enkratno uporabo žetonov OAuth, preklic sej in žetonov ob menjavi gesla ter umik izdaje ob izpadu NAS.

## Česa prvi pregled ni pokrival

- Delovanja s pravim Synology NAS, MySQL ali MariaDB in PHP 8.4.
- Uporabe v brskalniku z prijavljenim uporabnikom in obremenitve z velikimi projekti.
- Podrobnega branja `annotations.js`, `pdf.js`, `media.js` in pregledovalnika IFC. V datotekah `webroot/js/*.js` sem preveril le nevarno vstavljanje HTML in ga nisem našel.
- Vsake predloge posebej. Izpis brez `h()` sem iskal samodejno in v najdenih vrsticah nisem opazil neposrednega izpisa uporabniškega besedila.
- Ponovnega preverjanja vseh popravkov iz [prejšnjega pregleda](Pregled%20vtičnika%20CDE.md).

## Predlagani vrstni red

1. P3 in M14. Sta majhna in olajšata vse nadaljnje delo.
2. P1 in P2, ker ju uporabniki najprej občutijo.
3. P4 z M3, M4, M5, M6 in M7, pred objavo na javnem naslovu.
4. P6, P7 in M1.
5. P5 in optimizacije O1 do O9 po meritvi na resničnem projektu.
