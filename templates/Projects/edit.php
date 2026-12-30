<?php $this->assign('title', $project->isNew() ? 'Nov projekt' : 'Uredi projekt'); ?>
<article class="editor">
<small><?= h($company->name) ?></small>
<h1><?= $this->fetch('title') ?></h1>
<?= $this->Form->create($project, ['type' => 'post']) ?>
<?= $this->Form->control('no', ['label' => 'Oznaka projekta']) ?>
<?= $this->Form->control('title', ['label' => 'Naziv projekta']) ?>
<?= $this->Form->control('active', ['label' => 'Aktiven projekt', 'default' => true]) ?>
<p>Arhivirani projekt ostane članom na voljo za branje.</p>
<?= $this->Form->button('Shrani projekt') ?>
<?= $this->Form->end() ?>
</article>
