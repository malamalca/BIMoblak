<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$labels = [
    'accepted' => __('Accepted'), 'rejected' => __('Rejected'),
    'waiting' => __('Awaiting the client'), 'unpublished' => __('No longer published'),
];
$number = sprintf('R%02d', $version->number);
?>
<?php foreach ($handoversByRevision[$version->id] ?? [] as $record) : ?>
    <?php
    $decision = $record->decision ?? 'waiting';
    $status = $decision === 'accepted' && $version->document->published !== $version->number
        ? 'unpublished' : $decision;
    $detailId = 'handover-detail-' . $version->id . '-' . $record->id;
    if (!empty($icons)) :
        $description = __('Handovers') . ' ' . $number . ' · ' . $labels[$status] . ' · ' . $record->title;
        $symbol = match ($status) {
            'accepted' => 'M5.5 10 8.5 13 14.5 7',
            'rejected' => 'M7 7 13 13 M13 7 7 13',
            'unpublished' => 'M5.5 10 H14.5',
            default => 'M10 5.5 V10 L13 12',
        };
        ?>
        <button type="button" class="handover-icon is-<?= h($status) ?>"
            popovertarget="<?= h($detailId) ?>" popovertargetaction="show"
            aria-label="<?= h($description) ?>" aria-describedby="<?= h($detailId) ?>">
            <svg viewBox="0 0 20 20" aria-hidden="true">
                <circle cx="10" cy="10" r="9" fill="currentColor" stroke="none"/>
                <path stroke="white" stroke-width="2" fill="none" stroke-linecap="round"
                    stroke-linejoin="round" d="<?= $symbol ?>"/>
            </svg>
            <?php if ($status === 'unpublished') : ?>
                <?= h($labels[$status]) ?>
            <?php endif; ?>
        </button>
        <?php
        continue;
    endif;
    ?>
    <div class="handover-status is-<?= h($status) ?>"
        <?php if (!empty($popover)) : ?>
            popover="auto" id="<?= h($detailId) ?>"
        <?php endif; ?>>
        <a href="<?= $this->Url->build([
            'controller' => 'Handovers', 'action' => 'index', $project->id,
            '?' => ['stage' => $stage], '#' => 'handover-' . $record->id,
        ]) ?>">
            <strong><?= h(__('Handovers') . ' ' . $number . ' · ' . $labels[$decision]) ?></strong>
            <?php if ($status === 'unpublished') : ?>
                <span><?= h($labels[$status]) ?></span>
            <?php endif; ?>
            <span><?= h($record->title) ?></span>
        </a>
        <?php if (!empty($popover)) : ?>
            <time><?= h(($record->decided ?? $record->approved)->i18nFormat('dd.MM.yyyy HH:mm')) ?></time>
        <?php endif; ?>
        <?php if ($decision === 'rejected') : ?>
            <div class="handover-reason"><b><?= h(__('Reason for rejection')) ?></b><?= h($record->comment) ?></div>
        <?php elseif (!empty($popover) && $record->comment !== null) : ?>
            <div class="handover-reason"><b><?= h(__('Client comment')) ?></b><?= h($record->comment) ?></div>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
