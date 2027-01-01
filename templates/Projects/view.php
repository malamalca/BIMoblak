<?php
declare(strict_types=1);

use App\Lib\Storage\StorageProvider;

$this->assign('title', $project->title);
$id = $project->id;
$team = in_array($this->getRequest()->getQuery('tab'), ['users', 'usrs'], true);
$configure = $manage && $project->active;
?>
<div class="project-panels project-detail">
    <div class="panel-heading">
        <h1><?= h($project->title) ?></h1>
        <?php if ($manage && !$team) : ?>
            <?= $this->Html->link('Uredi projekt', ['action' => 'edit', $id]) ?>
        <?php endif; ?>
    </div>
    <div class="project-meta">
        <span><?= h($project->company->name . ' · ' . $project->no) ?></span>
        <span class="tag <?= $project->active ? 'active' : '' ?>">
            <?= $project->active ? 'Aktiven' : 'Arhiv · Samo za branje' ?>
        </span>
        <?php if ($project->retain_until) : ?>
            <span>Hramba do <?= h($project->retain_until->i18nFormat('d. M. yyyy')) ?></span>
        <?php endif; ?>
    </div>
    <nav class="views" aria-label="Upravljanje projekta">
        <?= $this->Html->link('Projekt', ['action' => 'view', $id], $team ? [] : ['aria-current' => 'page']) ?>
        <?= $this->Html->link($manage ? 'Sodelavci in pravice' : 'Moje pravice', [
            'action' => 'view', $id, '?' => ['tab' => 'users'],
        ], $team ? ['aria-current' => 'page'] : []) ?>
    </nav>
    <?php if ($team) : ?>
        <?= $this->element('project_members') ?>
    <?php else : ?>
        <div class="project-access">
            <section class="project-panel project-documents">
                <h2><svg aria-hidden="true"><use href="#folder"/></svg>Projektna dokumentacija</h2>
                <?php if (!$project->space) : ?>
                    <p>Projekt še nima povezane mape.</p>
                <?php elseif ($manage) : ?>
                    <p>Projektna mapa · <strong><?= h($project->space->folder) ?></strong></p>
                    <?php if ($project->space->stages) : ?>
                        <nav aria-label="Pregled po fazah">
                            <?php foreach (array_keys($project->space->stages) as $code) : ?>
                                <?= $this->Html->link($code, [
                                    'action' => 'overview', $id, '?' => ['stage' => $code],
                                ]) ?>
                            <?php endforeach; ?>
                        </nav>
                    <?php else : ?>
                        <p>Projekt še nima izbranih faz.</p>
                    <?php endif; ?>
                <?php endif; ?>
                <div class="actions">
                    <?php if ($project->space) : ?>
                        <?= $this->Html->link('Odpri CDE', [
                            'controller' => 'Documents', 'action' => 'index', $id,
                        ], ['class' => 'btn', 'role' => 'button']) ?>
                    <?php elseif ($configure) : ?>
                        <?= $this->Form->postLink('Ustvari mapo CDE', ['action' => 'create', $id], [
                            'class' => 'btn', 'role' => 'button',
                        ]) ?>
                        <?= $this->Html->link('Poveži obstoječo mapo', ['action' => 'setup', $id]) ?>
                    <?php endif; ?>
                    <?= $this->Html->link('Pregled projekta', ['action' => 'overview', $id]) ?>
                </div>
            </section>
            <?php if ($configure && $project->space) : ?>
                <section class="project-panel project-config">
                    <h2><svg aria-hidden="true"><use href="#settings"/></svg>Nastavitve projekta</h2>
                    <?= $this->Html->link('Faze in discipline', ['action' => 'setup', $id]) ?>
                    <?= $this->Html->link('Shramba in sinhronizacija', ['action' => 'storage', $id]) ?>
                    <?php if (StorageProvider::supportsSmb($project->owner_id)) : ?>
                        <?= $this->Html->link('Pravice NAS', ['action' => 'permissions', $id]) ?>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </div>
        <?php if ($manage) : ?>
            <section class="project-panel project-lifecycle">
                <div class="row">
                    <div>
                        <h2><?= $project->active ? 'Arhiviranje' : 'Ponovna aktivacija' ?></h2>
                        <?php if ($project->active) : ?>
                            <p>Po arhiviranju bo dokumentacija članom na voljo samo za branje.</p>
                        <?php else : ?>
                            <p>Projekt bo spet na seznamu aktivnih projektov.</p>
                        <?php endif; ?>
                    </div>
                    <?php if ($project->active) : ?>
                        <?= $this->Form->postLink('Arhiviraj projekt', ['action' => 'archive', $id], [
                            'confirm' => 'Arhiviram projekt? Dokumentacija bo članom na voljo samo za branje.',
                        ]) ?>
                    <?php else : ?>
                        <?= $this->Form->postLink('Ponovno aktiviraj', ['action' => 'restore', $id]) ?>
                    <?php endif; ?>
                </div>
                <details class="delete-project">
                    <summary class="danger">Izbriši projekt</summary>
                    <?php if ($project->retained()) : ?>
                        <p>Rok hrambe še teče, zato projekta ni mogoče izbrisati do vključno
                            <?= h($project->retain_until->i18nFormat('d. M. yyyy')) ?>.</p>
                    <?php else : ?>
                        <?= $this->Form->create(null, ['url' => ['action' => 'delete', $id]]) ?>
                        <p>Iz BIMoblaka boste trajno izbrisali projekt, članstva, register dokumentov,
                            zgodovino revizij, komentarje in dnevnik dejavnosti. Datoteke v zunanji shrambi bodo ostale
                            nedotaknjene.</p>
                        <?= $this->Form->control('confirm_no', [
                            'label' => 'Za potrditev vpišite oznako projekta ' . $project->no,
                            'required' => true, 'autocomplete' => 'off',
                        ]) ?>
                        <?= $this->Form->button('Trajno izbriši projekt') ?>
                        <?= $this->Form->end() ?>
                    <?php endif; ?>
                </details>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</div>
