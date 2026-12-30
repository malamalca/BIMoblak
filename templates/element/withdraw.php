<?php
declare(strict_types=1);

use App\Lib\Review\ReviewPolicy;

/** @var \App\View\AppView $this */
if ($readOnly || !ReviewPolicy::canWithdraw($revision, $state, $role, $this->getCurrentUser()->id)) {
    return;
}
$published = $state === 'published';
$label = $published ? __('Revoke publication') : __('Withdraw from Shared');
?>
<details class="withdraw">
    <summary><?= h($label) ?></summary>
    <?= $this->Form->create(null, [
        'url' => ['controller' => 'Revisions', 'action' => 'withdraw', $id, $revision->id, $state],
    ]) ?>
    <?= $this->Form->hidden('review_version', ['value' => $revision->review_version]) ?>
    <p><?= h(basename($revision->storage_path) . sprintf(' · R%02d', $revision->number)) ?></p>
    <p><?= h($published
        ? __('This ends publication and site access. Shared stays unchanged. Recipients will be notified.')
        : __('This ends sharing. Publication stays unchanged. Recipients will be notified.')) ?></p>
    <?= $this->Form->control('comment', [
        'type' => 'textarea',
        'label' => $published ? __('Reason for revocation') : __('Optional reason'),
        'required' => $published, 'maxlength' => 4000, 'rows' => 2, 'id' => 'reason-' . $state . '-' . $revision->id,
    ]) ?>
    <?= $this->Form->button($label . sprintf(' · R%02d', $revision->number)) ?>
    <?= $this->Form->end() ?>
</details>
