# Povezava z BIMquants

Vsako glavno poglavje popisa lahko v BIMoblaku dobi svoj dokument, stroko, oznako in zgodovino revizij. Izbira stroke velja za posamezen dokument. Poglavji istega projekta sta lahko na primer pod arhitekturo in pod gradbenimi konstrukcijami. Podpoglavja in postavke ostanejo del revizije pripadajočega glavnega poglavja.

## Povezovanje

1. V BIMquants kot skrbnik projekta odprite **Projekt → BIMoblak**. Pri glavnem poglavju izberite **Popis del brez cen → Ustvari ključ**. Ključ se prikaže samo ob izdaji.
2. V BIMoblaku kot vodja ali skrbnik izberite projekt, fazo in **Register → BIMquants**. Izberite stroko tega poglavja, vpišite oznako dokumenta, prilepite ključ in kliknite **Poveži in osveži**. Izbirate med strokami, ki so vključene v to fazo.
3. Postopek ponovite za vsako želeno glavno poglavje. Povezavo lahko vzpostavite pred prvo izdajo ali pozneje. Ob povezavi BIMoblak prevzame celotno zgodovino objavljenih revizij tega poglavja.
4. V BIMquants objavite revizijo poglavja ali zaprite projekt. Po potrditvi objave BIMquants pošlje podpisano obvestilo za vsako povezano poglavje. Odprti register osvežite s **F5**. Nova revizija čaka na pregled in ne nadomesti prejšnje objave v BIMoblaku do potrditve.

Za **predračun s cenami** v BIMquants ustvarite ločen ključ. V BIMoblaku pri povezavi označite možnost za prikaz cen. Predračun je drug dokument in cene vidijo vsi njegovi bralci. Običajen ključ izključi polja s cenami in zneski že v BIMquants. Naslovi, opisi in opombe ob izdaji so vidni v obeh različicah, zato vanje ne vpisujte zaupnih podatkov.

## Pripombe na poglavja in postavke

V **Pregledu** izbrane revizije lahko pristojni pregledovalec izbere **Pripomba na poglavje** pod naslovom poglavja ali podpoglavja. Pri poglavju s postavkami najprej razprite seznam. Za pripombo na posamezno postavko kliknite oblaček s plusom ob njenem opisu. Na zavihku **Pripombe** preverite izbiro, vpišite besedilo in kliknite **Shrani pripombo**.

Klik na pripombo odpre ustrezno poglavje in označi izbrano mesto. Klik na oštevilčeno oznako odpre pogovor. Pripombe ostanejo v BIMoblaku pri izbrani reviziji in so ločene za popis brez cen in predračun. Izvoz BCF vključuje številko in naslov izbranega poglavja ter pri pripombah na postavke še številko in naslov postavke.

## Delovanje

BIMoblak lokalno hrani identifikatorje, šifriran ključ, podatke o izdaji in pregledu. Ob vsakem odprtju prebere izbrano izdajo iz BIMquants. Popis vključuje poglavja, postavke, opise, količine in enote. Interne opombe, formule in delovne spremembe ostanejo v BIMquants. Excel in kopije na NAS se ne ustvarijo.

**Ustavi uvoz** v BIMoblaku ohrani dostop do obstoječih izdaj. **Prekliči dostop** v BIMquants onemogoči tudi branje starih izdaj. Za zamenjavo ključa ga ponovno vnesite v isti fazi, stroki in načinu prikaza cen. Povezava ohrani oznako in zgodovino. Ponovno prejeto obvestilo ne ustvari dvojnika.

## Nastavitev strežnikov

- V obeh aplikacijah zaženite `php bin/cake.php migrations migrate` in `php bin/cake.php cache clear _cake_model_`. Nadgradnja BIMoblaka ohrani povezave BIMcomposites.
- V BIMoblaku nastavite `BIMQUANTS_URL`, v BIMquants pa `BIMOBLAK_URL`. Uporabite osnovni naslov HTTPS z morebitno podmapo. Lokalno je dovoljen tudi HTTP na localhost ali 127.0.0.1. Naslova morata biti dosegljiva s strežnikov in za odpiranje izvornih revizij tudi iz brskalnika.
- Uskladite uri strežnikov in ohranite glave `X-Bim-Token`, `X-Bim-Time` ter `X-Bim-Signature` brez beleženja njihovih vrednosti. Sprememba soli BIMoblaka ali osnovnega naslova BIMquants zahteva ponoven vnos ključa.
- Če obvestilo ne prispe, lahko vodja v registru odpre **Podatki dokumenta** (ikona ⓘ) in ob oznaki BIMquants izbere **Osveži izdaje**. Obstoječi strežniški ukaz `php bin/cake.php cde scan` preveri aktivne povezave, ki se vsaj 15 minut niso uspešno uskladile. Za samodejno nadomeščanje izpuščenih obvestil mora ukaz teči po urniku.
