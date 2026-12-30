<?php $this->assign('title', 'Prijava'); ?>
<article class="editor login">
<h1>Prijava</h1>
<?= $this->Form->create() ?>
<?= $this->Form->control('email', [
    'type' => 'email',
    'label' => 'E-naslov',
    'autocomplete' => 'username',
    'required' => true,
]) ?>
<?= $this->Form->control('password', ['label' => 'Geslo', 'autocomplete' => 'current-password', 'required' => true]) ?>
<?= $this->Form->control('remember_me', ['type' => 'checkbox', 'label' => 'Zapomni si me za 30 dni']) ?>
<?= $this->Form->button('Prijavi se') ?>
<?= $this->Form->end() ?>
</article>
