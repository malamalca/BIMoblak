<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$labels = ['accepted' => __('Accepted'), 'rejected' => __('Rejected'), 'waiting' => __('Awaiting the client')];
?>
<?php foreach ($handoversByRevision[$version->id] ?? [] as $record) : ?>
    <?php $decision = $record->decision ?? 'waiting'; ?>
    <div class="handover-status is-<?= h($decision) ?>">
        <a href="<?= $this->Url->build([
            'controller' => 'Handovers', 'action' => 'index', $project->id,
            '?' => ['stage' => $stage], '#' => 'handover-' . $record->id,
        ]) ?>">
            <strong><?= h(__('Handovers') . sprintf(' R%02d · ', $version->number) . $labels[$decision]) ?></strong>
            <span><?= h($record->title) ?></span>
        </a>
        <?php if ($decision === 'rejected') : ?>
            <div class="handover-reason"><b><?= h(__('Reason for rejection')) ?></b> <?= h($record->comment) ?></div>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
