<?php
declare(strict_types=1);

use App\Lib\Issue;

/** @var \App\View\AppView $this */
?>
<div id="review-decision">
    <p><strong><?= h(__('Purpose')) ?></strong> · <?= h(Issue::purpose($revision)) ?></p>
    <?php if ($canDecide) : ?>
        <?php if ($carry['pending']) : ?>
            <div class="message" data-review-warning>
                <p><?= h(__('Unchecked annotations from earlier revisions ({0})', count($carry['pending']))) ?></p>
                <button type="button" class="outline" data-check-previous><?= h(__('Review annotations')) ?></button>
                <label><input type="checkbox" data-approve-anyway>
                    <?= h(__('Continue approval without checking all earlier annotations')) ?></label>
            </div>
        <?php endif; ?>
        <?= $this->Form->create(null, ['url' => $decide, 'data-review-form' => 'decide']) ?>
        <?= $this->Form->hidden('review_version', $version) ?>
        <?= $this->Form->control('decision', [
            'label' => __('Review decision'), 'options' => [
                'comment' => __('Add comment'), 'returned' => __('Return for correction'),
                'rejected' => __('Reject'), 'shared' => __('Approve for sharing'),
            ] + ($canPublishDirectly ? ['published' => __('Approve for publication')] : []),
        ]) ?>
        <?php if ($canPublishDirectly) : ?>
            <div data-direct-publish>
                <small>
                    <?= h(__('Direct publication leaves the current shared revision unchanged.')) ?>
                </small>
                <?php if ($revision->purpose_code === 'construction') : ?>
                    <?= $this->Form->control('construction', [
                        'type' => 'checkbox',
                        'label' => __('I authorize this exact PZI revision for construction.'),
                    ]) ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?= $this->Form->control('comment', [
            'type' => 'textarea', 'label' => __('Review comment'), 'maxlength' => 4000, 'rows' => 3,
        ]) ?>
        <small><?= h(__('A reason is required for rejection or correction.')) ?></small>
        <div><?= $this->Form->button(__('Save review')) ?></div>
        <?= $this->Form->end() ?>
    <?php elseif ($canPublish) : ?>
        <?= $this->Form->create(null, [
            'url' => ['controller' => 'Revisions', 'action' => 'release', $id, $revision->id, 'published'],
        ]) ?>
        <?php if ($revision->purpose_code === 'construction') : ?>
            <?= $this->Form->control('construction', [
                'type' => 'checkbox', 'required' => true,
                'label' => __('I authorize this exact PZI revision for construction.'),
            ]) ?>
        <?php endif; ?>
        <?php if ($newerPublication !== null) : ?>
            <p class="message error" role="alert">
                <?= h(__('A newer publication (R{0}) was revoked.', $newerPublication)) ?>
            </p>
            <?= $this->Form->control('confirm_older', [
                'type' => 'checkbox', 'required' => true, 'value' => (string)$newerPublication,
                'label' => __(
                    'I confirm publication of the older revision R{0}.',
                    $revision->number,
                ),
            ]) ?>
        <?php endif; ?>
        <?= $this->Form->button(__('Authorize publication')) ?>
        <?= $this->Form->end() ?>
    <?php endif; ?>
</div>
