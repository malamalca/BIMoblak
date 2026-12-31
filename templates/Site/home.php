<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$this->assign('title', 'Projektna dokumentacija od IDZ do PID');
$this->assign('description', 'Načrti, modeli in popisi vseh faz na enem mestu, z revizijami, pregledi in potrditvijo '
    . 'za gradnjo. Datoteke ostanejo v vaši shrambi.');
$stages = [
    'IDZ' => 'Idejna zasnova', 'IDP' => 'Idejni projekt', 'DPP' => 'Projektni pogoji', 'DGD' => 'Gradbeno dovoljenje',
    'PZR' => 'Razpis', 'PZI' => 'Gradnja', 'PID' => 'Izvedena dela',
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
        <h1>Vsa projektna <br>dokumentacija <br>od IDZ do PID</h1>
        <p>Načrti, modeli in popisi vseh faz na enem mestu, z revizijami, pregledi in potrditvijo za gradnjo.
            Datoteke ostanejo v vaši shrambi.</p>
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

<section class="band idp split">
    <div>
        <h2>Začnete z mapo, ki jo že imate</h2>
        <p>Projekt povežete z mapo na strežniku Synology, v Nextcloudu, SharePointu ali Dropboxu. BIMoblak v njej
            najde izvožene načrte in modele ter jih vpiše v register.</p>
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
    <h2 class="large">Enake funkcije, izberete samo gostovanje</h2>
    <?= $this->element('plans') ?>
</section>
