<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$bulk = $candidate === null;
$key = $bulk ? 0 : $candidate->id;
$location = !$bulk && $canMark && ($candidate->anchor || $candidate->needs_location);
$hintAnchor = $candidate?->anchor ?? null;
$ancestor = $candidate;
while (!$hintAnchor && $ancestor?->source_annotation_id && isset($carry['earlier'][$ancestor->source_annotation_id])) {
    $ancestor = $carry['earlier'][$ancestor->source_annotation_id];
    $hintAnchor = $ancestor->anchor;
}
?>
<?= $this->Form->create(null, [
    'url' => ['controller' => 'Reviews', 'action' => 'carry', $id, $revision->id],
    'class' => 'carry-actions', 'data-review-form' => 'carry-' . $key,
]) ?>
<?= $this->Form->hidden('review_version', $version) ?>
<?= $this->Form->hidden('source', ['value' => (string)$key]) ?>
<?= $this->Form->hidden('check', ['value' => $carry['check']]) ?>
<?php $this->Form->unlockField('operation'); ?>
<?php if ($location) : ?>
    <?= $this->Form->text('annotation', ['hidden' => true]) ?>
    <button type="button" disabled data-place-note="<?= h(json_encode($hintAnchor, JSON_THROW_ON_ERROR)) ?>"
        data-text="<?= h($candidate->comment) ?>">
        <?= h($local ? __('Set location') : __('Place and carry')) ?>
    </button>
    <button hidden type="submit" name="operation" value="<?= $local ? 'locate' : 'place' ?>"></button>
<?php endif; ?>
<?php if (!$local) : ?>
    <button type="submit" name="operation" value="carry" class="<?= $location ? 'outline' : '' ?>">
        <?= h($bulk ? __('Carry all') : ($location ? __('Carry without location') : __('Carry forward'))) ?>
    </button>
    <?php if (!$bulk) : ?>
        <button type="submit" class="outline" name="operation" value="verify"><?= h(__('Corrected')) ?></button>
        <details>
            <summary><?= h(__('Dismiss')) ?></summary>
            <?= $this->Form->textarea('comment', [
                'rows' => 2, 'maxlength' => 4000, 'placeholder' => __('Reason (optional)'),
                'aria-label' => __('Reason (optional)'),
            ]) ?>
            <button type="submit" name="operation" value="dismiss"><?= h(__('Dismiss')) ?></button>
        </details>
    <?php endif; ?>
<?php endif; ?>
<?= $this->Form->end() ?>
