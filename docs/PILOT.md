# Pilot ISO 19650

S pilotom na enem majhnem projektu preverite, ali BIMoblak in dogovori ekipe pokrijejo pot od oznake dokumenta do sprejema naročnika. Pilot uporablja fazo PZI, en načrt PDF in en model IFC. Ozadje in meje ocene so v [ISO-19650.md](ISO-19650.md).

**Pilot je uspešen**, če se vsi koraki končajo s pričakovanim izidom in je za vsakega shranjeno dokazilo. Za dokazilo zadošča posnetek zaslona ali izvoženo poročilo.

## 1. Priprava

- [x] Baza je varnostno kopirana, nato so zagnane vse migracije: `bin/cake migrations migrate`.
- [x] Ustvarjen je ločen projekt `PILOT` z mapo CDE in fazo PZI s strokama ARC in STR. Pravih projektov ne uporabljajte.
- [x] V projektu sodelujejo skrbnik podjetja in štirje drugi uporabniki, vsak s svojim računom:

| Oseba | Vloga v BIMoblaku | Naloga |
|---|---|---|
| Vodja | Vodja projekta | Objavi revizije in odobri predajo. |
| Projektant | Projektant, stroka ARC | Naloži in odda načrt. |
| Naročnik | Pregledovalec, faza PZI | Sprejme ali zavrne predajo. |
| Gradbišče | Gradbišče / ogled, faza PZI | Preveri omejitev dostopa. |

- [x] Skrbnik podjetja je v **Faze in discipline → Pravila oddaje → Oznake in klasifikacija dokumentov** vnesel ločilo `-`, sistem `Uniclass` in vklopil obvezno kodo ob oddaji. Za oznake je vnesel ta pravila:

```text
Projekt: PILOT
Stroka: ARC, STR
Vrsta: DR, M3
Številka: ####
```

