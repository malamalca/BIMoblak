<?php
use App\Lib\Storage\StorageProvider;

$this->assign('title', $project->title);
$cde = ['controller' => 'Documents', $project->id];
$team = in_array($this->getRequest()->getQuery('tab'), ['users', 'usrs'], true);
?>
<small><?= h($project->company->name . ' / ' . $project->no) ?><?= $project->active ? '' : ' · Arhiv' ?><?=
    $project->retain_until ? ' · Hramba do ' . h($project->retain_until->i18nFormat('d. M. yyyy')) : '' ?></small>
<div class="row"><h1><?= h($project->title) ?></h1>
<?php if ($manage && !$team) : ?>
    <?= $this->Html->link('Uredi projekt', ['action' => 'edit', $project->id]) ?>
    <?php if ($project->active) : ?>
        <?= $this->Form->postLink('Arhiviraj projekt', ['action' => 'archive', $project->id], [
            'confirm' => 'Arhiviram projekt? Dokumentacija bo članom na voljo samo za branje.',
        ]) ?>
    <?php else : ?>
        <?= $this->Form->postLink('Ponovno aktiviraj', ['action' => 'restore', $project->id]) ?>
    <?php endif; ?>
<?php endif; ?>
</div>
<nav class="views" aria-label="Upravljanje projekta">
    <?= $this->Html->link('Projekt', ['action' => 'view', $project->id], $team ? [] : ['aria-current' => 'page']) ?>
    <?= $this->Html->link($manage ? 'Sodelavci in pravice' : 'Moje pravice', [
        'action' => 'view', $project->id, '?' => ['tab' => 'users'],
    ], $team ? ['aria-current' => 'page'] : []) ?>
</nav>
<?php
if ($team) {
    echo $this->element('project_members');

    return;
}
?>
<article>
    <h2>Projektna dokumentacija</h2>
    <div class="actions">
        <?= $this->Html->link('Pregled projekta', ['action' => 'overview', $project->id]) ?>
    <?php if ($project->space) : ?>
        <?= $this->Html->link('Odpri CDE', $cde + ['action' => 'index'], ['class' => 'btn', 'role' => 'button']) ?>
        <?php if ($manage && $project->active) : ?>
            <?= $this->Html->link('Faze in discipline', ['action' => 'setup', $project->id]) ?>
            <?= $this->Html->link('Shramba in sinhronizacija', ['action' => 'storage', $project->id]) ?>
            <?php if (StorageProvider::supportsSmb($project->owner_id)) : ?>
                <?= $this->Html->link('Pravice NAS', ['action' => 'permissions', $project->id]) ?>
            <?php endif; ?>
        <?php endif; ?>
    <?php elseif ($manage && $project->active) : ?>
        <?= $this->Form->postLink('Ustvari mapo CDE', ['action' => 'create', $project->id], [
            'class' => 'btn', 'role' => 'button',
        ]) ?>
        <?= $this->Html->link('Poveži obstoječo mapo', ['action' => 'setup', $project->id]) ?>
    <?php else : ?>
        Projekt še nima povezane mape.
    <?php endif; ?>
    </div>
</article>
<?php if ($manage) : ?>
    <details class="editor delete-project">
        <summary class="danger">Izbriši projekt</summary>
        <?php if ($project->retained()) : ?>
            <p>Rok hrambe še teče, zato projekta ni mogoče izbrisati do vključno
                <?= h($project->retain_until->i18nFormat('d. M. yyyy')) ?>.</p>
        <?php else : ?>
            <?= $this->Form->create(null, ['url' => ['action' => 'delete', $project->id]]) ?>
            <p>Iz BIMoblaka boste trajno izbrisali projekt, članstva, register dokumentov, zgodovino revizij,
                komentarje in dnevnik dejavnosti. Datoteke v zunanji shrambi bodo ostale nedotaknjene.</p>
            <?= $this->Form->control('confirm_no', [
                'label' => 'Za potrditev vpišite oznako projekta ' . $project->no,
                'required' => true, 'autocomplete' => 'off',
            ]) ?>
            <?= $this->Form->button('Trajno izbriši projekt') ?>
            <?= $this->Form->end() ?>
        <?php endif; ?>
    </details>
<?php endif; ?>
