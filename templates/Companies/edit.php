<?php $this->assign('title', $company->isNew() ? 'Novo podjetje' : 'Uredi podjetje'); ?>
<article class="editor">
<h1><?= $this->fetch('title') ?></h1>
<?= $this->Form->create($company, ['type' => 'post']) ?>
<?= $this->Form->control('name', ['label' => 'Naziv podjetja']) ?>
<?= $this->Form->control('active', ['type' => 'checkbox', 'label' => 'Aktivno podjetje', 'default' => true]) ?>
<p>Če podjetje onemogočite, se njegovi uporabniki ne morejo prijaviti.
    Njegovi projekti bodo nedostopni tudi za zunanje sodelavce.</p>
<?= $this->Form->button('Shrani podjetje') ?>
<?= $this->Form->end() ?>
</article>