- [x] V **Faze in discipline** je označeno »Deljenje in objavo mora odobriti druga oseba kot tista, ki je revizijo oddala«.
- [x] Na strežniku tečejo [načrtovana opravila](../README.md#cde-scheduled-tasks). Brez njih se obvestila ne pošljejo in preverjanje datotek se ne izvede.
- [x] Ekipa je zapisala merilo sprejema, na primer: »Načrt ima vse višinske kote. Model IFC se odpre in ima iste etaže kot načrt.«
- [x] Ekipa je zapisala, da **Objavljeno** pomeni notranjo odobritev, sprejem naročnika pa potrdi šele **Predaja**.

Vzorčne datoteke so v mapi [pilot](pilot/). Načrt in model prikazujeta isto izmišljeno dvoetažno hišo in nista za gradnjo.

| Datoteka | Stroka | Namen v pilotu |
|---|---|---|
| [`PILOT-ARC-DR-0001 - Tloris.pdf`](<pilot/PILOT-ARC-DR-0001 - Tloris.pdf>) | ARC | R01. Pravilna oznaka, namerno manjka kota nadstropja +3,00. |
| [`PILOT-STR-M3-0001 - Model.ifc`](<pilot/PILOT-STR-M3-0001 - Model.ifc>) | STR | R01. Pravilna oznaka, etaže 0,00, +3,00 in +6,00. |
| [`PILOT-XXX-DR-0002 - Prerez.pdf`](<pilot/PILOT-XXX-DR-0002 - Prerez.pdf>) | ARC | Nedovoljena koda stroke |
| [`PILOT-ARC-DR-0001 - Kopija.pdf`](<pilot/PILOT-ARC-DR-0001 - Kopija.pdf>) | ARC | Podvojena oznaka |
| [`R02/PILOT-ARC-DR-0001 - Tloris.pdf`](<pilot/R02/PILOT-ARC-DR-0001 - Tloris.pdf>) | ARC | Popravek za 9. korak: dodana kota +3,00 |
| [`R03/PILOT-ARC-DR-0001 - Tloris.pdf`](<pilot/R03/PILOT-ARC-DR-0001 - Tloris.pdf>) | ARC | Sprememba za 11. korak: dodane površine prostorov |

Datotek ne preimenujte. R02 in R03 imata enako ime kot R01, da ju aplikacija shrani kot novi reviziji istega dokumenta.

## 2. Izvedba

Projektant dela samo v svoji stroki, vodja pa ne sme odobriti lastne oddaje. Zato model IFC odda skrbnik podjetja. Pri vsaki oddaji izberite namen **Razpis**, pregledovalca pa pustite na privzeti izbiri.

| ✓ | Kdo | Korak | Pričakovani izid |
|---|---|---|---|
| [x] | Projektant | 1. Naloži `Tloris` in izbere **Oddaj v revizijo**, ne da bi vpisal klasifikacijo. | Oddaja je zavrnjena, odpre se kartica dokumenta. |
| [x] | Projektant | 2. Na kartici izbere `PM_40_40_34` in dokument znova odda. | Nastane R01 z oznako in klasifikacijo. |
| [x] | Projektant | 3. Odda `Prerez` s klasifikacijo. | Zavrnjeno, ker `XXX` ni dovoljena koda. |
| [x] | Projektant | 4. Odda `Kopija` s klasifikacijo. | Zavrnjeno, ker oznako že ima drug dokument. |
| [x] | Skrbnik podjetja, vodja | 5. Skrbnik odda `Model` s kodo `PM_40_35_83`. Vodja v **Moji pregledi** odpre R01 načrta in modela, izbere **Odobri za skupno rabo**, nato **Odobri objavo**. | Obe reviziji sta v **V skupni rabi** in **Objavljeno**. |
| [x] | Vodja | 6. V **Predaja → Nova predaja** vpiše merilo, izbere naročnika in obe reviziji ter izbere **Odobri in predaj**. | Predaja čaka na naročnika. Zapisani so odobritelj, čas in reviziji R01. |
| [x] | Naročnik | 7. Odpre objavljeni načrt in izbere **Potrdi prejem**. | Prejem je potrjen, predaja pa še vedno čaka na odločitev. |
| [x] | Naročnik | 8. Predajo poskusi zavrniti brez komentarja, nato vpiše »Manjka višinska kota nadstropja«. | Prvi poskus ne uspe, drugi se shrani kot končna odločitev. |
| [x] | Projektant, vodja | 9. Projektant zamenja PDF z datoteko iz mape `R02` in ga odda. Vodja izbere **Odobri za objavo** za R02 in pripravi novo predajo z R02 načrta in R01 modela. | Prva predaja še vedno kaže R01 in razlog zavrnitve. |
| [x] | Naročnik | 10. Novo predajo sprejme. | Vidni sta dve ločeni odločitvi z osebo in časom. |
| [x] | Projektant, vodja | 11. Projektant zamenja PDF z datoteko iz mape `R03` in ga odda, vodja izbere **Odobri za objavo** za R03. | Sprejeta predaja še vedno kaže R02 z oznako »Ni več objavljeno«. |
| [x] | Gradbišče | 12. Odpre projekt. | Dokumenti za razpis in zavihek **Predaja** niso vidni. |
| [x] | Vodja | 13. V zavihku **V skupni rabi** za načrt izbere **Ustvari javno povezavo**, jo preizkusi brez prijave in nato izbere **Umakni iz skupne rabe**. | Povezava prenese R01, ki je še v skupni rabi. Po umiku ne deluje več. |
| [x] | Skrbnik podjetja | 14. V **Uredi projekt → Hrani do** vpiše današnji datum in odpre **Izbriši projekt**. | Izbris danes ni mogoč. |
| [x] | Skrbnik podjetja | 15. V **Shramba in sinhronizacija** izbere **Preveri datoteke**. | Poročilo nima neskladij. |

Preklic povezave ne odstrani datotek, ki so jih ljudje že prenesli.

Preverite še neposreden dostop do mape na shrambi z računi projektanta, naročnika in gradbišča. Pravice na shrambi so ločene od pravic v portalu.

## 3. Obnova

Obnovo izvedite v ločenem okolju brez dostopa do produkcijske shrambe.

1. Kopirajte bazo, `config/app_local.php`, `config/oauth_local.php` in celotno projektno mapo skupaj z `_CDE_STORAGE`. Ohranite čase sprememb datotek.
2. V ločenem okolju **ne vklopite časovnikov**. Obnovljena baza vsebuje čakajoča obvestila in povezavo do produkcijske shrambe.
3. Projekt povežite s kopijo mape po navodilih za [selitev na drug strežnik](CDE.md#move-projects-to-another-server).
4. Zaženite `bin/cake cde verify` z ID-jem projekta.

- [ ] R01, R02 in R03 načrta se odprejo in imajo pravo oznako, klasifikacijo in namen.
- [ ] Obe predaji imata pravilne revizije, osebe, čase in razlog zavrnitve.
- [ ] Preverjanje datotek ne najde neskladij.
- [ ] Zapisano je, kdo je obnovo izvedel, kdaj in koliko časa je trajala.

Če projekt uporablja povezane izdaje iz BIMcomposites ali BIMquants, posebej preverite, ali so dostopne pri viru. Kopija projektne mape jih ne vsebuje.

## 4. Zapisnik

| Podatek | Vnos |
|---|---|
| Datum in različica aplikacije | |
| Vodja, projektant, naročnik | |
| Koraki z drugačnim izidom | |
| Mapa z dokazili | |
| Odločitev: uporaba na pravem projektu, ponovitev ali popravek | |
| Podpis vodje in naročnika | |

Pred uporabo na pravem projektu mora ekipa pripraviti še zahteve naročnika, izvedbeni načrt, matriko odgovornosti in načrte oddaj. Pilot teh dokumentov ne nadomesti. Za isto hišo so pripravljeni primeri: [EIR](primeri/EIR.md), [BEP](primeri/BEP.md), [matrika odgovornosti](primeri/MATRIKA.md), [TIDP](primeri/TIDP.md) in [MIDP](primeri/MIDP.md).
