# Skupni načrt oddaj (MIDP) – primer

Projekt `PILOT`, Vzorčna hiša, faza PZI. Vodja ga sestavi iz [načrtov ekip](TIDP.md) (ISO 19650-2, 5.4.5). Različica 1, 4. 1. 2027. Vsi datumi so v letu 2027.

## 1. Mejnika

| Korak | Odgovoren | M1 · Razpis | M2 · Izvedba |
|---|---|--:|--:|
| Zadnja oddaja ekip | ARC, STR | 19. 2. | 2. 4. |
| Usklajevanje in popravki | Vodja, ARC, STR | 22. 2. – 23. 2. | 5. 4. – 6. 4. |
| Preverjanje meril in objava | Vodja | 24. 2. – 26. 2. | 7. 4. – 9. 4. |
| Predaja naročniku | Vodja | 26. 2. | 9. 4. |
| Odločitev naročnika do | Naročnik | 12. 3. | 23. 4. |

## 2. Dokumenti

Stanje vodite sproti: načrtovano, v delu, v skupni rabi, objavljeno, predano, sprejeto. V stolpec **Revizija** vpišite točno predano revizijo, na primer R02.

| Mejnik | Oznaka | Naziv | Ekipa | Predhodniki | Oddaja ekipe | Revizija | Stanje |
|---|---|---|---|---|--:|---|---|
| M1 | PILOT-ARC-M3-0001 | Model arhitekture | ARC | Geodetski načrt | 29. 1. | | Načrtovano |
| M1 | PILOT-ARC-DR-0002 | Fasade | ARC | ARC-M3-0001 | 5. 2. | | Načrtovano |
| M1 | PILOT-STR-M3-0001 | Model konstrukcije | STR | ARC-M3-0001 | 12. 2. | | Načrtovano |
| M1 | PILOT-ARC-DR-0001 | Tlorisa in prerez A–A | ARC | ARC-M3-0001, STR-M3-0001 | 19. 2. | | Načrtovano |
| M1 | PILOT-STR-DR-0001 | Opažni načrti | STR | STR-M3-0001 | 19. 2. | | Načrtovano |
| M2 | PILOT-ARC-M3-0001 | Model arhitekture | ARC | Sprejem M1 | 19. 3. | | Načrtovano |
| M2 | PILOT-ARC-DR-0002 | Fasade | ARC | ARC-M3-0001 | 24. 3. | | Načrtovano |
| M2 | PILOT-ARC-DR-0003 | Sheme oken in vrat | ARC | ARC-M3-0001 | 26. 3. | | Načrtovano |
| M2 | PILOT-STR-M3-0001 | Model konstrukcije | STR | ARC-M3-0001 | 26. 3. | | Načrtovano |
| M2 | PILOT-STR-DR-0001 | Opažni načrti | STR | STR-M3-0001 | 31. 3. | | Načrtovano |
| M2 | PILOT-ARC-DR-0001 | Tlorisa in prerez A–A | ARC | ARC-M3-0001, STR-M3-0001 | 2. 4. | | Načrtovano |
| M2 | PILOT-STR-DR-0002 | Armaturni načrti | STR | STR-M3-0001, STR-DR-0001 | 2. 4. | | Načrtovano |

**Kritična pot** je pri obeh mejnikih ista: model arhitekture → model konstrukcije → tlorisa in prerez → usklajevanje → predaja. V načrtu ni rezerve, zato zamuda modela arhitekture premakne tudi predajo.

## 3. Kako načrt povežete z BIMoblakom

1. Pri oddaji izberite namen iz mejnika: **Razpis** za M1 in **Izvedba** za M2.
2. Po objavi vpišite revizijo in stanje v zgornjo tabelo.
3. Pred predajo primerjajte vse vrstice mejnika z izbranimi revizijami v **Predaja → Nova predaja**.
4. Ob spremembi rokov povečajte različico načrta in obvestite ekipi ter naročnika.

BIMoblak še ne prikaže dokumentov, ki niso bili oddani. Zato manjkajoče oddaje in zamude spremljajte v tej tabeli.

[Pilot](../PILOT.md) iz mejnika M1 preizkusi samo `PILOT-ARC-DR-0001` in `PILOT-STR-M3-0001`, zato v pilotu merilo K6 velja le zanju.
