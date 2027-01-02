# BIMoblak Connector

Connector omogoča delo z lokalno ali omrežno mapo SMB. Računalnik sam vzpostavi povezavo WSS s portalom. Za vsako datoteko odpre ločen prenos HTTPS z enkratnim ključem. SMB ostane v lokalnem omrežju podjetja. PHP lahko med delom ustvari začasno kopijo in uporablja obstoječi predpomnilnik CDE.

## Strežnik Apache in CakePHP

1. Namestite odvisnosti iz repozitorija z **composer install**. Obstoječa tabela **company_storages** že hrani podatke o povezavi. Dodatne migracije za Connector ni.
2. V konfiguraciji CakePHP nastavite **App.fullBaseUrl** na javni naslov HTTPS. Portal, opravila CLI in strežnik WebSocket morajo uporabljati isti **Security.salt** in ista vrata RPC.
3. Na Apacheju 2.4.47 ali novejšem vključite modula **mod_proxy** in **mod_proxy_http**. V obstoječi VirtualHost za HTTPS pred splošna pravila ProxyPass vključite [connector.conf](../config/apache/connector.conf). Za namestitev v podmapi dodajte predpono samo na javni strani ProxyPass in v Location, na primer **/bimoblak/connector/ws**. Enako predpono uporabite v naslovu portala v Connectorju. Na notranji strani ostane **/connector/ws**.
4. Preverite nastavitev z **httpd -t** oziroma **apachectl configtest** in po uspešnem preverjanju osvežite Apache. Zagotovite veljaven certifikat in izključite predpomnjenje poti za prenos. V dnevnike ne zapisujte glave **X-Connector-Key**.
5. Iz korena projekta zaženite trajni proces. Ob posodobitvah kode ga ponovno zaženite.

```sh
php bin/cake.php connector_server
```

Pod Linuxom je na voljo [primer storitve systemd](../config/systemd/bimoblak-connector-server.service). Prilagodite uporabnika, delovno mapo in pot PHP. Pod Windows uporabite npr. razporejevalnik opravil z zagonom ob zagonu sistema in ponovnim zagonom ob napaki.

| Lokalni naslov | Namen |
| --- | --- |
| 127.0.0.1:18081 | Apache posreduje samo **/connector/ws** in **/connector/transfer** |
| 127.0.0.1:18082 | Zasebna povezava med PHP in procesom CLI. Teh vrat ne objavljajte prek Apacheja. |

Vrata spremenite s **Connector.httpPort** in **Connector.rpcPort** v konfiguraciji ali z **CONNECTOR_HTTP_PORT** in **CONNECTOR_RPC_PORT**. Uskladite pravila Apacheja. Proces mora teči na istem računalniku kot PHP. Ena instanca upravlja vse povezane naprave.

## Namestitev v podjetju

1. Kot skrbnik podjetja odprite **Shramba → Lokalna shramba (SMB)**. Prenesite namestitveni program za Windows x64 in izberite **Ustvari novo konfiguracijo**. Stran pustite odprto.
2. V namestitvenem programu preverite naslov HTTPS in prilepite ključ naprave. Ključ je prikazan samo ob nastanku. Hranite ga kot geslo.
3. Izberite obstoječo projektno mapo, npr. `D:\Projekti`, ali vnesite `\\SERVER\Projekti`. Uporabite ločeno mapo za vsako podjetje. Connector ima dostop do celotne izbrane mape. V njej ne hranite konfiguracije ali programa.
4. Po končani namestitvi se Connector zažene v ozadju s pravicami prijavljenega uporabnika. Ob vsaki prijavi ga zažene bližnjica v zagonski mapi Windows. Ob odjavi, spanju ali izklopu računalnika dostop do datotek prek portala ni na voljo.
5. V 30 minutah v istem zavihku izberite **Preveri povezavo in shrani**. V polju za mapo podjetja pustite **/Projekti** ali izberite podmapo, npr. **/Projekti/Biro**. Ime **/Projekti** je stalni vzdevek za izbrano mapo. Nastavitev se shrani po uspešnem branju.
6. Pred uporabo na pravih projektih preverite še pisanje in premike. Spodnji ukaz v korenu shrambe ustvari začasno testno mapo in jo po preverjanju počisti.

```sh
php bin/cake.php cde check_storage UUID_PODJETJA /Projekti --size 8
```

## Ikona ob uri in sprememba mape

Po namestitvi se odpre okno **BIMoblak Connector**. Pozneje ga odprete z levim klikom na ikono ob uri ali v meniju Start. Z desnim klikom prikažete stanje, nastavitve in **Izhod**. Gumb **Skrij** in križec zapreta okno, povezava ostane aktivna.

| Oznaka | Stanje |
| --- | --- |
| Zelena | Povezava WebSocket s portalom je vzpostavljena. |
| Rumena | Connector vzpostavlja povezavo. |
| Rdeča | Povezava je prekinjena ali pa zagon ni uspel. V oknu je prikazana podrobnost. |

Kazalec nad ikono prikaže stanje povezave s portalom. Dostopnost datotek v omrežni mapi preverite ločeno. Če se povezava prekine, se Connector samodejno poskusi znova povezati.

