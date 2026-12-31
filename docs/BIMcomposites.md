# Povezava z BIMcomposites

Ena povezava predstavlja seznam konstrukcij enega projekta in ene faze v BIMcomposites. V registru BIMoblaka dobi en dokument s svojo zgodovino izdaj. Vsebina ostane v BIMcomposites. PDF, Excel in kopije na NAS se ne ustvarijo.

## Nastavitev strežnikov

- Na obeh strežnikih po namestitvi zaženite `php bin/cake.php migrations migrate` in `php bin/cake.php cache clear _cake_model_`.
- V BIMoblaku nastavite `BIMCOMPOSITES_URL` na osnovni HTTPS naslov BIMcomposites. V BIMcomposites nastavite `BIMOBLAK_URL` na osnovni HTTPS naslov BIMoblaka. Vključite morebitno podmapo, izpustite končno poševnico. Za lokalni razvoj je dovoljen tudi HTTP na localhost in 127.0.0.1.
- Enakovredni nastavitvi v lokalni konfiguraciji sta `Bimcomposites.url` v BIMoblaku in `Bimoblak.url` v BIMcomposites. Nastavitve morajo biti na voljo spletnemu strežniku in ukazni vrstici.
- Uskladite uri strežnikov. Posrednik mora obdržati glave `X-Bim-Token`, `X-Bim-Time` in `X-Bim-Signature`. Vsebin teh glav ne beležite. Ohranite stalno sol BIMoblaka. Sprememba soli ali naslova vira zahteva nov vnos ključa.
- Obstoječi urnik `php bin/cake.php cde scan` naj teče vsako minuto. Pri povezavah, kjer je od zadnje uspešne sinhronizacije minilo vsaj 15 minut, preveri manjkajoče izdaje neodvisno od uspeha pregleda NAS. Po neuspelem poskusu poskusi ob naslednjem zagonu.

## Prva povezava

1. V BIMcomposites lastnik projekta ali skrbnik s potrjenim računom izbere **Orodja → BIMoblak**. Izbere fazo in klikne **Ustvari nov ključ**. Ključ se prikaže samo ob nastanku. Omogoča branje vseh izdaj te faze, vključno s skritimi sloji. Prenesite ga neposredno v BIMoblak.
2. V BIMoblaku vodja ali skrbnik odpre projekt z urejenim CDE in aktivno fazo. V **Registru → BIMcomposites** izbere disciplino, vpiše oznako dokumenta, prilepi ključ in izbere **Poveži in osveži**.
3. Preverite najnovejšo izdajo v registru. Povezavo lahko vzpostavite že pred prvo izdajo. Fazi se morata ujemati. Izvorna IZP je dovoljena tudi v DPP. Ključ »Brez faze« bere samo izdaje brez faze.
4. V BIMcomposites izdajte naslednjo revizijo. BIMcomposites takoj obvesti BIMoblak. Že odprti register osvežite s tipko F5.

Če obvestilo ne prispe (na primer pri delu na localhostu), register ob odprtju za vodjo ali skrbnika v ozadju preveri prikazane aktivne povezave BIMcomposites, pri katerih je od zadnje uspešne osvežitve minilo vsaj 30 sekund. Ob novi izdaji se stran ponovno naloži. Za takojšen uvoz v registru odprite **Podatki dokumenta** (ikona ⓘ) in ob oznaki BIMcomposites izberite **Osveži izdaje**. Prva uvožena izdaja je označena kot **R01 · V pregledu**.

## Kaj se prenese

Ob izdaji BIMcomposites pošlje podpisano obvestilo s seznamom izdaj. BIMoblak sprejme samo obstoječe aktivne povezave in preveri čas, podpis, projekt, fazo, pravice ter zaporedje številk in identifikatorjev. Ponovljena obvestila ne ustvarijo dvojnikov. Spremembe delovne različice se ne prenašajo.

BIMoblak hrani identifikatorje, datum, opis, ime avtorja in podatke o pregledu. Kot lokalni oddajatelj je evidentiran uporabnik, ki je povezal dokument. Njegove pravice se preverjajo pri vsakem uvozu. Če jih izgubi, naj drugi vodja ponovno poveže isti dokument. Pri neodvisnem pregledu mora odločitev sprejeti drug uporabnik.

Ob odprtju BIMoblak preveri pravice bralca in pridobi vsebino natanko izbrane izdaje. Povezava nazaj v izvorno aplikacijo zahteva njeno prijavo. Objave in skupna raba veljajo v portalu. Privzeti namen je pregled. Nova izdaja ne zamenja prejšnje objave, dokler je vodja ne objavi.

## Pripombe na sestave in sloje

V **Pregledu** izbrane revizije razprite sestavo. Če ste pristojni za pregled, izberite **Pripomba na sestavo** pod njenim naslovom ali ikono oblačka s plusom v vrstici sloja. Na zavihku **Pripombe** preverite izbrano mesto, vpišite besedilo in kliknite **Shrani pripombo**. Splošno pripombo na celotno revizijo lahko še vedno dodate na zavihku **Odločitev**.

Klik na pripombo razpre sestavo in označi izbrano mesto. Klik na oštevilčeno oznako odpre pogovor. Številke slojev sledijo prikazanim vrsticam in preskočijo naslove skupin. Pripombe ostanejo v BIMoblaku pri pregledani reviziji. Izvoz BCF vključuje oznako in ime sestave ter pri pripombah na sloje tudi številko in opis sloja.

## Motnje in preklic

- **Osveži izdaje** ročno ponovi uvoz. Preverite tudi urnik pregledov, dosegljivost strežnikov in čas zadnje uspešne osvežitve.
- **Ustavi uvoz** v BIMoblaku ohrani branje že uvoženih izdaj. Za nadaljevanje ponovno vnesite ključ v isti fazi in disciplini.
- **Prekliči dostop** v BIMcomposites onemogoči tudi branje starih izdaj. Za obnovitev ustvarite nov ključ za isto fazo in ga vnesite v obstoječi projekt v BIMoblaku. Nov ključ zamenja prejšnjega.
- Pri izpadu vira so na voljo metapodatki in zgodovina, vsebine ni mogoče prikazati ali odobriti. Varnostno kopirajte obe bazi. Registriranih izdaj ni mogoče izbrisati s preklicem izdaje v BIMcomposites. Popravke izdajte kot novo revizijo.
