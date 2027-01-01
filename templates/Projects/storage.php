<?php
declare(strict_types=1);

/** @var \App\View\PortalView $this */
?>
<section class="project-storage">
    <div class="settings-heading">
        <h1><?= h(__('Storage and synchronization')) ?></h1>
        <?= $this->Html->link(__('Back to documents'), [
            'controller' => 'Documents', 'action' => 'index', $id, '?' => ['stage' => $stage],
        ]) ?>
    </div>
    <div class="settings-path">
        <svg aria-hidden="true"><use href="#folder"/></svg>
        <?= h(__('Project folder')) ?> · <code><?= h($space->folder) ?></code>
    </div>
    <div class="storage-checks">
        <section class="settings-card">
            <h2><svg aria-hidden="true"><use href="#folder-export"/></svg><?= h(__('Export folders')) ?></h2>
            <p><?= h(__('Exports include files in selected WIP folders and their subfolders.')) ?></p>
            <?= $this->element('scan_status') ?>
            <?= $this->Form->postButton(__('Scan exports'), [
                'action' => 'scan', $id, '?' => ['stage' => $stage],
            ]) ?>
        </section>
        <section class="settings-card" id="integrity">
            <h2><svg aria-hidden="true"><use href="#review"/></svg><?= h(__('File integrity')) ?></h2>
            <p><?= h(__('Reads all protected versions and current releases. No files are modified.')) ?></p>
            <?= $this->element('integrity_status', compact('id')) ?>
        </section>
    </div>
    <?= $this->element('integrity', compact('id')) ?>
</section>
