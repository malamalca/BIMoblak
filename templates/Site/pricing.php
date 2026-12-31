<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
/** @var array<string, string> $site */
$this->assign('title', 'Cenik CDE za BIM projekte');
$this->assign('description', 'CDE za BIM projekte je na vašem strežniku brezplačen. Gostovanje skupnega podatkovnega '
    . 'okolja pri nas stane 25 € na mesec na podjetje, brez DDV.');
$rows = [
    ['Funkcije', 'Vse', 'Vse'],
    ['Strežnik in baza podatkov', 'Pri vas', 'Pri nas'],
    ['Namestitev in nadgradnje', 'Uredite sami', 'Uredimo mi'],
    ['Datoteke projektov', 'V vaši shrambi', 'V vaši shrambi'],
    ['Izvorna koda', 'Odprta, licenca MIT', 'Odprta, licenca MIT'],
];
$subject = rawurlencode('Naročilo gostovanja BIMoblak');
?>
<section class="page">
    <h1>Enak CDE, izberete samo gostovanje</h1>
    <?= $this->element('plans') ?>
</section>

<section class="page compare">
    <h2>Kdo skrbi za kaj</h2>
    <div class="scroll" tabindex="0" role="region" aria-label="Primerjava gostovanja">
        <table>
            <thead>
                <tr><td></td><th scope="col">Na vašem strežniku</th><th scope="col">Na našem strežniku</th></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as [$name, $own, $hosted]) : ?>
                <tr><th scope="row"><?= h($name) ?></th><td><?= h($own) ?></td><td><?= h($hosted) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php if ($site['email']) : ?>
<section class="band pid" id="narocilo">
    <h2>Kako začnete z gostovanjem</h2>
    <ol class="columns">
        <li>
            <h3>Pišete nam</h3>
            <p>Navedite ime podjetja ter ime in e-naslov osebe, ki bo skrbnik.</p>
        </li>
        <li>
            <h3>Odpremo vaš račun</h3>
            <p>Skrbnik se prijavi in doda uporabnike podjetja.</p>
        </li>
        <li>
            <h3>Povežete shrambo</h3>
            <p>Izberete mapo podjetja in ustvarite prvi projekt.</p>
        </li>
    </ol>
    <a class="button light" href="mailto:<?= h($site['email']) ?>?subject=<?= $subject ?>">Pošlji naročilo</a>
</section>
<?php endif; ?>
