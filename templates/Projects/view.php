<?php
use App\Lib\CdeRole;
use App\Lib\Storage\StorageProvider;

$this->assign('title', $project->title);
$cde = ['controller' => 'Documents', $project->id];
?>
<small><?= h($project->company->name . ' / ' . $project->no) ?><?= $project->active ? '' : ' · Arhiv' ?><?=
    $project->retain_until ? ' · Hramba do ' . h($project->retain_until->i18nFormat('d. M. yyyy')) : '' ?></small>
<div class="row"><h1><?= h($project->title) ?></h1>
<?php if ($manage) : ?>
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
<div class="row"><h2><?= $manage ? 'Člani in pravice' : 'Moje pravice' ?></h2>
<?php if ($manage) : ?>
    <?= $this->Html->link('+ Dodaj sodelavca', ['action' => 'user', $project->id]) ?>
<?php endif; ?>
</div>
<?php if ($manage) :
    ?><p>Skrbniki podjetja imajo dostop do vseh faz. Zunanjim sodelavcem dodelite dostop po fazah.</p><?php
endif; ?>
<?php foreach ($members as $member) : ?>
    <article class="row">
        <div><strong><?= h($member->user->name) ?></strong>
            <p><?= h($member->user->company->name) ?><?=
                $member->user->active && $member->user->company->active ? '' : ' · Neaktiven' ?></p>
        </div>
        <div><?= h(CdeRole::labels()[$member->cde_role ?? ''] ?? 'Brez dostopa') ?>
            <p><?= h(implode(' · ', array_filter([$member->cde_discipline, ...(array)$member->cde_stages]))) ?></p>
        </div>
        <?php if ($manage) : ?>
            <div class="actions">
                <?= $this->Html->link('Pravice', ['action' => 'user', $project->id, $member->user_id]) ?>
                <?= $this->Form->postLink(
                    'Odstrani',
                    ['action' => 'revoke', $project->id, $member->user_id],
                    ['confirm' => 'Odstranim dostop do projekta?', 'class' => 'danger'],
                ) ?>
            </div>
        <?php endif; ?>
    </article>
<?php endforeach; ?>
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
