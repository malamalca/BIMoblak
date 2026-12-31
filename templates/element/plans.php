<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
/** @var array<string, string> $site */
$order = ['controller' => 'Site', 'action' => 'pricing', '#' => 'narocilo'];
?>
<div class="plans">
    <section class="plan">
        <h3>Na vašem strežniku</h3>
        <p class="price">Brezplačno</p>
        <p>Odprta koda z licenco MIT. Potrebujete PHP 8.4 in MySQL ali MariaDB, za namestitev in nadgradnje skrbite
            sami.</p>
        <?= $this->Html->link('Navodila za namestitev', ['controller' => 'Site', 'action' => 'install'], [
            'class' => 'more',
        ]) ?>
    </section>
    <section class="plan hosted">
        <h3>Na našem strežniku</h3>
        <p class="price">25 € <span>na mesec na podjetje, brez DDV</span></p>
        <p>Namestitev in nadgradnje uredimo mi. Vi povežete svojo shrambo in dodate sodelavce.</p>
        <?php if ($site['email']) : ?>
            <?= $this->Html->link('Naroči gostovanje', $order, ['class' => 'button light']) ?>
        <?php endif; ?>
    </section>
</div>