V oknu izberite **Prebrskaj** ali vpišite pot UNC. Kliknite **Shrani spremembo** in potrdite izbiro. Connector preveri dostop do nove mape, shrani pot in jo uporabi pri naslednjem opravilu. Med prenosom spremembo zavrne. Ob napaki ohrani prejšnjo nastavitev.

**Datoteke ostanejo na starem mestu.** Pred preklopom zagotovite, da nova mapa vsebuje iste projekte. Pot v portalu ostane **/Projekti**. Pri posodobitvi obstoječe namestitve zaprite Connector in izberite **Ohrani obstoječi ključ in mapo**.

Konfiguracija trenutnega uporabnika je v `%LOCALAPPDATA%\Programs\BIMoblak Connector\connector.json`. Za diagnostiko najprej ustavite proces v ozadju in nato v tej mapi zaženite `.\bimoblak-connector.exe connector.json`. Možnost **--check** preveri obliko konfiguracije in dostop do mape brez povezovanja s strežnikom. **--settings** odpre okno, **--background** zažene Connector z ikono ob uri. Storitev Windows deluje brez uporabniškega vmesnika in uporablja svojo konfiguracijo.

Ob zamenjavi naprave ustvarite nov ključ. Ko potrdite novo shrambo, portal preneha pošiljati opravila prejšnji napravi. Pred spremembo lokacije povezanih projektov upoštevajte [postopek selitve](../docs/CDE.md#moving-a-linked-project). Nikoli ne usmerite istega ključa v nepovezano projektno mapo. Portal ne vidi dejanske poti na PC-ju.

## Storitev Windows za stalno delovanje

Za delovanje brez prijave uporabnika izberite ročno namestitev. Za eno napravo uporabite samo en način zagona. Skrbnik naj namesti izvršljivo datoteko v zaščiteno mapo in shrani konfiguracijo iz razdelka **Ročna nastavitev** izven projektov. V JSON podvojite vsako poševnico nazaj, npr. `"\\\\SERVER\\Projekti"`. Uporabite namenski račun s pravico za prijavo kot storitev in dostopom do skupne mape ter datotečnega sistema. Binarno datoteko in konfiguracijo naj spreminjajo samo skrbniki.

```powershell
$account = Get-Credential
$command = '"C:\Program Files\BIMoblak Connector\bimoblak-connector.exe" "C:\ProgramData\BIMoblak\connector.json" --service'
New-Service -Name BIMoblakConnector -BinaryPathName $command -Credential $account -StartupType Automatic
Start-Service -Name BIMoblakConnector
```

Povezavo in preizkus pisanja potrdite v portalu šele po zagonu storitve. Dostop interaktivnega uporabnika ne zagotavlja dostopa storitve. Uporabite UNC, saj preslikane črke pogonov pripadajo uporabnikovi seji. Geslo za SMB ostane pri sistemu Windows.

## Omejitve in zaščita datotek

- Vloge v portalu ne spreminjajo lokalnih pravic. Pisanje v **_CDE_STORAGE**, **02_SHARED** in **03_PUBLISHED** omejite na račun Connectorja. Pravice projektantov in varnostne kopije uredite na datotečnem strežniku.
- Izogibajte se povezavam, spojnim točkam in posebnim datotekam v projektnih mapah. Connector zavrne nevarne poti. Prekinjen seznam se ne uporablja kot dokaz, da so datoteke izginile.
- Pregled izvozov še naprej izvaja **cde scan**. Vsebina se prenaša pretočno, vendar obstoječi potek revizij lahko prenese celotno datoteko prek portala. Pri velikih datotekah preverite prostor za začasne kopije in omejitve PHP ter Apacheja.
- Naprava sprejme do štiri sočasna opravila. Ob prekinitvi se samodejno poveže. Nepotrjenih zapisov ne ponavlja samodejno. Pred ponovitvijo preverite stanje mape.
- Na Unixu mora za premik brez prepisa datotečni sistem podpirati trde povezave. Preizkušena je različica za Windows x64.

## Gradnja in preizkus

V mapi **connector** uporabite Rust stable in Cargo. Za namestitveni program potrebujete Inno Setup 6 s slovenskim jezikom.

```powershell
cargo fmt --check
cargo test --locked --release
cargo test --locked --release -- --include-ignored  # V uporabniški seji Windows z Raziskovalcem
cargo build --locked --release
& 'C:\Program Files (x86)\Inno Setup 6\ISCC.exe' setup.iss
```

Izdelek `target\installer\BIMoblak-Connector-Setup-x64.exe` prenesite na strežnik v **connector/target/installer/**. Če datoteka obstaja, jo portal ponudi skrbnikom. Mapa **target** je izključena iz Gita. Pred distribucijo uporabnikom podpišite izdajo. Prevajalnik Rust na strežniku ni potreben.

Za integracijski preizkus zaženite lokalni strežnik WebSocket in ločen testni Apache z naslovom HTTPS na 127.0.0.1. Nastavite **CONNECTOR_TEST_URL** na naslov s številko vrat, npr. **https://127.0.0.1:19443**. Za zasebno testno CA nastavite **SSL_CERT_FILE** na pot njenega certifikata PEM. Iz korena projekta zaženite **php vendor/bin/phpunit tests/Integration/ConnectorTest.php**. Test uporablja testno bazo, začasno mapo in prevedeni Connector.
