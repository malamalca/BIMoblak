<?php
$this->assign('title', 'Projekti');
$me = $this->getCurrentUser();
?>
<div class="row"><h1>Projekti</h1>
<?php if ($me->isSystem()) : ?>
    <?= $this->Html->link('Upravljanje podjetij', ['controller' => 'Companies', 'action' => 'index'], [
        'class' => 'btn', 'role' => 'button',
    ]) ?>
<?php elseif ($me->isAdmin()) : ?>
    <?= $this->Html->link('+ Nov projekt', ['action' => 'edit'], ['class' => 'btn', 'role' => 'button']) ?>
<?php endif; ?>
</div>
<?php if ($projects->isEmpty()) : ?>
    <article><h2>Ni še projektov</h2>
    <p><?= $me->isSystem() ? 'V razdelku Podjetja najprej dodajte podjetje, nato njegove uporabnike in projekt.' :
        ($me->isAdmin()
            ? 'Dodajte projekt in določite člane ekipe.'
            : 'Za dostop skrbniku projekta posredujte kodo iz svojega računa.') ?></p></article>
<?php endif; ?>
<?php foreach ($projects as $project) : ?>
    <a class="row project-row" href="<?= $this->Url->build([
        'controller' => 'Documents', 'action' => 'index', $project->id,
    ]) ?>">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 21h20M5 21V4h9v17m0-12h5v12M8 8h2m-2 4h2m-2 4h2"/></svg>
        <div>
            <strong><?= h($project->title) ?></strong>
            <p><?= h(implode(' · ', array_filter([$project->no, $project->company->name]))) ?></p>
        </div>
        <?php if (!$project->active || !$project->space) : ?>
            <span class="tag"><?= !$project->active ? 'Arhiv' : 'Brez mape' ?></span>
        <?php endif; ?>
    </a>
<?php endforeach; ?>
