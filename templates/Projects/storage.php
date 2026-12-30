<section class="document-card">
    <h2><?= h(__('Storage and synchronization')) ?></h2>
    <p><?= h(__('Project folder')) ?> · <code><?= h($space->folder) ?></code></p>
    <?= $this->element('scan_status') ?>
    <?= $this->Form->postButton(__('Scan exports'), [
        'action' => 'scan', $id, '?' => ['stage' => $stage],
    ]) ?>
    <?= $this->element('integrity', compact('id')) ?>
</section>
<?= $this->Html->link(__('Back to documents'), [
    'controller' => 'Documents', 'action' => 'index', $id, '?' => ['stage' => $stage],
]) ?>
