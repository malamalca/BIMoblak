# Izvedbeni načrt BIM (BEP) – primer

Projekt `PILOT`, Vzorčna hiša, faza PZI. Pripravi vodilni izvajalec kot odgovor na [EIR](EIR.md). Predlog priloži ponudbi (ISO 19650-2, 5.3.2), po izbiri pa ga uskladi z ekipami in potrdi (5.4.1). Podatki so izmišljeni.

| Različica | Datum | Sprememba | Potrdil |
|---|---|---|---|
| 1 | 4. 1. 2027 | Potrjen BEP | Vodja in naročnik |

## 1. Ekipa

Namesto vlog vpišite imena in podjetja. Vloga v BIMoblaku določa dejanske pravice.

| Vloga na projektu | Oseba | Vloga v BIMoblaku | Odgovornost |
|---|---|---|---|
| Naročnik | *vpišite* | Pregledovalec, PZI | Sprejme ali zavrne predajo. |
| Vodja, za vodilnega izvajalca | *vpišite* | Vodja projekta | Usklajuje, odobri objavo in predajo, vodi MIDP. |
| Projektant ARC | *vpišite* | Projektant, ARC | Izdela informacije arhitekture in vodi TIDP. |
| Projektant STR | *vpišite* | Projektant, STR | Izdela informacije konstrukcije in vodi TIDP. |
| Skrbnik | *vpišite* | Skrbnik podjetja | Ureja račune, pravila in varnostne kopije. |

Informacije upravlja vodja. Podrobna razdelitev dela je v [matriki odgovornosti](MATRIKA.md).

## 2. Kako ekipa izpolni zahteve

1. Arhitekt pripravi model. Po odobritvi za skupno rabo ga konstruktor uporabi kot podlago.
2. Konstruktor pripravi model konstrukcije v istem koordinatnem sistemu.
3. Vodja združi modela v pregledovalniku IFC in preveri kolizije.
4. Načrti nastanejo iz usklajenih modelov.
5. Vodja preveri merila K1–K6 iz EIR, objavi revizije in odobri predajo.

**Združevanje modelov.** Vsaka stroka ima en model za celo hišo. Modeli se ne združujejo v eno datoteko. Izvorni model ureja samo njegova stroka.

## 3. Potek v BIMoblaku

| Stanje | Kdo ga odobri | Kaj pomeni na tem projektu |
|---|---|---|
| WIP | – | Delo ene stroke. Drugi ga ne uporabljajo. |
| V skupni rabi | Vodja | Podlaga za usklajevanje. Ni za razpis ali gradnjo. |
| Objavljeno | Vodja | Notranja odobritev za izbrani namen. Naročnik je še ni sprejel. |
| Predaja: sprejeto | Naročnik | Sprejete so točno navedene revizije. |

Oddajatelj ne odobri lastne revizije. Za ta projekt je zato vklopljena odobritev druge osebe. Gradnja se začne šele po sprejeti predaji M2.

## 4. Preverjanje kakovosti

| Kdaj | Kdo | Preveri |
|---|---|---|
| Pred oddajo | Projektant | Oznaka, klasifikacija, namen, popolnost in pravilen izvoz |
| Pred skupno rabo | Vodja | Koordinate, etaže, berljivost IFC in PDF |
| Med usklajevanjem | Vodja in stroke | Kolizije nad 1 cm³ ter skladnost modelov in načrtov |
| Pred objavo | Vodja | Vsa merila K1–K6 |

Pripombe se vpišejo v pregled revizije. Popravek je vedno nova revizija.

## 5. Oznake in klasifikacija

Skrbnik v **Faze in discipline → Pravila oddaje → Oznake in klasifikacija dokumentov** izbere `Uniclass` in vklopi **Ob oddaji zahtevaj kodo, če je določen klasifikacijski sistem**. Za oznake izbere ločilo `-` in vnese naslednja pravila.

```text
Projekt: PILOT
Stroka: ARC, STR
Vrsta: DR, M3
Številka: ####
```

| Koda | Pomen |
|---|---|
| ARC / STR | Arhitektura / konstrukcija |
| DR / M3 | Načrt / model |

Na kartici dokumenta izberite kodo Uniclass iz [TIDP](TIDP.md). Za modela uporabite tabelo [PM – modeli](https://uniclass.thenbs.com/taxon/pm_40_35), za pregledne načrte in fasade [PM – risbe](https://uniclass.thenbs.com/taxon/pm_40_40). Za načrte posameznih sistemov, opažev in armature izberite kodo predmeta načrta.

| Zahteva EIR | Vsebina | Koda Uniclass |
|---|---|---|
| Z1 | Model arhitekture | `PM_40_35_04` |
| Z2 | Model konstrukcije | `PM_40_35_83` |
| Z3 | Tlorisa in prerez A–A kot pregledni načrt razporeditve | `PM_40_40_34` |
| Z4 | Pogledi na fasade | `PM_40_40_27` |
| Z5 | [Opaži](https://uniclass.thenbs.com/taxon/te_10) | `TE_10` |
| Z6 | [Sistemi vrat in oken](https://uniclass.thenbs.com/taxon/ss_25_30) | `Ss_25_30` |
| Z7 | [Armatura in pribor](https://uniclass.thenbs.com/taxon/pr_20_96_71) | `Pr_20_96_71` |

Pred oddajo projektant preveri kodo v šifrantu. BIMoblak preveri, ali je koda vpisana. Vodja pred objavo preveri še ujemanje s TIDP in vsebino revizije.

Potrjene izvode EIR, BEP, matrike, TIDP in MIDP v obliki PDF hranite v mapi `00_PROJECT`.

## 6. Orodja in izmenjava

| Naloga | Orodje | Različica | Izmenjava |
|---|---|---|---|
| Model arhitekture | *vpišite* | *vpišite* | IFC4 |
| Model konstrukcije | *vpišite* | *vpišite* | IFC4 |
| Načrti | *vpišite* | *vpišite* | PDF |
| Pregled, kolizije in predaja | BIMoblak | *vpišite* | IFC4, PDF |

Različice orodij se med mejnikoma ne menjajo brez preizkusa izvoza.

## 7. Usposobljenost in preizkus pred začetkom

- [ ] Vsaka ekipa je izvozila vzorčni IFC z dogovorjenimi etažami in izhodiščem.
- [ ] Modela se v pregledovalniku pravilno poravnata.
- [ ] Vsak uporabnik se je prijavil in opravil eno testno oddajo.
- [ ] Ekipi sta potrdili, da imata za roke v TIDP dovolj ljudi.
- [ ] Obnova varnostne kopije je preizkušena.

Za preizkus uporabite [pilot](../PILOT.md). Preizkus naj bo končan do 8. 1. 2027.

## 8. Tveganja

| Tveganje | Ukrep | Odgovoren |
|---|---|---|
| Zamuda modela ARC ustavi konstrukcijo. | Vodja preveri napredek 22. 1. in takoj prilagodi MIDP. | Vodja |
| Izvoz IFC izgubi podatke. | Preizkus izvoza pred začetkom in po menjavi različice orodja. | Projektant ARC, projektant STR |
| Naročnik zavrne predajo M1. | Predhodni pregled osnutka načrtov 19. 2., ker v načrtu ni rezerve. | Vodja |
| Izpad shrambe. | Dnevna kopija baze in datotek ter preizkušena obnova. | Skrbnik |

## 9. Povezani dokumenti

[Matrika odgovornosti](MATRIKA.md) · [Načrti oddaj ekip (TIDP)](TIDP.md) · [Skupni načrt oddaj (MIDP)](MIDP.md)
