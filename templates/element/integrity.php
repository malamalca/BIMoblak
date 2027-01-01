<?php
declare(strict_types=1);

use App\Lib\FileQuarantine;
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
<?php if (!empty($report['count'])) : ?>
    <section class="settings-card integrity-issues">
        <h2><?= h(__('File check results')) ?> (<?= (int)$report['count'] ?>)</h2>
        <?php foreach ($report['issues'] ?? [] as $index => [$type, $path]) : ?>
            <div class="file-issue">
                <p><strong><?= h($errors[$type]) ?></strong><code><?= h($path) ?></code></p>
                <?php if (isset($report['moved'][$index])) : ?>
                    <p><?= h(__('Moved to quarantine · {0}', $report['moved'][$index])) ?></p>
                <?php elseif ($type === 'unregistered' && isset($report['candidates'][$index])) : ?>
                    <?php $file = $report['candidates'][$index]; ?>
                    <details>
                        <summary><?= h(__('Move to quarantine')) ?></summary>
                        <p><?= h(__(
                            'This removes the file from its current location and keeps a private copy under {0}.',
                            FileQuarantine::ROOT,
                        )) ?></p>
                        <p><code><?= h(basename($path)) ?></code>
                            · <?= h($this->Number->toReadableSize($file['size'])) ?>
                            · <?= h(date('d.m.Y H:i:s', $file['mtime'])) ?></p>
                        <?= $this->Form->postButton(__('Confirm move'), ['action' => 'quarantine', $id], [
                            'data' => ['file' => $file['id']],
                        ]) ?>
                    </details>
                <?php elseif ($type === 'unregistered' && !isset($report['started'])) : ?>
                    <p><?= h(__('File metadata unavailable. Verify files again.')) ?></p>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php if (($report['count'] ?? 0) > count($report['issues'] ?? [])) : ?>
            <p><?= h(__('Only the first 100 issues are shown.')) ?></p>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php if (!$quarantined->isEmpty()) : ?>
    <section class="settings-card quarantine">
        <h2><?= h(__('Quarantine · last 20 moves')) ?></h2>
        <?php foreach ($quarantined as $event) : ?>
            <p><?= h($event->created->i18nFormat('dd.MM.yyyy HH:mm') . ' · ' . $event->actor) ?><br>
                <code><?= h($event->path) ?></code></p>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
<?php if (StorageProvider::supportsSmb($project->owner_id)) : ?>
    <section class="settings-card protected-folders">
        <div class="settings-heading">
            <h2><?= h(__('Protected folder permissions')) ?></h2>
            <?= $this->Html->link(__('NAS permissions'), [
                'action' => 'permissions', $id, '?' => ['stage' => $stage],
            ]) ?>
        </div>
        <p><?= h(__('DSM checks folder rules. Verify effective SMB access and child overrides separately.')) ?></p>
        <?php if (isset($space->smb_report['time'])) : ?>
            <small><?= h(date('d.m.Y H:i', $space->smb_report['time'])) ?></small>
        <?php endif; ?>
        <?php foreach ($areas as $area) : ?>
            <?php $status = $space->smb_report['protected'][$area] ?? 'unknown'; ?>
            <p class="acl-status <?= h($status) ?>"><code><?= h($area) ?></code>
                <span>
                    <?= h(match ($status) {
                        'risk' => __('Review permissions'),
                        'clear' => __('No conflicting rule detected'),
                        default => __('Unverified'),
                    }) ?>
                </span>
            </p>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
