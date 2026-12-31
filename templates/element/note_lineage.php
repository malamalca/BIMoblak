<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$lineage = [];
$item = $note;
while ($item->source_annotation_id && isset($carry['earlier'][$item->source_annotation_id])) {
    $item = $carry['earlier'][$item->source_annotation_id];
    $lineage[] = $item;
}
$forward = $carry['forward'][$note->id] ?? null;
?>
<?php if ($lineage) : ?>
    <details class="carry-history">
        <?php $from = sprintf('R%02d', $carry['sources'][$lineage[0]->revision_id]->number); ?>
        <summary><?= h(__('Carried from {0}', $from)) ?></summary>
        <?php foreach (array_reverse($lineage) as $item) : ?>
            <?= $this->Html->link(sprintf('R%02d', $carry['sources'][$item->revision_id]->number), [
                'action' => 'review', $id, $item->revision_id, '?' => ['note' => $item->id],
            ]) ?>
            · <?= h($names[$item->actor_id] ?? $item->actor_id) ?>
            · <?= h($item->created->i18nFormat('dd.MM.yyyy HH:mm')) ?>
            <div class="note-body"><?= h($item->comment) ?></div>
            <?= $this->element('replies', ['replies' => $item->replies]) ?>
        <?php endforeach; ?>
    </details>
<?php elseif ($note->source_annotation_id) : ?>
    <small class="carry-history"><?= h(__('Annotation carried forward')) ?></small>
<?php endif; ?>
<?php if ($forward) : ?>
    <?php
    $label = match ($forward->action) {
        'note_verified' => __('Correction verified'),
        'note_dismissed' => __('Annotation dismissed'),
        default => __('Annotation carried forward'),
    };
    ?>
    <?= $this->Html->link($label . sprintf(' · R%02d', $forward->number), [
        'action' => 'review', $id, $forward->revision_id,
        '?' => $forward->action === 'comment' ? ['note' => $forward->id] : [],
    ], ['class' => 'carry-history']) ?>
<?php elseif ($note->needs_location && !$note->resolved && $canDecide) : ?>
    <div class="carry-history">
        <?= h(__('Location needs confirmation.')) ?>
        <?php if ($canMark) : ?>
            <?= $this->element('carry_form', compact('canMark', 'version') + ['candidate' => $note, 'local' => true]) ?>
        <?php endif; ?>
    </div>
<?php endif; ?>
