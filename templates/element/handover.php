<?php
declare(strict_types=1);

use App\Lib\DocumentMetadata;
use App\Lib\Issue;

/** @var \App\View\AppView $this */
$status = $handover->decision ?? 'waiting';
$label = match ($status) {
    'accepted' => __('Accepted'),
    'rejected' => __('Rejected'),
    default => __('Awaiting the client'),
};
$unpublished = false;
?>
<details class="handover-record" id="handover-<?= h($handover->id) ?>"<?= $expanded ? ' open' : '' ?>>
    <summary>
        <span>
            <strong><?= h($handover->title) ?></strong>
            <small><?= h(__('Revisions')) ?> (<?= count($handover->revisions) ?>)</small>
        </span>
        <span>
            <?= h($names[$handover->client_id] ?? $handover->client_id) ?>
            <small><?= h(__('Client')) ?></small>
        </span>
        <span>
            <span class="handover-badge is-<?= h($status) ?>"><?= h($label) ?></span>
            <small><?= h(($handover->decided ?? $handover->approved)->i18nFormat('dd.MM.yyyy HH:mm')) ?></small>
        </span>
        <svg aria-hidden="true"><use href="#arrow"/></svg>
    </summary>
    <div class="handover-body">
        <p class="approval">
            <?= h(__('Approved')) ?> · <?= h($names[$handover->approved_by] ?? $handover->approved_by) ?>
            · <?= h($handover->approved->i18nFormat('dd.MM.yyyy HH:mm')) ?>
        </p>
        <?php if ($handover->comment !== null) : ?>
            <p class="client-note is-<?= h($status) ?>">
                <strong><?= h($status === 'rejected' ? __('Reason for rejection') : __('Client comment')) ?></strong>
                <?= nl2br(h($handover->comment)) ?>
            </p>
        <?php endif; ?>
        <?php if ($handover->criteria !== null) : ?>
            <p><strong><?= h(__('Requirements and acceptance criteria')) ?></strong>
                <?= nl2br(h($handover->criteria)) ?></p>
        <?php endif; ?>
        <strong><?= h(__('Revisions')) ?></strong>
        <ul>
            <?php foreach ($handover->revisions as $revisionId) : ?>
                <?php
                $revision = $revisions[$revisionId];
                $title = DocumentMetadata::label(DocumentMetadata::submitted($revision)) .
                    sprintf(' · R%02d', $revision->number);
                ?>
                <li>
                    <svg aria-hidden="true"><use href="#file"/></svg>
                    <span>
                        <?= isset($readable[$revisionId]) ? $this->Html->link($title, [
                            'controller' => 'Reviews', 'action' => 'review', $id, $revisionId,
                        ]) : h($title) ?>
                        <small><?= h(basename($revision->storage_path)) ?> · <?= h(Issue::purpose($revision)) ?></small>
                    </span>
                    <?php if ($revision->document->published !== $revision->number) : ?>
                        <?php $unpublished = true; ?>
                        <span class="handover-badge is-unpublished"><?= h(__('No longer published')) ?></span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($canDecide) : ?>
            <?= $this->Form->create(null, ['url' => [
                'controller' => 'Handovers', 'action' => 'decide', $id, $handover->id,
            ]]) ?>
            <?php if ($unpublished) : ?>
                <p class="client-note is-rejected"><?= h(__(
                    'Some revisions are no longer published. Reject this handover and request a new one.',
                )) ?></p>
            <?php endif; ?>
            <?= $this->Form->control('comment', [
                'type' => 'textarea', 'label' => $unpublished ? __('Reason for rejection') :
                    __('Comment (required for rejection)'),
                'required' => $unpublished, 'maxlength' => 4000, 'rows' => 2, 'id' => 'comment-' . $handover->id,
            ]) ?>
            <div class="decision-actions">
                <small><?= h(__('The decision is final.')) ?></small>
                <?= $this->Form->button(__('Reject'), [
                    'name' => 'decision', 'value' => 'rejected', 'class' => 'reject',
                ]) ?>
                <?php if (!$unpublished) : ?>
                    <?= $this->Form->button(__('Accept'), ['name' => 'decision', 'value' => 'accepted']) ?>
                <?php endif; ?>
            </div>
            <?= $this->Form->end() ?>
        <?php endif; ?>
    </div>
</details>
