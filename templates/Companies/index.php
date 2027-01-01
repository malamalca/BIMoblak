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
    <div class="actions row-actions">
        <?php if ($company->active) : ?>
            <?= $this->rowAction('team', 'Uporabniki · ' . $company->name, [
                'controller' => 'Users', 'action' => 'index', $company->id,
            ]) ?>
            <?= $this->rowAction('drive', 'Shramba · ' . $company->name, ['action' => 'storage', $company->id]) ?>
            <?= $this->rowAction('add-project', 'Dodaj projekt · ' . $company->name, [
                'controller' => 'Projects', 'action' => 'edit',
                '?' => ['company' => $company->id],
            ]) ?>
        <?php endif; ?>
        <?= $this->rowAction('edit', 'Uredi podjetje ' . $company->name, ['action' => 'edit', $company->id]) ?>
    </div>
</article>
<?php endforeach; ?>
