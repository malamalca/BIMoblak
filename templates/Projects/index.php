<?php
$this->assign('title', $archive ? 'Arhiv projektov' : 'Projekti');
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
<nav class="views" aria-label="Stanje projektov">
    <?= $this->Html->link('Aktivni', ['action' => 'index'], $archive ? [] : ['aria-current' => 'page']) ?>
    <?= $this->Html->link(
        'Arhiv',
        ['action' => 'index', '?' => ['archive' => 1]],
        $archive ? ['aria-current' => 'page'] : [],
    ) ?>
</nav>
<?php if ($projects->isEmpty() && $archive) : ?>
    <article>Ni arhiviranih projektov.</article>
<?php elseif ($projects->isEmpty()) : ?>
    <article><h2>Ni aktivnih projektov</h2>
    <p><?= $me->isSystem() ? 'V razdelku Podjetja najprej dodajte podjetje, nato njegove uporabnike in projekt.' :
        ($me->isAdmin()
            ? 'Dodajte projekt in določite člane ekipe.'
            : 'Za dostop skrbniku projekta posredujte kodo iz svojega računa.') ?></p></article>
<?php endif; ?>
<?php foreach ($projects as $project) : ?>
<div class="project-item">
    <a class="row project-row" href="<?= $this->Url->build([
        'controller' => 'Documents', 'action' => 'index', $project->id,
    ]) ?>">
        <svg aria-hidden="true"><use href="#building"/></svg>
        <div>
            <strong><?= h($project->title) ?></strong>
            <p><?= h(implode(' · ', array_filter([$project->no, $project->company->name]))) ?></p>
        </div>
        <?php if ($archive || !$project->space) : ?>
            <span class="tag"><?= $archive ? 'Samo za branje' : 'Brez mape' ?></span>
        <?php endif; ?>
    </a>
    <?php if ($me->manages($project->owner_id)) : ?>
        <?php if (!$archive && !empty($project->space->integrity_report['count'])) : ?>
            <?= $this->Html->link(__('File integrity') . ' · ' . $project->space->integrity_report['count'], [
                'action' => 'storage', $project->id, '#' => 'integrity',
            ], ['class' => 'danger']) ?>
        <?php endif; ?>
        <?= $this->Html->link('Upravljaj', ['action' => 'view', $project->id], [
            'aria-label' => 'Upravljaj projekt ' . $project->title,
        ]) ?>
    <?php endif; ?>
</div>
<?php endforeach; ?>
