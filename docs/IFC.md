# Preverjanje kolizij v modelih IFC

1. Odprite predogled delovne datoteke ali revizije IFC oziroma IFCZIP. Za primerjavo več modelov pod pregledovalnikom v razdelku **Modeli** označite še dostopne revizije iste faze. Preverite, da so modeli v skupnem koordinatnem sistemu in se v pogledu pravilno poravnajo.
2. Izberite obseg pregleda. Pri enem modelu je izbrano **Znotraj vsakega modela**. Pri več modelih je privzeto izbrano **Med modeli**, kar izključi pare iz iste datoteke. **Vsi vidni elementi** združi obe vrsti preverjanja. Nastavitev prereza vpliva samo na prikaz.
3. Nastavite **Najmanjši presek** v cm³ in kliknite **Preveri kolizije**. Privzeti prag je 1 cm³. Pri vrednosti 0 se upošteva vsak presek nad računsko mejo 0,000001 cm³. Gumb **Prekliči** ustavi izračun.
4. Zadetki so urejeni od največje prostornine do najmanjše. V iskalnik vpišite del imena modela, ime ali tip elementa, ExpressID (na primer `#14`) ali GlobalId.
5. Klik na vrstico izklopi prerez in približa izbrani par. Element A je rdeč, element B moder, njun presek pa oranžen. Pri zelo zahtevni geometriji se po zapolnitvi pomnilnika za prikaz presekov izriše oranžen okvir. S puščicama v legendi prehajate med zadetki. **Osnovni pogled** spet pokaže vse vključene modele.
6. **Izvozi CSV** prenese filtrirane zadetke z vseh strani seznama. Vsaka vrstica vsebuje oznaki modelov, ExpressID, GlobalId, tip in ime obeh elementov, prostornino preseka v cm³ in koordinate IFC v metrih. Koordinate opisujejo središče okvirja preseka. Pri več ločenih presekih istega para je lahko ta točka med njimi.

Pregled teče lokalno v brskalniku. Sprememba izbire modelov, obsega ali praga počisti rezultate. Za poznejšo uporabo pred spremembo prenesite CSV. Pregled samodejno ne ustvari pripomb ali nalog.

## Kako razlagati rezultate

Pregled uporablja naloženo geometrijo fizičnih elementov `IfcElement`. Odprtine, virtualni elementi in prostori so izključeni. Deli istega elementa se pred primerjavo združijo. Kolizija pomeni, da si dva elementa delita prostornino. Stik ploskev in premajhen odmik sta izven obsega pregleda. Nekateri preklopi so projektirani namenoma, zato vsak zadetek presodite v kontekstu projekta.

Pri odprtih ali neveljavnih telesih razširite opozorilo za seznam modelov in številk elementov z nepreverjeno geometrijo. Če ima element tudi veljavne dele, so ti vključeni v izračun. Pri nepreverjenih parih ali doseženih 5.000 zadetkih je pregled nepopoln. CSV vključuje samo najdene kolizije. Za obsežne projekte preverite manjše skupine modelov.
