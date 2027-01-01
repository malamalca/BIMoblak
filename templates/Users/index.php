<?php $this->assign('title', 'Uporabniki');
$me = $this->getCurrentUser(); ?>
<small><?= h($company->name) ?></small>
<div class="row"><h1>Uporabniki</h1>
<?= $this->Html->link('+ Nov uporabnik', ['action' => 'edit', $company->id], [
    'class' => 'btn', 'role' => 'button',
]) ?></div>
<?php if ($users->isEmpty()) : ?>
    <article>Dodajte skrbnika podjetja, ki bo urejal njegove projekte in uporabnike.</article>
<?php endif; ?>
<?php foreach ($users as $user) : ?>
<article class="row user-row">
    <div><strong><?= h($user->name) ?></strong><p><?= h($user->email) ?></p></div>
    <span class="tag"><?= $user->role === 'admin' ? 'Skrbnik' : 'Član' ?><?=
        $user->active ? '' : ' · Neaktiven' ?></span>
    <?php if ($me->isSystem() || !$user->isAdmin()) : ?>
        <?= $this->rowAction('edit', 'Uredi uporabnika ' . $user->name, [
            'action' => 'edit', $company->id, $user->id,
        ]) ?>
    <?php endif; ?>
</article>
<?php endforeach; ?>
