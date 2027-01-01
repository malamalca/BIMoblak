<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$record = $handoversByRevision[$version->id] ?? null;
if (!$record) {
    return;
}
$labels = [
    'accepted' => __('Accepted'), 'rejected' => __('Rejected'),
    'waiting' => __('Awaiting the client'), 'unpublished' => __('No longer published'),
];
$number = sprintf('R%02d', $version->number);
$decision = $record->decision ?? 'waiting';
$status = $decision === 'accepted' && $version->document->published !== $version->number
    ? 'unpublished' : $decision;
$detailId = 'handover-detail-' . $version->id . '-' . $record->id;
if (!empty($icons)) :
    $description = __('Handovers') . ' ' . $number . ' · ' . $labels[$status] . ' · ' . $record->title;
    $symbol = match ($status) {
        'accepted' => 'M6.5 6.5 10.4 10.4 17.5 3',
        'rejected' => 'M8 3 16 11 M8 11 16 3',
        'unpublished' => 'M7 7H17',
        default => null,
    };
    ?>
    <button type="button" class="handover-icon is-<?= h($status) ?>"
        popovertarget="<?= h($detailId) ?>" popovertargetaction="show"
        aria-label="<?= h($description) ?>" aria-describedby="<?= h($detailId) ?>">
        <svg viewBox="0 0 24 24" aria-hidden="true">
            <?php if ($symbol) : ?>
                <path stroke-width="2.6" d="<?= $symbol ?>"/>
                <path stroke-width="2" d="M5 10 2 15v5.5h20V15l-3-5M2 15h6l1.5 2h5l1.5-2h6"/>
            <?php else : ?>
                <circle cx="12" cy="12" r="10.8" fill="currentColor" stroke="none"/>
                <path stroke="white" stroke-width="2.4" d="M12 6.6V12l3.6 2.4"/>
            <?php endif; ?>
        </svg>
    </button>
    <?php
    return;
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
