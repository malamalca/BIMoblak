<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$this->assign('title', 'CDE za BIM projekte, skupno podatkovno okolje');
$this->assign('description', 'BIMoblak je skupno podatkovno okolje (common data environment, CDE) za BIM projekte: '
    . 'modeli IFC, načrti in popisi z revizijami, pregledi in potrditvijo za gradnjo.');
$stages = [
    'IDZ' => 'Idejna zasnova', 'IDP' => 'Idejni projekt', 'DPP' => 'Projektni pogoji', 'DGD' => 'Gradbeno dovoljenje',
    'PZR' => 'Razpis', 'PZI' => 'Gradnja', 'PID' => 'Izvedena dela',
];
$states = [
    ['V pripravi', 'WIP', 'Projektanti delajo v mapi faze. Ko je načrt pripravljen, ga oddajo v pregled.'],
    ['V skupni rabi', 'Shared', 'Pregledovalec je revizijo odobril. Druge stroke jo uporabijo pri svojem delu.'],
    ['Objavljeno', 'Published', 'Vodja projekta je revizijo objavil za določen namen, na primer za gradnjo.'],
    ['Arhiv', 'Archive', 'Prejšnje revizije ostanejo na voljo skupaj s pripombami in odločitvami.'],
];
$documents = [
    ['A.02 Tloris pritličja', 'R03', 'Objavljeno'],
    ['A.10 Prerez A–A', 'R02', 'V skupni rabi'],
    ['Model konstrukcije.ifc', 'R04', 'V pregledu'],
    ['Popis gradbenih del', 'R01', 'V pregledu'],
];
?>
<section class="hero">
    <div class="intro">
        <h1>CDE za BIM projekte <br>od IDZ do PID</h1>
        <p>BIMoblak je skupno podatkovno okolje za modele, načrte in popise vseh faz. Vodi revizije, preglede in
            potrditve za gradnjo, datoteke pa ostanejo v vaši shrambi.</p>
        <?= $this->Html->link('Začni uporabljati', ['controller' => 'Site', 'action' => 'pricing'], [
            'class' => 'button',
        ]) ?>
    </div>
    <ol class="steps" aria-label="Faze projekta">
        <?php foreach ($stages as $code => $label) : ?>
            <li class="<?= h(strtolower($code)) ?>"><strong><?= h($code) ?></strong> <span><?= h($label) ?></span></li>
        <?php endforeach; ?>
    </ol>
</section>

<section class="band states">
    <h2 class="large">V CDE ima vsaka revizija jasno stanje</h2>
    <p>Skupno podatkovno okolje, angleško <span lang="en">common data environment</span> (CDE), je prostor, v katerem
        ekipa BIM projekta deli, pregleduje in objavlja modele ter dokumentacijo.</p>
    <ol class="columns">
        <?php foreach ($states as [$name, $term, $text]) : ?>
            <li>
                <h3><?= h($name) ?> <span lang="en"><?= h($term) ?></span></h3>
                <p><?= h($text) ?></p>
            </li>
        <?php endforeach; ?>
    </ol>
</section>

<section class="band idp split">
    <div>
        <h2>Začnete z mapo, ki jo že imate</h2>
        <p>Projekt povežete z mapo na strežniku Synology, v Nextcloudu, SharePointu, Dropboxu,
            storitvi Google Drive ali shrambi S3.
            S Connectorjem lahko povežete tudi mapo na računalniku ali v omrežju SMB.
            BIMoblak v njej najde izvožene načrte in modele ter jih vpiše v register.</p>
        <p>Popisi iz BIMquants in konstrukcije iz BIMcomposites pridejo v isti register.</p>
    </div>
    <div class="sheet">
        <table>
            <caption>Primer registra dokumentov</caption>
            <thead>
                <tr><th scope="col">Dokument</th><th scope="col">Revizija</th><th scope="col">Stanje</th></tr>
            </thead>
            <tbody>
            <?php foreach ($documents as [$name, $revision, $state]) : ?>
                <tr><th scope="row"><?= h($name) ?></th><td><?= h($revision) ?></td><td><?= h($state) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="band dgd split reverse">
    <div>
        <h2>Vsak pregled se konča z odločitvijo</h2>
        <p>Pripombe pripnete na načrt ali model. Nerešene prenesete v naslednjo revizijo, v druge programe pa jih
            izvozite v zapisu BCF.</p>
        <p>Za projekt lahko vklopite neodvisen pregled. Takrat oddajatelj ne more odobriti svoje revizije.</p>
    </div>
    <figure class="sheet review">
        <div class="note">
            <span class="pin" aria-hidden="true">1</span>
            <p><strong>Pregledovalec</strong><br>Vrata se odpirajo na evakuacijsko pot.</p>
        </div>
        <div class="note reply">
            <p><strong>Projektant</strong><br>Popravljeno v R03, krilo je obrnjeno v pisarno.</p>
        </div>
        <ul class="decisions" aria-label="Možne odločitve">
            <li>Odobri za skupno rabo</li><li>Vrni v popravek</li><li>Zavrni</li>
        </ul>
        <figcaption>Primer pripombe in odločitve</figcaption>
    </figure>
</section>

<section class="band pzi">
    <h2 class="large">Gradbišče vidi samo načrte, potrjene za gradnjo</h2>
    <div class="columns">
        <div>
            <h3>Koda QR na načrtu</h3>
            <p>Ob prijavi pokaže, ali je natisnjena revizija še veljavna, in vodi do trenutne.</p>
        </div>
        <div>
            <h3>Model v brskalniku</h3>
            <p>Modele IFC prerežete, izmerite in prehodite. Kolizije preverite na svojem računalniku.</p>
        </div>
        <div>
            <h3>Obvestila in potrditve</h3>
            <p>Prejemniki dobijo obvestilo o objavi, vodja projekta vidi, kdo je prejem potrdil.</p>
        </div>
    </div>
</section>

<section class="band pid split end">
    <h2>Ob predaji so vse odločitve že zapisane</h2>
    <div>
        <p>Stare revizije, pripombe in razlogi za zavrnitev ostanejo v zgodovini dokumenta. Zaključena faza ostane na
            voljo za branje. Prek vmesnika MCP lahko po njej išče tudi vaš pomočnik UI, z enakimi pravicami kot vi.</p>
        <?= $this->Html->link('Vse funkcije', ['controller' => 'Site', 'action' => 'features'], ['class' => 'more']) ?>
    </div>
</section>

<section class="page">
    <h2 class="large">Enak CDE, izberete samo gostovanje</h2>
    <?= $this->element('plans') ?>
</section>
