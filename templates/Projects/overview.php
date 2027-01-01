<?php
declare(strict_types=1);

use App\Lib\CdeRole;
use App\Lib\DocumentMetadata;
use App\Lib\Issue;
use App\Lib\StageLayout;

/** @var \App\View\PortalView $this */
$this->Html->css('overview', ['block' => true, 'timestamp' => 'force']);
$id = $project->id;
$viewer = $role === CdeRole::Viewer;
$overview = fn(?string $code) => $this->stageUrl($id, ['tab' => 'overview', 'stage' => $code]);
$statuses = StageLayout::statuses();
$metrics = $viewer ? ['published' => 'Za gradnjo'] : [
    'registered' => 'Registrirani dokumenti', 'shared' => 'V skupni rabi', 'published' => 'Objavljeni dokumenti',
];
$tabs = ['registered' => 'catalog', 'shared' => 'shared', 'published' => 'published'];
?>
<div class="project-overview">
    <div class="tools">
        <h1>Pregled projekta</h1>
        <?= $this->Html->link('Nazaj na dokumente', [
            'controller' => 'Documents', 'action' => 'index', $id,
            '?' => ['stage' => $stage],
        ]) ?>
    </div>
    <p class="project-title"><strong><?= h($project->no . ' · ' . $project->title) ?></strong> · <?= h($owner) ?></p>

    <?php if ($stages) : ?>
        <nav class="phase-picker" aria-label="Faze projekta">
            <a href="<?= $this->Url->build($overview(null)) ?>" <?= $allStages ? 'aria-current="page"' : '' ?>>
                <strong>Vse faze</strong>
            </a>
            <?php foreach ($stages as $code => $layout) : ?>
                <?php $status = $layout['status'] ?? 'active'; ?>
                <a href="<?= $this->Url->build($overview($code)) ?>"
                    <?= $code === $stage ? 'aria-current="page"' : '' ?>>
                    <strong><?= h($code) ?></strong>
                    <span class="phase-state <?= h($status) ?>"><?= h($statuses[$status]) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <?php if ($stage && !$viewer) : ?>
            <p class="phase-info">Discipline · <?= h(implode(' · ', $stages[$stage]['disciplines'])) ?>
                <?= $readOnly ? ' · Samo za branje' : '' ?>
            </p>
        <?php endif; ?>

        <section>
            <h2>Dokumentacija · <?= h($stage ?? 'Vse faze') ?></h2>
            <div class="metrics">
                <?php foreach ($metrics as $key => $label) : ?>
                    <div>
                        <strong data-count="<?= h($key) ?>"><?= $counts[$key] ?></strong>
                        <?php if ($stage) : ?>
                            <?= $this->Html->link(
                                $label,
                                $this->stageUrl($id, ['stage' => $stage, 'tab' => $tabs[$key]]),
                            ) ?>
                        <?php else : ?>
                            <span><?= h($label) ?></span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <section>
            <div class="tools">
                <h2>Odprte naloge</h2>
                <?php if ($counts['notes']) : ?>
                    <?= $this->Html->link('Odpri pripombe', $this->stageUrl($id, [
                        'tab' => 'annotations', 'stage' => $stage, 'phase' => $stage, 'status' => 'open',
                    ])) ?>
                <?php endif; ?>
            </div>
            <div class="task-totals">
                <?php if (!$viewer) : ?>
                    <span>Čakajoči pregledi <b data-count="reviews"><?= $counts['reviews'] ?></b></span>
                <?php endif; ?>
                <span>Nerešene pripombe <b data-count="notes"><?= $counts['notes'] ?></b></span>
            </div>
            <?php if (!$tasks) : ?>
                <p class="muted">Ni odprtih nalog.</p>
            <?php endif; ?>
            <?php foreach ($tasks as $task) : ?>
                <?php $review = ['controller' => 'Reviews', 'action' => 'review', $id, $task['id']]; ?>
                <div class="overview-row">
                    <div>
                        <small><?= h($task['stage'] . sprintf(' · R%02d', $task['number'])) ?></small>
                        <?= $this->Html->link($task['label'], $review) ?>
                    </div>
                    <div class="task-state">
                        <?php if ($task['pending']) :
                            ?><span>Čaka na pregled</span><?php
                        endif; ?>
                        <?php if ($task['notes']) : ?>
                            <?= $this->Html->link(
                                'Pripombe (' . count($task['notes']) . ')',
                                $review + ['?' => ['note' => $task['notes'][0]]],
                            ) ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
        <?php if ($sources) : ?>
            <section>
                <h2>Sklici med fazami</h2>
                <?php foreach ($sources as $source) : ?>
                    <?php $revision = $source->revision; ?>
                    <div class="overview-row">
                        <div>
                            <small><?= h($revision->document->stage . ' → ' . $source->stage
                                . sprintf(' · R%02d', $revision->number)) ?></small>
                            <?= $this->Html->link(
                                DocumentMetadata::label(DocumentMetadata::submitted($revision)),
                                ['controller' => 'Reviews', 'action' => 'review', $id, $revision->id],
                            ) ?>
                        </div>
                        <span><?= h(Issue::usage($revision)) ?></span>
                    </div>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>
    <?php else : ?>
        <p class="message"><?= !$space ? 'Projekt še nima povezane mape.' :
            ($manage ? 'Projekt še nima izbranih faz.' : 'Na tem projektu nimate dodeljene faze.') ?></p>
    <?php endif; ?>

    <?php if ($manage && $project->active && $space) : ?>
        <section>
            <div class="tools">
                <h2><?= h(__('File integrity')) ?></h2>
                <?= $this->Html->link(__('Storage and synchronization'), [
                    'action' => 'storage', $id, '#' => 'integrity',
                ]) ?>
            </div>
            <?= $this->element('integrity_status', compact('id')) ?>
        </section>
    <?php endif; ?>

    <section>
        <div class="tools">
            <h2><?= $manage ? 'Projektna ekipa' : 'Moja vloga' ?></h2>
            <?php if ($manage) : ?>
                <?= $this->Html->link('Uredi člane in pravice', [
                    'action' => 'view', $id, '?' => ['tab' => 'users'],
                ]) ?>
            <?php endif; ?>
        </div>
        <?php foreach ($team as $person) : ?>
            <div class="overview-row team-member">
                <div>
                    <strong><?= h($person['name']) ?></strong>
                    <small><?= h($person['company']) ?></small>
                </div>
                <div>
                    <?= h(implode(' · ', array_filter([$person['role'], $person['discipline']]))) ?>
                    <?php if ($allStages && $person['stages']) : ?>
                        <small><?= h(implode(' · ', $person['stages'])) ?></small>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <?php if (!$team) :
            ?><p class="muted">Ni aktivnih članov.</p><?php
        endif; ?>
    </section>
</div>
