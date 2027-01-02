<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$this->assign('title', 'Funkcije CDE za BIM projekte');
$this->assign('description', 'Kaj zna CDE za BIM projekte: register dokumentov, pregledi s pripombami BCF, modeli IFC '
    . 'v brskalniku, pogled za gradbišče in povezava z vašo shrambo.');
$groups = [
    ['idp', 'Register dokumentov', [
        'Ena oznaka, vse revizije' => 'Dokument ima številko, naziv, lokacijo in odgovornega projektanta. Ko '
            . 'datoteko preimenujete, jo znova povežete in zgodovina ostane.',
        'Samodejni vpis' => 'Izvožene datoteke PDF, IFC, IFCZIP in DWG se po pregledu map same vpišejo v register.',
        'Stanje dokumenta' => 'Vidite, kaj je v pripravi, v pregledu, v skupni rabi ali objavljeno. Filter pokaže '
            . 'tudi datoteke, spremenjene po zadnji oddaji.',
        'Popisi in sestave' => 'Izdaje iz BIMquants in BIMcomposites pregledujete z enakim postopkom kot načrte. '
            . 'Popis je lahko brez cen.',
    ]],
    ['dgd', 'Pregledi in pripombe', [
        'Odločitev z razlogom' => 'Pregledovalec revizijo odobri za skupno rabo, vrne v popravek ali zavrne. Za '
            . 'vrnitev in zavrnitev mora vpisati razlog.',
        'Pripombe na pravem mestu' => 'Pripnete jih na list PDF, sliko ali površino modela IFC in o njih razpravljate.',
        'Prenos v novo revizijo' => 'Pri naslednji oddaji pregledovalec vidi nerešene pripombe. Označi jih kot '
            . 'popravljene ali jih prenese.',
        'Izvoz BCF' => 'Pripombe prenesete v zapisu BCF 2.1 za programe, ki ga podpirajo.',
        'Neodvisen pregled' => 'Če ga vklopite, oddajatelj ne more odobriti ali objaviti svoje revizije.',
    ]],
    ['pzr', 'Modeli IFC', [
        'Ogled v brskalniku' => 'Več modelov iste faze prikažete skupaj, pregledate lastnosti elementov in naredite '
            . 'prerez.',
        'Merjenje' => 'Razdalje in površine merite neposredno na modelu, s pripenjanjem na oglišča.',
        'Sprehod' => 'Po stavbi se premikate v višini oči, tudi po stopnicah in skozi vrata.',
        'Kolizije' => 'Zadetke razvrsti po prostornini preseka, seznam izvozite v CSV. Pregled išče telesa, ki se '
            . 'sekajo. Stikov in premajhnih odmikov ne preverja.',
    ]],
    ['pzi', 'Gradbišče', [
        'Samo veljavno' => 'Gradbišče vidi trenutne revizije PZI, ki jih je vodja projekta izrecno potrdil za gradnjo.',
        'Koda QR' => 'Natisnete jo z načrtom. Po prijavi pokaže, ali je revizija še veljavna.',
        'Obvestila' => 'O objavi obvesti prejemnike po e-pošti. Prejem potrdijo v aplikaciji.',
        'Javna povezava' => 'Zunanjemu sodelavcu pošljete povezavo do zadnje revizije v skupni rabi. Prenese jo brez '
            . 'prijave, povezavo lahko kadar koli prekličete.',
    ]],
    ['idz', 'Shramba in dostop', [
        'Sedem možnosti' => 'Podjetje poveže Synology, Nextcloud, SharePoint, Dropbox, Google Drive ali shrambo S3. '
            . 'Z BIMoblak Connectorjem lahko uporabi tudi lokalno ali omrežno mapo SMB.',
        'Vloge po fazah in strokah' => 'Sodelavcu dodelite vlogo in faze, projektantu tudi stroko. Vsak vidi samo '
            . 'tisto, do česar ima dostop.',
        'Omrežne mape' => 'Na strežniku Synology lahko z vlogami uskladite tudi dostop do omrežnih map. Drugje '
            . 'pravice map urejate v sami shrambi.',
        'Word in Excel' => 'V SharePointu ju lahko hranite, revizije pa iz njiju ne morete oddati, ker SharePoint '
            . 'spremeni vsebino datoteke.',
    ]],
    ['pid', 'Sledljivost in pomočniki UI', [
        'Dnevnik dejavnosti' => 'Zapisane so oddaje, odločitve, objave, preklici in prenosi prek portala.',
        'Nespremenjene revizije' => 'Vsaka oddaja shrani svojo kopijo s kontrolno vsoto. Poznejše urejanje delovne '
            . 'datoteke je ne spremeni.',
        'Povezava MCP' => 'Pomočnik UI poišče dokument, prebere pripombe ali pripravi oddajo z vašimi pravicami. '
            . 'Orodja za pisanje najprej vrnejo predogled.',
    ]],
];
?>
<section class="page lead">
    <h1>Od oddaje načrta do potrditve za gradnjo</h1>
    <p>BIMoblak je skupno podatkovno okolje (CDE) za BIM projekte. Vse funkcije so vključene pri
        samostojnem in pri našem gostovanju.</p>
</section>
<?php foreach ($groups as [$color, $title, $items]) : ?>
    <section class="group">
        <h2 class="<?= h($color) ?>"><?= h($title) ?></h2>
        <dl>
            <?php foreach ($items as $name => $text) : ?>
                <div><dt><?= h($name) ?></dt><dd><?= h($text) ?></dd></div>
            <?php endforeach; ?>
        </dl>
    </section>
<?php endforeach; ?>
<section class="page">
    <h2 class="large">Preizkusite ga na svojem projektu</h2>
    <?= $this->Html->link('Poglej cenik', ['controller' => 'Site', 'action' => 'pricing'], ['class' => 'button']) ?>
</section>
