<?php $this->assign('title', $user->isNew() ? 'Nov uporabnik' : 'Uredi uporabnika'); ?>
<article class="editor">
<small><?= h($company->name) ?></small>
<h1><?= $this->fetch('title') ?></h1>
<?= $this->Form->create($user, ['type' => 'post']) ?>
<?= $this->Form->control('name', ['label' => 'Ime in priimek']) ?>
<?= $this->Form->control('email', ['type' => 'email', 'label' => 'E-naslov']) ?>
<?= $this->element('new_password', ['creating' => $user->isNew(), 'required' => $user->isNew()]) ?>
<?php if ($this->getCurrentUser()->isSystem()) : ?>
    <?= $this->Form->control('role', [
        'label' => 'Vloga v podjetju',
        'options' => ['member' => 'Član', 'admin' => 'Skrbnik podjetja'],
    ]) ?>
<?php endif; ?>
<?= $this->Form->control('active', ['label' => 'Aktiven račun', 'default' => true]) ?>
<?= $this->Form->button('Shrani uporabnika') ?>
<?= $this->Form->end() ?>
</article>
