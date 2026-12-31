<?php
declare(strict_types=1);

use App\Lib\StageLayout;
use App\Lib\Storage\StorageProvider;

/** @var \App\View\AppView $this */
$report = $space->integrity_report;
$areas = ['_CDE_STORAGE'];
foreach (StageLayout::read($space->stages) as $layout) {
    $areas[] = $layout['folder'] . '/02_SHARED';
    $areas[] = $layout['folder'] . '/03_PUBLISHED';
}
$errors = [
    'record' => __('Inconsistent revision record'),
    'unreadable' => __('Missing, unreadable or wrong size'),
    'unregistered' => __('Unexpected file'),
    'incomplete' => __('Check incomplete'),
    'checksum' => __('Checksum mismatch'),
    'inactive' => __('Stage unavailable'),
];
?>
<section class="integrity">
    <h2><?= h(__('File integrity')) ?></h2>
    <p><?= h(__('Reads all protected versions and current releases. No files are modified.')) ?></p>
    <?php if ($space->verify_requested) : ?>
        <p><?= h(__('File check queued for the next scheduled run.')) ?></p>
    <?php else : ?>
        <?= $this->Form->postButton(__('Verify files'), ['action' => 'verify', $id]) ?>
    <?php endif; ?>
    <?php if ($report) : ?>
        <p class="message <?= $report['count'] ? 'error' : 'authorized' ?>">
            <?= h(date('d.m.Y H:i', $report['time'])) ?> ·
            <?= h(__('{0} verified · {1} issues', $report['checked'], $report['count'])) ?>
        </p>
        <?php foreach ($report['issues'] as [$type, $path]) : ?>
            <p><?= h($errors[$type]) ?> · <code><?= h($path) ?></code></p>
        <?php endforeach; ?>
    <?php endif; ?>
    <?php if (StorageProvider::supportsSmb($project->owner_id)) : ?>
        <h2><?= h(__('Protected folder permissions')) ?></h2>
        <p><?= h(__('DSM checks folder rules. Verify effective SMB access and child overrides separately.')) ?></p>
        <?php if (isset($space->smb_report['time'])) : ?>
            <small><?= h(date('d.m.Y H:i', $space->smb_report['time'])) ?></small>
        <?php endif; ?>
        <?php foreach ($areas as $area) : ?>
            <?php $status = $space->smb_report['protected'][$area] ?? 'unknown'; ?>
            <p class="acl-status <?= h($status) ?>"><code><?= h($area) ?></code>
                <?= h(match ($status) {
                    'risk' => __('Review permissions'),
                    'clear' => __('No conflicting rule detected'),
                    default => __('Unverified'),
                }) ?>
            </p>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
