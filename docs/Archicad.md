# Povezava Archicada z BIMoblakom

**Razvojni predlog.** Dodatek še ni izdelan. Branje izdaj in revizij je bilo 31. 12. 2026 preverjeno na projektu v Archicadu 29. Izvoz, zapiranje izdaje in uvoz BCF še niso preizkušeni.

Projektant bi v Archicadu vodil spremembe in revizije načrtov ter z enim ukazom oddal paket v pregled. BIMoblak bi hranil točne izvode oddanih datotek, odločitve pregledovalcev in podatke o tem, kateri načrti veljajo za izvedbo. Projektant bi stanje in pripombe videl v paleti BIMoblak v Archicadu.

**Razvoj se začne s preizkusom identitete listov.** Njegov izid določa podatkovni model, zato ga opravimo pred novimi tabelami. Obseg je opisan v razdelku [Prvi preizkus](#prvi-preizkus).

## Kaj vodi kateri sistem

| Archicad | BIMoblak | Kaj se poveže |
| --- | --- | --- |
| Project | Projekt in disciplina | Izvorni model |
| Transmittal Set ali Subset | Faza | Cilj oddaje |
| Layout Book | Register dokumentov | Seznam načrtov |
| Layout | Dokument | Posamezen list v izbranem formatu |
| Change | Register sprememb | Oznaka, opis in prizadeti načrti |
| Layout Revision | Projektantska revizija | Oznaka na glavi načrta |
| Transmittal Set | Paket izdaje | Točne revizije listov, izdanih skupaj |
| Publisher Set | Nastavitve izvoza | Izbor listov in formati datotek |
| Issue Manager | Pripombe | Prenos iz BIMoblaka v Archicad prek BCF |

En model ne pomeni ene faze. V preverjenem projektu je datoteka PZI vsebovala tudi zaključeno izdajo DPP. Fazo zato določimo pri izdaji ali podmnožici listov. Starejše izdaje druge faze naj paleta prikaže ločeno in jih ne ponudi za oddajo.

Archicad lahko spremembo, povezano z elementi modela, pripiše prizadetim listom, ko so risbe posodobljene. Projektant v Archicadu pregleda in zaključi Transmittal Set. S tem dokonča revizije listov. Šele nato sledi izvoz. V BIMoblaku ločeno potekajo pregled, odobritev za skupno rabo in objava za določen namen.

## Tri oznake na primeru enega načrta

Za načrt **A.02 – Tloris pritličja** naj register kot glavno oznako prikaže revizijo z glave načrta, na primer **04**. Podrobnosti naj pokažejo tudi zaporedno številko oddaje **R05** in paket **I-04**.

| Oddaja v BIMoblaku | Revizija na načrtu | Paket | Izid |
| --- | --- | --- | --- |
| R01 | 01 | I-01 | Objavljeno |
| R02 | 02 | I-02 | Vrnjeno zaradi napake pri izvozu |
| R03 | 02 | I-02 | Objavljeno po popravku izvoza |
| R04 | 03 | I-03 | Vrnjeno zaradi vsebinske pripombe |
| R05 | 04 | I-04 | Objavljeno po popravku načrta |

### Kaj sledi vrnjenemu listu

Ob pregledu v BIMoblaku je izdaja v Archicadu že zaključena. Vrnjen list je tam torej že izdan. Predlagamo dve poti:

- **Popravek izvoza:** vsebina načrta je enaka, napačna je le datoteka. Revizija na glavi in paket ostaneta enaka, oddaja dobi novo številko.
- **Popravek vsebine:** projektant v Archicadu ustvari spremembo, novo revizijo lista in novo izdajo. Vrnjena oddaja ostane v prvotnem paketu.

Archicad omogoča tudi ponovno odprtje zaključene izdaje. Za že oddane pakete tega ne predvidimo, ker bi se vsebina izdaje v Archicadu razlikovala od oddanega paketa. Če dodatek po oddaji zazna spremenjeno izdajo, naj opozori projektanta.

Vsaka formalna ponovna oddaja dobi svojo številko in zaščiteno kopijo. Ponovitev prekinjenega prenosa mora nadaljevati isto oddajo brez podvajanja. Delovni izvoz v WIP sam po sebi ne ustvari revizije.

## Potek dela v paleti BIMoblak

Ob prvi povezavi projektant izbere projekt in disciplino ter fazo za izdajo ali podmnožico listov. Paleta si zapomni povezavo z modelom. V zavihkih **Dokumenti**, **Izdaje**, **Spremembe** in **Pripombe** lahko projektant osveži stanje ali odpre ustrezno stran v BIMoblaku.

List je lahko hkrati objavljen v starejši reviziji, v pregledu v novejši in znova spremenjen v Archicadu. Paleta zato ločeno prikaže stanje v Archicadu, zadnjo oddajo in veljavno objavo.

Primer pogleda za PZI, arhitektura, pred zaključkom izdaje I-03. Oznaka WIP pomeni revizijo, ki še ni izdana.

| List | Naziv | Revizija v Archicadu | Stanje v Archicadu | Zadnja oddaja | Veljavna objava |
| --- | --- | --- | --- | --- | --- |
| A.01 | Situacija | 01 | Izdano | 01, objavljeno | 01 |
| A.02 | Tloris pritličja | 03 – WIP | Spremenjeno | 02, objavljeno | 02 |
| A.03 | Tloris nadstropja | 02 – WIP | Spremenjeno | 01, objavljeno | 01 |
| A.04 | Tloris strehe | 01 | Izdano | 01, objavljeno | 01 |
| A.05 | Prerez A-A | 02 – WIP | Spremenjeno | 01, v pregledu | Brez objave |
| A.06 | Prerez B-B | 02 – WIP | Spremenjeno | 01, vrnjeno | Brez objave |
| A.07 | Fasade | Še brez revizije | Novo | Ni oddano | Brez objave |
| A.08 | Sheme vrat | 02 | Izdano | 02, objavljeno | 02 |

### Od spremembe do pregleda

1. Statik zahteva spremembo dimenzije stebra v osi B/4. Arhitekt v Change Managerju ustvari **CH-017**, jo poveže z elementom in posodobi risbe. Preveri prizadete liste A.02, A.03 in A.05.
2. Arhitekt pripravi izdajo **I-03 – Uskladitev konstrukcije**. Dokler je odprta, dodatek shrani povezavo med revizijo, listom in dokumentom ter opozori na liste brez povezave. Arhitekt nato zaključi izdajo.
3. V paleti izbere **Oddaj v BIMoblak**. Dodatek prikaže seznam listov, prejšnje in nove oznake revizij, spremembe, formate, namen ter pregledovalca. Opozori na neskladja med izborom za izvoz in vsebino izdaje. Pri A.05 opozori, da bo nova oddaja zaključila odprti pregled prejšnje.
4. Po potrditvi dodatek prek Publisherja izvozi datoteke in preveri, ali ima vsak izbran list pričakovano datoteko. Za začetek uporabimo en PDF na list. DWG lahko dobi svoj dokument, IFC pa se paketu pridruži kot model, saj ga Transmittal Set ne zajema.
5. Dodatek datoteke prenese v pripravljalno območje paketa. BIMoblak preveri pravice, velikost in kontrolno vsoto. Dokler niso prenesene vse, ni v pregledu nobena.
6. BIMoblak paket potrdi, odda revizije v pregled in pregledovalcu pošlje eno obvestilo za celoten paket.
7. Pregledovalec vidi razloge za spremembe, odpre PDF ali IFC, doda pripombe ter posamezne dokumente potrdi ali vrne. Do nove objave ostane veljavna prejšnja.
8. Paleta osveži stanje. Pri IFC bi projektant prek BCF odprl pogled na označenem elementu. Pri PDF-ju bi dodatek odprl pripadajoči list in prikazal pripombo s položajem na strani.

## Kaj dodati v BIMoblak

### Paketi izdaj

V registru naj bo razdelek **Izdaje**. Paket vsebuje oznako, naziv, datum, namen, odgovorno osebo, prejemnike, spremembe in seznam konkretnih oddanih revizij z odločitvami. Predvidena sta prenos celotnega paketa ZIP in spremni list PDF. Za izdelavo PDF-ja aplikacija še nima knjižnice.

- **Zgodovina:** paket hrani vse poskuse oddaje posameznega lista. Ob poznejši objavi druge revizije mora še vedno prikazati prvotno oddane datoteke.
- **Nespremenjeni listi:** izdaja lahko vključuje list, katerega revizija je že oddana. Paket naj se takrat sklicuje na obstoječo revizijo in je ne odda ponovno.
- **Namen:** velja za celoten paket in mora ustrezati fazi. Objava za izvedbo še naprej zahteva izrecno potrditev.
- **Dostop:** pregledovalec vidi samo postavke, za katere že ima pravice. Paket naj pove, da so nekatere postavke skrite, brez njihovih nazivov. Enako velja za ZIP in spremni list.
- **Delna objava:** predlagamo, da vodja lahko objavi posamezne liste, vendar ga BIMoblak opozori na nepotrjene liste z isto spremembo. Tako prepreči, da bi bila na gradbišču nov tloris in star prerez brez opozorila. Pravilo potrdimo pred razvojem.

### Oddaja celotnega paketa

Obstoječa oddaja v [Workflow.php](../src/Lib/Workflow.php) obravnava en dokument in ga takoj pošlje v pregled. Nova oddaja hkrati zaključi prejšnji odprti pregled istega dokumenta. Zaporedni klici bi zato ob prekinitvi pustili del paketa v pregledu. Potrebna sta dva koraka:

1. **Priprava:** naloži vse datoteke in jih preveri. Paket je v tem času označen kot nepopoln in ne vpliva na obstoječe preglede.
2. **Potrditev:** ustvari vse revizije in začne pregled. Shramba in podatkovna baza nimata skupne transakcije, zato mora biti korak ponovljiv in po prekinitvi nadaljevati pri manjkajočih postavkah.

Paket in vsaka postavka dobita ključ za ponovitev, ki ga ustvari dodatek. Obstoječa zaščita zavrne enako vsebino, kadar je že v pregledu ali izdana. To ne zadošča, ker ima lahko ponovno izvožen PDF drugačno kontrolno vsoto. Dodatek naj zato do potrditve hrani prvotno izvožene datoteke. Pregled celovitosti po enem dnevu javi ostanke v `_CDE_STORAGE/_STAGING`, zato mora poznati odprte pakete.

### Register sprememb

| Oznaka | Opis | Prizadeti listi | Izdaja |
| --- | --- | --- | --- |
| CH-015 | Premik vhodnih vrat | A.02, A.08 | I-02 |
| CH-016 | Sprememba višine etaže | A.05, A.06 | I-03 |
| CH-017 | Sprememba dimenzije stebra v osi B/4 | A.02, A.03, A.05 | I-03 |

Iz spremembe naj bo mogoče odpreti vse prizadete revizije. Na kartici dokumenta naj bo vidna zgodovina vsebinskih sprememb. Paketi in spremembe naj bodo uporabni tudi za druge projektantske programe.

Tapir za spremembo vrne oznako brez GUID-a. Tudi statik ima lahko svojo CH-017, zato je oznaka enolična le znotraj izvornega modela. Če projektant oznako naknadno preimenuje, je brez potrditve ne smemo samodejno združiti s prejšnjo.

### Podatkovni model

Ohranimo obstoječe tabele `cde_documents`, `cde_revisions` in `cde_review_events`. Projektantska revizija je glavna oznaka za vse programe, zato jo dodamo neposredno v `cde_revisions`. Vpis naj bo mogoč tudi pri ročni oddaji. Predlagane dodatne tabele so izhodišče za načrtovanje.

| Tabela | Namen |
| --- | --- |
| `cde_integrations` | Povezava projekta in discipline z izvornim modelom |
| `cde_external_documents` | Povezava lista in formata z UUID dokumenta, ločeno po fazi |
| `cde_external_revisions` | GUID revizije in izdaje v Archicadu za oddano revizijo |
| `cde_transmittals` | Paketi izdaj, stanje prenosa in ključ za ponovitev |
| `cde_transmittal_items` | Revizije v paketu, vsi poskusi oddaje in ključi postavk |
| `cde_changes` | Register sprememb, enoličen po izvornem modelu in oznaki |
| `cde_revision_changes` | Povezave med spremembami in revizijami |

### Identiteta dokumentov

BIMoblak poišče registracijo po projektu, fazi in poti datoteke. Že zdaj zna dokument povezati s premaknjeno ali preimenovano datoteko in ohraniti njegov UUID, vendar mora novo pot potrditi uporabnik. Pri oddaji iz Archicada naj zato ciljni dokument določi shranjena povezava z UUID-jem. Ime izvožene datoteke naj na izbiro ne vpliva.

Preverjanje na zaključeni izdaji z osmimi listi je pokazalo:

- **GUID lista** je bil pri vseh izdanih revizijah prazen. To ustreza dokumentaciji [API_RVMLayoutInfo](https://graphisoft.github.io/archicad-api-devkit/struct_a_p_i___r_v_m_layout_info.html), po kateri je `dbId` veljaven le pri odprti izdaji.
- **Oznaka in naziv lista** nista nadomestilo. Tloris pritličja je bil ob izdaji označen s 03, pozneje z 02. En list s fasadama je bil pozneje razdeljen na dva.
- **GUID revizije** in seznam revizij v izdaji sta ostala dostopna.

Povezavo med [GUID-om revizije](https://graphisoft.github.io/archicad-api-devkit/struct_a_p_i___r_v_m_document_revision.html), listom in dokumentom zato shranimo, dokler je izdaja odprta. Če je izdaja že zaključena brez shranjene povezave, dodatek predlaga dokument po oznaki in nazivu, projektant pa ga potrdi.

Kot dodatno varovalo preizkusimo zapis UUID-ja dokumenta v lastno polje Layout Info. Preveriti je treba, ali je vrednost berljiva po zaprtju izdaje. Podvojen list lahko prevzame isto vrednost, zato mora dodatek zaznati dvojnike. Kopija datoteke PLN za naslednjo fazo lahko ohrani tudi GUID-e listov, zato povezava vedno vključuje izvorni model in fazo.

## Tehnična izvedba

### Prvi preizkus

Na kopiji projekta pripravimo eno izdajo s tremi listi, eno skupno spremembo in po enim PDF-jem na list. Uporabimo [Tapir](https://archicad-api.com/archicad-addon/) in Python. Preverimo:

1. Ali lahko pred zaprtjem povežemo vsak list z njegovo revizijo, izdajo in spremembami.
2. Ali povezava prek GUID-a revizije deluje po zaprtju, preimenovanju in preštevilčenju lista.
3. Kaj se zgodi z GUID-om revizije po ponovnem odprtju in zaprtju izdaje.
4. Ali se vrednost v polju Layout Info ohrani v izdani reviziji in prenese na podvojen list.
5. Ali kopija datoteke PLN ohrani GUID-e listov.
6. Ali lahko vsak PDF zanesljivo povežemo z listom.

Preizkus je uspešen, če po vseh korakih vsak PDF brez ugibanja po imenu vodi do pravega dokumenta. V nasprotnem primeru pred razvojem tabel določimo ročno potrjevanje povezav.

| Ukaz Tapirja | Kaj že vemo |
| --- | --- |
| `GetRevisionIssues` | Preizkušen. Vrne izdajo, stanje in GUID-e vključenih revizij. |
| `GetDocumentRevisions` | Preizkušen. Shema predvideva spremembe za vsako revizijo, tudi izdano. V preverjenem projektu sprememb ni bilo, zato to potrdimo v preizkusu. |
| `GetRevisionChanges` | Klic deluje, na projektu s spremembami še ni preizkušen. |
| `GetCurrentRevisionChangesOfLayouts` | Pregledana samo shema. Vrne spremembe zadnje revizije lista. |
| `PublishPublisherSet` | Pregledana samo shema. Omogoča izvoz izbranih postavk in vrne zapisane datoteke. |
| `ImportIssuesFromBCF` | Pregledana samo shema. Omogoča poravnavo po Survey Point ali izhodišču projekta. |

Liste izvozimo posamično v prazno mapo, da vsaka zapisana datoteka pripada znanemu listu. Format določa Publisher Set in ga ob klicu ni mogoče spremeniti. Nastavitev, ki liste združi v en PDF, mora dodatek zavrniti. Na preverjenem računalniku je bila nameščena različica Tapirja 2.2.0, uporabljena povezava pa podpira 3.2.0. Pred preizkusom Tapir posodobimo.

### Oddaja s Tapirjem

Po uspešnem preizkusu paketno oddajo najprej uporabimo na enem resničnem projektu, brez lastne palete v C++. Na strani BIMoblaka lahko uporabimo [MCP in OAuth](MCP.md). Nalaganje prek MCP je privzeto omejeno na 20 MB, prek portala na 256 MiB.

Za večje datoteke dodamo ločeno pot HTTPS z nadaljevanjem prenosa. Branje stanja, predogled in potrditev lahko ostanejo na `/mcp`. Žetoni OAuth so zdaj vezani samo na `/mcp`, zato je treba za novo pot razširiti preverjanje vira in pravic.

### Samostojen dodatek v C++

Dodatek v C++ izdelamo šele, ko se potek obnese v praksi. Vsebuje naj samo branje podatkov iz Archicada, izvoz, prenos datotek in okno palete. Vsebino palete naj prikazuje spletna stran BIMoblaka. Tako se večina sprememb objavi na strežniku, brez nove različice dodatka. Upoštevati je treba izdelavo in preizkušanje za vsako podprto različico Archicada ter za Windows in macOS.

Ponovno uporabimo pravice, preverjanje datotek in potek oddaje iz [BIMoblak CDE](CDE.md). Dostop do Synologyja, Nextclouda, SharePointa ali Dropboxa ostane na strežniku BIMoblak.

| Funkcija Graphisoft C++ API | Uporaba |
| --- | --- |
| `ACAPI_Revision_GetRVMIssues` | Seznam izdaj |
| `ACAPI_Revision_GetRVMDocumentRevisions` | Revizije načrtov |
| `ACAPI_Revision_GetRVMChanges` | Spremembe projekta |
| `ACAPI_Revision_GetRVMIssueDocumentRevisions` | Revizije v izbrani izdaji |
| `ACAPI_Revision_GetRVMDocumentRevisionChanges` | Spremembe konkretne revizije |
| `ACAPI_Revision_GetRVMElemChangeIds` | Spremembe posameznega elementa |

Projektant spremembe ustvarja ter izdaje pripravlja in zaključuje v Archicadu. Funkcije za upravljanje revizij v C++ API omogočajo branje, pri odprti izdaji pa tudi spremembo oznake, opisa in lastnih polj. Izdaje z njimi ni mogoče ustvariti, zaključiti ali ponovno odpreti. Podrobnosti so v [Graphisoftovem poteku dela](https://help.graphisoft.com/AC/29/INT/_AC29_Help/070_Documentation/070_Documentation-98.htm), [referenci C++ API](https://graphisoft.github.io/archicad-api-devkit/group___revision.html) in [omejitvah API-ja](https://archicad-api.com/limits/).

### Pripombe

BIMoblak že izvaža označene pripombe v BCF 2.1. Uvoza nima, zato je prenos v prvi različici enosmeren. Odgovore in zaključevanje pripomb projektant ureja v BIMoblaku. Izvoz je zdaj na voljo samo v portalu, dodatek pa potrebuje dostop z žetonom.

- **IFC:** tema vsebuje pogled in, kadar je na voljo, GlobalId elementa. Preverimo ujemanje elementa in poravnavo z obema možnostma uvoza.
- **PDF:** tema vsebuje opis položaja in po možnosti sliko, brez pogleda 3D. Preverimo, ali jo Archicad sprejme. Če je ne, dodatek pripombo prikaže v paleti in odpre pripadajoči list.
- **Ponovni uvoz:** GUID teme je ob ponovnem izvozu enak. Preverimo, ali Archicad obstoječo temo posodobi ali jo podvoji.

### QR-koda na načrtu

BIMoblak že izdela QR-kodo za revizijo PZI, objavljeno za izvedbo. Stran za preverjanje po prijavi pokaže, ali revizija še velja, je preklicana ali nadomeščena, in ponudi povezavo do trenutno veljavne. Koda je na voljo šele po objavi, na načrtu pa mora biti že pred izvozom. Skeniranje še neobjavljene revizije zdaj vrne napako 403.

Potrebne dopolnitve:

1. Dodatek pred izvozom rezervira ID za vsako postavko paketa. Ob potrditvi ga prevzame oddana revizija, neuporabljene rezervacije potečejo.
2. Stran za preverjanje dobi stanje **Še ni potrjeno za izvedbo**. Pravice dostopa ostanejo enake.
3. Objekt **BIMoblak QR** na Master Layoutu mora za vsak list prikazati drugo kodo. Preizkusimo, ali jo lahko prebere iz polja Layout Info in ali je polje mogoče spremeniti po zaključku izdaje.

Popravek izvoza dobi novo kodo, saj gre za novo oddajo. Če zapis po zaključku izdaje ni mogoč, preizkusimo stalno kodo dokumenta z oznako projektantske revizije. Ta možnost ne loči dveh oddaj z enako revizijo, zato mora stran na to opozoriti.

## Predlagani vrstni red razvoja

| Korak | Obseg | Pogoj za nadaljevanje |
| --- | --- | --- |
| 1 | Preizkus identitete na treh listih | Vsak PDF vodi do pravega dokumenta tudi po zaprtju in preimenovanju |
| 2 | Oznaka projektantske revizije v `cde_revisions` | Vidna je pri ročni oddaji, v registru in v zgodovini |
| 3 | Paketi izdaj z dvostopenjsko oddajo | Prekinjen prenos ne odda dela paketa, ponovitev ne ustvari dvojnikov |
| 4 | Oddaja s Tapirjem na enem resničnem projektu | Oddan, vrnjen in ponovno oddan je bil dejanski paket |
| 5 | QR-koda pred izvozom | Pravilna je pred potrditvijo, po objavi in po zamenjavi revizije |
| 6 | Register sprememb s povezavami na revizije | Iz spremembe se odprejo vse prizadete revizije |
| 7 | Prenos pripomb IFC prek BCF | Archicad izbere pravi element, ponovni uvoz ne podvoji pripomb |
| 8 | Dodatek v C++ s paleto | Potek s Tapirjem se je obnesel v praksi |

## Odločitve pred razvojem

- Ali se lahko paket objavi delno in kdo to potrdi.
- Ali vsebinski popravek vedno zahteva novo izdajo ali dopustimo ponovno odprtje obstoječe.
- Katero polje v Archicadu določa fazo: izdaja ali podmnožica listov.
- Katere različice Archicada in operacijske sisteme podpremo.
