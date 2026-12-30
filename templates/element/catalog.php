<?php
declare(strict_types=1);

use App\Lib\StageLayout;

/** @var \App\View\AppView $this */
$exportFolders = StageLayout::exportFolders($stages[$stage]);
?>
<section class="catalog">
    <?= $this->element('filters', [
        'id' => $id, 'url' => $url, 'activeDisciplines' => $activeDisciplines,
        'heading' => __('Document register'), 'count' => $total,
    ]) ?>
    <?php foreach ($scanFailures ?? [] as $failedPath) : ?>
        <p class="message error"><?= h(__('Skipped unreadable export: {0}', $failedPath)) ?></p>
    <?php endforeach; ?>
    <?php if (!$catalog) : ?>
        <div class="empty">
            <?= h(__('No matching documents.')) ?>
            <?php if ($canWork && !array_filter($filters)) : ?>
                <?= $this->Html->link(__('Browse WIP'), $url(['tab' => 'documents'])) ?>
            <?php endif; ?>
        </div>
    <?php else : ?>
        <?= $this->element('document_table', ['id' => $id, 'items' => $catalog, 'tab' => $tab]) ?>
        <?= $this->element('pages', ['url' => $url]) ?>
    <?php endif; ?>
    <?php if ($canWork) : ?>
        <?= $this->element('scan_status') ?>
        <details class="register-help">
            <summary>Pomoč pri registraciji dokumentov <svg aria-hidden="true"><use href="#arrow"/></svg></summary>
            <p><?= h(__(
                'Stable PDF, IFC, IFCZIP and DWG files in export folders are registered automatically.'
                    . ' Submit revisions manually.',
            )) ?></p>
        </details>
    <?php endif; ?>
    <?php if ($role->managesFiles() && !$readOnly && isset($stages[$stage]['exports']) && $exportFolders) : ?>
        <details class="export-folders">
            <summary><?= h(__('Export folders')) ?> (<?= count($exportFolders) ?>)</summary>
            <?php foreach ($exportFolders as $exportFolder) : ?>
                <div>
                    <?= $this->Html->link($exportFolder, $url(['tab' => 'documents', 'folder' => $exportFolder])) ?>
                    <?= $this->Form->postButton(__('Remove from exports'), [
                        'controller' => 'Projects', 'action' => 'exportFolder', $id, $stage,
                        '?' => ['from' => 'catalog'],
                    ], ['data' => ['path' => $exportFolder, 'enabled' => '0']]) ?>
                </div>
            <?php endforeach; ?>
        </details>
    <?php endif; ?>
</section>
