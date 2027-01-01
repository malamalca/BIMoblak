<?php
declare(strict_types=1);

use App\Lib\DocumentCatalog;
use App\Lib\Issue;

/** @var \App\View\AppView $this */
// A single snapshot can be both shared and published. Give it one review link.
$flags = $reviews = [];
foreach (DocumentCatalog::labels() as $key => $label) {
    if (!array_key_exists($key, $versions)) {
        continue;
    }
    $version = $versions[$key];
    if (!$version) {
        $flags[$key] = $label;
    } elseif ($version->id !== ($skip ?? null)) {
        $reviews[$version->id]['revision'] = $version;
        $reviews[$version->id]['states'][$key] = $label;
    }
}
usort($reviews, static fn($a, $b) => $a['revision']->number <=> $b['revision']->number);
if (!empty($menu)) {
    foreach ($reviews as $review) {
        $version = $review['revision'];
        $open = __('Review {0}', sprintf('R%02d', $version->number));
        echo $this->Html->link($open . ' · ' . implode(', ', $review['states']), [
            'controller' => 'Reviews', 'action' => 'review', $id, $version->id,
        ]);
    }

    return;
}
?>
<div class="revision-states">
    <?php foreach ($flags as $key => $label) : ?>
        <span class="tag <?= h($key) ?>"><?= h($label) ?></span>
    <?php endforeach; ?>
    <?php foreach ($reviews as $review) : ?>
        <?php
        $version = $review['revision'];
        $number = sprintf('R%02d', $version->number);
        $handover = $handoversByRevision[$version->id] ?? null;
        $states = $review['states'];
        $combined = isset($states['shared'], $states['published']);
        $status = $combined ? 'shared-published' : array_key_first($states);
        $symbol = $status === 'review' ? 'lens' : 'revision-' . $status;
        $label = $combined ? __('Shared and published') : implode(', ', $states);
        $heading = $number . ' · ' . $label;
        $detailId = 'revision-detail-' . $version->id;
        $reviewUrl = $this->Url->build(['controller' => 'Reviews', 'action' => 'review', $id, $version->id]);
        $description = __('Review {0}', $number) . ' · ' . $label;
        $count = $noteCounts[$version->id] ?? 0;
        if ($count) {
            $description .= ' · ' . __('Open annotations') . ' ' . $count;
        }
        ?>
        <div class="revision-button">
            <a href="<?= $reviewUrl ?>" aria-label="<?= h($description) ?>" title="<?= h(Issue::usage($version)) ?>">
                <span class="revision-number">
                    <span class="open-label revision"><?= h($number) ?></span>
                    <?php if ($count) : ?>
                        <span class="note-count" title="<?= h(__('Open annotations')) ?>">
                            <svg aria-hidden="true" viewBox="0 0 24 24">
                                <path d="M5 4h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-9l-6 4v-4
                                    a2 2 0 0 1-1-2V6a2 2 0 0 1 2-2Z"/>
                            </svg>
                            <?= $count ?>
                        </span>
                    <?php endif; ?>
                </span>
            </a>
            <button type="button" class="revision-status <?= h($status) ?>"
                popovertarget="<?= h($detailId) ?>" popovertargetaction="show"
                aria-label="<?= h($heading) ?>" aria-describedby="<?= h($detailId) ?>">
                <svg aria-hidden="true"><use href="#<?= h($symbol) ?>"/></svg>
            </button>
            <?php if ($handover) : ?>
                <?= $this->element('handover_status', ['version' => $version, 'icons' => true]) ?>
            <?php else : ?>
                <span class="handover-empty" aria-hidden="true">–</span>
            <?php endif; ?>
        </div>
        <?= $this->element('revision_status', compact('version', 'detailId', 'reviewUrl', 'heading', 'status')) ?>
    <?php endforeach; ?>
</div>
<?php foreach ($reviews as $review) : ?>
    <?php if (!empty($handoversByRevision[$review['revision']->id])) : ?>
        <?= $this->element('handover_status', ['version' => $review['revision'], 'popover' => true]) ?>
    <?php endif; ?>
<?php endforeach; ?>
