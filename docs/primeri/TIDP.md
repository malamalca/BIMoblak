# Načrta oddaj ekip (TIDP) – primer

Projekt `PILOT`, Vzorčna hiša, faza PZI. Vsaka ekipa vodi svoj načrt (ISO 19650-2, 5.4.4). Vsi datumi so v letu 2027. Trajanje je v delovnih dneh, brez vikendov in praznikov 8. 2. in 29. 3.

**Oddaja** je dan, ko ekipa preverjeni dokument odda v revizijo. Raven informacijskih potreb določa [EIR, 3. poglavje](EIR.md#3-raven-informacijskih-potreb), za stolpec mejnika M1 oziroma M2. Stolpec **Uniclass** določa kodo, ki jo projektant izbere na kartici dokumenta. Pomen kod je v [BEP, 5. poglavje](BEP.md#5-oznake-in-klasifikacija).

## 1. Arhitektura (ARC)

Vodi in izdela: projektant ARC.

| Mejnik | Oznaka | Naziv | Uniclass | Oblika | Predhodniki | Trajanje | Začetek | Oddaja |
|---|---|---|---|---|---|--:|--:|--:|
| M1 | PILOT-ARC-M3-0001 | Model arhitekture | `PM_40_35_04` | IFC | Geodetski načrt | 15 | 11. 1. | 29. 1. |
| M1 | PILOT-ARC-DR-0002 | Fasade | `PM_40_40_27` | PDF | ARC-M3-0001 | 5 | 1. 2. | 5. 2. |
| M1 | PILOT-ARC-DR-0001 | Tlorisa in prerez A–A | `PM_40_40_34` | PDF | ARC-M3-0001, STR-M3-0001 | 5 | 15. 2. | 19. 2. |
| M2 | PILOT-ARC-M3-0001 | Model arhitekture | `PM_40_35_04` | IFC | Sprejem M1 | 5 | 15. 3. | 19. 3. |
| M2 | PILOT-ARC-DR-0002 | Fasade | `PM_40_40_27` | PDF | ARC-M3-0001 | 3 | 22. 3. | 24. 3. |
| M2 | PILOT-ARC-DR-0003 | Sheme oken in vrat | `Ss_25_30` | PDF | ARC-M3-0001 | 2 | 25. 3. | 26. 3. |
| M2 | PILOT-ARC-DR-0001 | Tlorisa in prerez A–A | `PM_40_40_34` | PDF | ARC-M3-0001, STR-M3-0001 | 4 | 30. 3. | 2. 4. |

## 2. Konstrukcija (STR)

Vodi in izdela: projektant STR.

| Mejnik | Oznaka | Naziv | Uniclass | Oblika | Predhodniki | Trajanje | Začetek | Oddaja |
|---|---|---|---|---|---|--:|--:|--:|
| M1 | PILOT-STR-M3-0001 | Model konstrukcije | `PM_40_35_83` | IFC | ARC-M3-0001 | 9 | 1. 2. | 12. 2. |
| M1 | PILOT-STR-DR-0001 | Opažni načrti | `TE_10` | PDF | STR-M3-0001 | 5 | 15. 2. | 19. 2. |
| M2 | PILOT-STR-M3-0001 | Model konstrukcije | `PM_40_35_83` | IFC | ARC-M3-0001 | 5 | 22. 3. | 26. 3. |
| M2 | PILOT-STR-DR-0001 | Opažni načrti | `TE_10` | PDF | STR-M3-0001 | 2 | 30. 3. | 31. 3. |
| M2 | PILOT-STR-DR-0002 | Armaturni načrti | `Pr_20_96_71` | PDF | STR-M3-0001, STR-DR-0001 | 2 | 1. 4. | 2. 4. |

## Pravila

- Predhodnik mora biti odobren za skupno rabo, preden ga druga stroka uporabi. Vodja ga preveri še isti dan.
- Ekipa zamudo sporoči vodji takoj, ko jo pričakuje. Vodja nato popravi [MIDP](MIDP.md).
- Nov dokument najprej vpišite v TIDP in [matriko odgovornosti](MATRIKA.md), šele nato ga oddajte.
