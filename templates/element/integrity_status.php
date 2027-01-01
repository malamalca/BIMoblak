<?php
declare(strict_types=1);

/** @var \App\View\PortalView $this */
$report = $space->integrity_report;
?>
<?php if (isset($report['time'])) : ?>
    <p class="message <?= $report['count'] ? 'error' : 'authorized' ?>">
        <?= h(__('Last check · {0}', date('d.m.Y H:i', $report['time']))) ?> ·
        <?= h(__('{0} verified · {1} issues', $report['checked'], $report['count'])) ?>
    </p>
<?php else : ?>
    <p><?= h(__('No completed file check yet.')) ?></p>
<?php endif; ?>
<?php if (isset($report['started'])) : ?>
    <p role="status"><?= h(__('Check started at {0}. Results pending.', date('d.m.Y H:i', $report['started']))) ?></p>
<?php endif; ?>
<?php if ($space->verify_requested) : ?>
    <p role="status"><?= h(__('File check queued for the next scheduled run.')) ?></p>
<?php else : ?>
    <?= $this->Form->postButton(__('Verify files'), ['controller' => 'Projects', 'action' => 'verify', $id]) ?>
<?php endif; ?>
<?php if ($space->verify_requested || isset($report['started'])) : ?>
    <?= $this->Html->link(__('Refresh'), [
        'controller' => 'Projects', 'action' => 'storage', $id, '#' => 'integrity',
    ]) ?>
<?php endif; ?>
