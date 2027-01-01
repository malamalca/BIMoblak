# Zahteve naročnika za izmenjavo informacij (EIR) – primer

Projekt `PILOT`, Vzorčna hiša, faza PZI. Pripravi naročnik pred izbiro izvajalca, po ISO 19650-2, točka 5.2.1. Projekt, datumi in roki so izmišljeni. Pri pravem projektu zamenjajte vse vrednosti.

## 1. Namen in mejnika

| Mejnik | Za katero odločitev naročnik potrebuje informacije | Namen v BIMoblaku | Predaja | Odločitev naročnika do |
|---|---|---|---|---|
| M1 | Izbira izvajalca gradnje | Razpis | 26. 2. 2027 | 12. 3. 2027 |
| M2 | Začetek gradnje | Izvedba | 9. 4. 2027 | 23. 4. 2027 |

Naročnik ima za pregled 10 delovnih dni. Pred predajo mora vodilni izvajalec informacije sam preveriti in odobriti.

## 2. Zahtevane informacije

| Oznaka | Zahteva | Oblika | M1 | M2 |
|---|---|:-:|:-:|:-:|
| Z1 | Model arhitekture | IFC4 | ✓ | ✓ |
| Z2 | Model konstrukcije | IFC4 | ✓ | ✓ |
| Z3 | Tlorisi in prerez z merami in višinskimi kotami | PDF | ✓ | ✓ |
| Z4 | Fasade | PDF | ✓ | ✓ |
| Z5 | Opažni načrti | PDF | ✓ | ✓ |
| Z6 | Sheme oken in vrat | PDF | | ✓ |
| Z7 | Armaturni načrti | PDF | | ✓ |

## 3. Raven informacijskih potreb

Razdelitev sledi ISO 7817-1:2024: geometrija, podatki in dokumentacija. Zahtevajte samo podatke, ki jih boste uporabili.

| Element | Geometrija | Podatki za M1 | Dodatno za M2 | Dokumentacija |
|---|---|---|---|---|
| Zidovi | Točna lega, debelina in odprtine | Material, `IsExternal`, `LoadBearing` | `FireRating`, pri zunanjih `ThermalTransmittance` | Z3, Z5 |
| Plošče | Točna lega, debelina in odprtine | Material, `LoadBearing` | `FireRating` | Z3, Z5, Z7 |
| Stopnice | Število in mere stopnic | Material | – | Z3, Z5 |
| Okna in vrata | Lega in mera odprtine | Oznaka | `ThermalTransmittance` pri zunanjih | Z3, Z6 |
| Prostori | Obris in višina | Ime | Neto površina | Z3 |

## 4. Merila sprejema

| Merilo | Pogoj | Kako se preveri |
|---|---|---|
| K1 | Tlorisi in prerez imajo vse višinske kote. | Pregled PDF |
| K2 | Modeli imajo iste etaže in višine kot načrti. | Primerjava IFC in PDF |
| K3 | Med modeli in v njih ni nerešenih kolizij nad 1 cm³. | **Preverjanje kolizij** v pregledovalniku IFC |
| K4 | Vsaka revizija ima dogovorjeno oznako, kodo Uniclass in namen za mejnik. | Podrobnosti revizije, vsebina in [TIDP](TIDP.md) |
| K5 | Elementi imajo podatke iz 3. poglavja za ta mejnik. | Lastnosti elementov v IFC |
| K6 | Predane so vse informacije iz 2. poglavja za ta mejnik. | Primerjava z [MIDP](MIDP.md) |

Naročnik predajo zavrne, če katero merilo ni izpolnjeno, in v komentar vpiše oznako merila ter razlog.

**Besedilo za polje »Zahteve in merila sprejema« v zavihku Predaja:**

```text
EIR PILOT, mejnik M1. Merila K1–K6: vse višinske kote; iste etaže v modelih in načrtih; brez nerešenih kolizij nad 1 cm³; oznaka, koda Uniclass po TIDP in namen; podatki elementov za M1; popoln seznam po MIDP.
```

## 5. Pravila projekta

- **Skupno podatkovno okolje:** BIMoblak. Informacije, poslane po e-pošti, niso predane.
- **Oznake:** `Projekt-Stroka-Vrsta-Številka`, na primer `PILOT-ARC-DR-0001`. Dovoljene kode so v [BEP](BEP.md#5-oznake-in-klasifikacija).
- **Klasifikacija vsebine dokumentov.** Pri obeh mejnikih zahtevamo za vsako oddajo Z1–Z7 eno kodo [Uniclass](https://uniclass.thenbs.com/). Izvajalec opredeli kode v [BEP](BEP.md#5-oznake-in-klasifikacija) in jih vključi v [TIDP](TIDP.md). Pri pregledu primerjamo kodo oddane revizije z načrtovano kodo in dejansko vsebino.
- **Modeli:** enota meter, izhodišče v jugozahodnem vogalu hiše, kota ±0,00 je tlak pritličja. Absolutno višino vpišite iz geodetskega načrta.
- **Hramba:** 10 let po zadnjem sprejemu, v tem primeru do 23. 4. 2037. Rok potrdite glede na pogodbo in predpise ter ga vnesite v **Uredi projekt → Hrani do**.
- **Dostop:** vsaka oseba uporablja svoj račun. Javne povezave ustvarja samo vodja projekta.

## 6. Kaj zagotovi naročnik

- geodetski načrt in projektne pogoje do 8. 1. 2027,
- eno pooblaščeno osebo za sprejem predaj in njenega namestnika,
- odgovor na vprašanja ekipe v 3 delovnih dneh.

## 7. Kaj priloži ponudnik

Predlog [BEP](BEP.md), [matriko odgovornosti](MATRIKA.md) na ravni nalog, oceno usposobljenosti in zmogljivosti ekip ter glavna tveganja.
