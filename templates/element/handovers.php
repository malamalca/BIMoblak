<?php
declare(strict_types=1);

use App\Lib\DocumentMetadata;
use App\Lib\Issue;

/** @var \App\View\AppView $this */
$labels = ['accepted' => __('Accepted'), 'rejected' => __('Rejected')];
$user = $this->getCurrentUser()->id;
?>
<section class="document-card handovers">
    <h2><?= h(__('Handovers')) ?></h2>
    <?php if ($canCreate) : ?>
        <details>
            <summary>+ <?= h(__('New handover')) ?></summary>
            <?php if (!$options) : ?>
                <p><?= h(__('This stage has no published revisions.')) ?></p>
            <?php elseif (!$clients) : ?>
                <p><?= h(__('Add the client to the project as a reviewer of this stage.')) ?></p>
            <?php else : ?>
                <?= $this->Form->create(null, ['url' => [
                    'controller' => 'Handovers', 'action' => 'approve', $id, $stage,
                ]]) ?>
                <?= $this->Form->control('title', [
                    'label' => __('Handover title'), 'required' => true, 'maxlength' => 255,
                ]) ?>
                <?= $this->Form->control('client_id', [
                    'label' => __('Client or their representative'), 'options' => $clients,
                    'empty' => __('Choose'), 'required' => true,
                ]) ?>
                <?= $this->Form->control('criteria', [
                    'type' => 'textarea', 'label' => __('Requirements and acceptance criteria'),
                    'maxlength' => 4000, 'rows' => 3,
                ]) ?>
                <?= $this->Form->control('revisions', [
                    'type' => 'select', 'multiple' => 'checkbox', 'label' => __('Published revisions'),
                    'options' => $options, 'default' => $selected,
                ]) ?>
                <?= $this->Form->button(__('Approve and hand over')) ?>
                <?= $this->Form->end() ?>
            <?php endif; ?>
        </details>
    <?php endif; ?>
    <?php foreach ($handovers as $handover) : ?>
        <?php $waiting = $handover->decision === null; ?>
        <article id="handover-<?= h($handover->id) ?>">
            <h3><?= h($handover->title) ?>
                <span><?= h($waiting ? __('Awaiting the client') : $labels[$handover->decision]) ?></span>
            </h3>
            <p><?= h(__('Approved')) ?> · <?= h($names[$handover->approved_by] ?? $handover->approved_by) ?>
                · <?= h($handover->approved->i18nFormat('dd.MM.yyyy HH:mm')) ?><br>
                <?= h($waiting ? __('Client') : $labels[$handover->decision]) ?>
                · <?= h($names[$handover->client_id] ?? $handover->client_id) ?>
                <?= $waiting ? '' : '· ' . h($handover->decided->i18nFormat('dd.MM.yyyy HH:mm')) ?></p>
            <?php if ($handover->criteria !== null) : ?>
                <p><strong><?= h(__('Requirements and acceptance criteria')) ?></strong><br>
                    <?= nl2br(h($handover->criteria)) ?></p>
            <?php endif; ?>
            <?php if ($handover->comment !== null) : ?>
                <p><strong><?= h(__('Client comment')) ?></strong><br><?= nl2br(h($handover->comment)) ?></p>
            <?php endif; ?>
            <details<?= $waiting ? ' open' : '' ?>>
                <summary><?= h(__('Revisions')) ?> (<?= count($handover->revisions) ?>)</summary>
                <ul>
                    <?php foreach ($handover->revisions as $revisionId) : ?>
                        <?php
                        $revision = $revisions[$revisionId];
                        $label = DocumentMetadata::label(DocumentMetadata::submitted($revision)) .
                            sprintf(' · R%02d', $revision->number);
                        ?>
                        <li>
                            <?= isset($readable[$revisionId]) ? $this->Html->link($label, [
                                'controller' => 'Reviews', 'action' => 'review', $id, $revisionId,
                            ]) : h($label) ?>
                            <small><?= h(basename($revision->storage_path)) ?> · <?= h(Issue::purpose($revision)) ?>
                                <?php if ($revision->document->published !== $revision->number) : ?>
                                    · <?= h(__('No longer published')) ?>
                                <?php endif; ?></small>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </details>
            <?php if ($waiting && $handover->client_id === $user && $project->active) : ?>
                <?= $this->Form->create(null, ['url' => [
                    'controller' => 'Handovers', 'action' => 'decide', $id, $handover->id,
                ]]) ?>
                <?= $this->Form->control('comment', [
                    'type' => 'textarea', 'label' => __('Comment (required for rejection)'),
                    'maxlength' => 4000, 'rows' => 3, 'id' => 'comment-' . $handover->id,
                ]) ?>
                <small><?= h(__('The decision is final.')) ?></small><br>
                <?= $this->Form->button(__('Accept'), ['name' => 'decision', 'value' => 'accepted']) ?>
                <?= $this->Form->button(__('Reject'), [
                    'name' => 'decision', 'value' => 'rejected', 'class' => 'outline',
                ]) ?>
                <?= $this->Form->end() ?>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?php if (!$handovers) : ?>
        <p class="empty"><?= h(__('No handovers to display.')) ?></p>
    <?php endif; ?>
</section>
