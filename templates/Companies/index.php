<?php $this->assign('title', 'Podjetja'); ?>
<div class="row">
    <h1>Podjetja</h1>
    <?= $this->Html->link('+ Novo podjetje', ['action' => 'edit'], ['class' => 'btn', 'role' => 'button']) ?>
</div>
<?php if ($companies->isEmpty()) : ?>
<article>Dodajte prvo podjetje in mu določite skrbnika v razdelku Uporabniki.</article>
<?php endif; ?>
<?php foreach ($companies as $company) : ?>
<article class="row">
    <div><strong><?= h($company->name) ?></strong>
        <p><?= $company->active ? 'Aktivno' : 'Onemogočeno' ?> · <?= h($company->id) ?></p>
    </div>
    <div class="actions">
        <?php if ($company->active) : ?>
            <?= $this->Html->link('Uporabniki', ['controller' => 'Users', 'action' => 'index', $company->id]) ?>
            <?= $this->Html->link('Shramba', ['action' => 'storage', $company->id]) ?>
            <?= $this->Html->link('+ Projekt', [
                'controller' => 'Projects', 'action' => 'edit',
                '?' => ['company' => $company->id],
            ]) ?>
        <?php endif; ?>
        <?= $this->Html->link('Uredi', ['action' => 'edit', $company->id]) ?>
    </div>
</article>
<?php endforeach; ?>
