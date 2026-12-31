<?php
declare(strict_types=1);

use App\Lib\DocumentCatalog;
use App\Lib\DocumentMetadata;
use App\Lib\Issue;
use App\Lib\Review\ReviewHistory;
use App\Lib\Review\ReviewWorkflow;
use App\Lib\Viewer\AnnotatableInterface;
use App\Lib\Viewer\AnnotationMode;

/** @var \App\View\AppView $this */
$meta = DocumentMetadata::submitted($revision);
$states = DocumentCatalog::states($revision);
$labels = DocumentCatalog::labels();
$actions = ReviewHistory::labels();
$filename = basename($revision->storage_path);
$decide = ['controller' => 'Reviews', 'action' => 'decide', $id, $revision->id];
$version = ['value' => $revision->review_version];
$mode = $viewer instanceof AnnotatableInterface ? $viewer->mode() : null;
$annotate = $threads || $carry['pending'] || ($internal && $mode !== null && ReviewWorkflow::pending($revision));
$tabs = [];
if ($annotate) {
    $tabs['notes'] = __('Annotations');
}
if ($canDecide || $canPublish) {
    $tabs['decision'] = __('Decision');
}
$tabs['details'] = __('Details');
if ($internal) {
    $tabs['history'] = __('History');
}
$milestones = ['author' => 'Submitted', 'shared' => 'Shared', 'published' => 'Published'];
?>
<?php if ($annotate) : ?>
    <?= $this->Html->script('annotations', ['defer' => true, 'timestamp' => 'force']) ?>
<?php endif; ?>
<section class="document-card file-preview">
    <div class="review-grid">
        <div class="review-preview">
            <?= $this->element('revision_content', compact('filename', 'states', 'annotate')) ?>
            <div class="preview-footer">
                <?= $this->element('file_download') ?>
                <p>
                    <?= $this->Html->link(__('Document details'), [
                        'controller' => 'Documents', 'action' => 'document', $id, $doc->id,
                    ]) ?>
                    <?php if ($canReview) : ?>
                        · <?= $this->Html->link(__('My reviews'), [
                            'controller' => 'Documents', 'action' => 'index', $id,
                            '?' => ['stage' => $stage, 'tab' => 'reviews'],
                        ]) ?>
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <div class="review-panel">
            <div class="review-heading">
                <h1><?= h($meta['title'] === '' ? $meta['document_no'] : $meta['title']) ?>
                    <span class="open-label revision">
                        <svg aria-hidden="true"><use href="#review"/></svg>
                        <?= h(__('Review {0}', sprintf('R%02d', $revision->number))) ?>
                    </span>
                </h1>
                <div><?= h($filename) ?> · <?= h($stage) ?>
                    · <?= h(implode(' · ', array_map(fn($key) => $labels[$key], $states))) ?></div>
            </div>
            <?php if (count($tabs) > 1) : ?>
                <div class="review-tabs" role="tablist" aria-label="<?= h(__('Revision details')) ?>" hidden>
                    <?php foreach ($tabs as $tab => $label) : ?>
                        <button type="button" role="tab" id="tab-<?= $tab ?>" aria-controls="review-<?= $tab ?>">
                            <?= h($label) ?>
                            <?php if ($tab === 'notes') : ?>
                                <span data-count><?= count($threads) ?></span>
                                <?php if ($carry['pending']) : ?>
                                    <span title="<?= h(__('Review annotations')) ?>">
                                        +<?= count($carry['pending']) ?>
                                    </span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($annotate) : ?>
                <?= $this->element('annotations', compact('decide', 'version', 'mode')) ?>
            <?php endif; ?>
            <div id="review-details">
                <p><?= h($project->title) ?> / <?= h($stage) ?></p>
                <h2><?= h(__('Revision details')) ?></h2>
                <p><?= h($meta['document_no']) ?> · <?= h(DocumentMetadata::types()[$meta['document_type']]) ?>
                    <?= h(empty($meta['classification']) ? '' : ' · ' . ltrim(
                        ($meta['naming']['system'] ?? '') . ' ' . $meta['classification'],
                    )) ?></p>
                <p><strong><?= h(__('Purpose')) ?></strong> · <?= h(Issue::purpose($revision)) ?></p>
                <p class="message <?= Issue::construction($revision) ? 'authorized' : '' ?>">
                    <strong><?= h(__('Permitted use')) ?></strong><br><?= h(Issue::usage($revision)) ?>
                </p>
                <?php foreach ($milestones as $key => $label) : ?>
                    <?php $actor = $key === 'author' ? $revision->author_id : $revision->get($key . '_by'); ?>
                    <?php if ($actor) : ?>
                        <p><?= h(__($label)) ?> · <?= h($names[$actor] ?? $actor) ?><br>
                            <small>
                                <?= h($key === 'author' ? $revision->created : $revision->get($key . '_at')) ?>
                            </small></p>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if (!$revision->source_revision) : ?>
                    <details><summary>SHA-256</summary><small><?= h($revision->checksum) ?></small></details>
                <?php endif; ?>
                <?php if ($qr) : ?>
                    <details class="drawing-qr">
                        <summary><?= h(__('Drawing verification')) ?> · QR</summary>
                        <a href="<?= h($qr['url']) ?>">
                            <img width="220" height="220" src="<?= h($qr['src']) ?>" alt="QR">
                        </a>
                        <a href="<?= h($qr['src']) ?>"
                            download="<?= h($meta['document_no']) ?>-<?= sprintf('R%02d', $revision->number) ?>.svg">
                            <?= h(__('Download QR code')) ?>
                        </a>
                    </details>
                <?php endif; ?>
                <?php if ($targets) : ?>
                    <details>
                        <summary><?= h(__('Use in another stage')) ?></summary>
                        <?= $this->Form->create(null, [
                            'url' => ['controller' => 'Revisions', 'action' => 'transfer', $id, $revision->id],
                        ]) ?>
                        <?= $this->Form->control('target', [
                            'label' => __('Target stage and action'), 'options' => $targets,
                            'required' => true, 'empty' => '—',
                        ]) ?>
                        <?= $this->Form->button(__('Continue')) ?>
                        <?= $this->Form->end() ?>
                    </details>
                <?php endif; ?>
                <?php if ($internal && ReviewWorkflow::pending($revision)) : ?>
                    <p><?= h(__('Reviewer')) ?> ·
                        <?= h($revision->reviewer_id
                            ? ($names[$revision->reviewer_id] ?? $revision->reviewer_id)
                            : __('Project coordinators')) ?></p>
                <?php endif; ?>
                <?php if ($reviewers) : ?>
                    <details>
                        <summary><?= h(__('Assign reviewer')) ?></summary>
                        <?= $this->Form->create(null, ['url' => $decide, 'data-review-form' => 'assign']) ?>
                        <?= $this->Form->hidden('review_version', $version) ?>
                        <?= $this->Form->hidden('decision', ['value' => 'assigned']) ?>
                        <?= $this->Form->control('reviewer_id', [
                            'label' => __('Reviewer'), 'options' => $reviewers, 'empty' => '—',
                            'required' => true, 'default' => $revision->reviewer_id,
                        ]) ?>
                        <?= $this->Form->button(__('Assign reviewer')) ?>
                        <?= $this->Form->end() ?>
                    </details>
                <?php endif; ?>
                <?php if ($independentRequired) : ?>
                    <p class="message"><?= h(__('Another person must approve your submission.')) ?></p>
                <?php endif; ?>
                <?php foreach (array_intersect($states, ['shared', 'published']) as $state) : ?>
                    <?= $this->element('withdraw', compact('id', 'revision', 'state')) ?>
                <?php endforeach; ?>
                <?php if ($project->active && $mine && !$mine->acknowledged) : ?>
                    <p><?= h(__('Confirming receipt does not approve the revision.')) ?></p>
                    <?= $this->Form->postButton(__('Acknowledge receipt'), [
                        'controller' => 'Revisions', 'action' => 'acknowledge', $id, $revision->id,
                    ]) ?>
                <?php elseif ($mine) : ?>
                    <p><?= h(__('Receipt acknowledged')) ?> · <?= h($mine->acknowledged) ?></p>
                <?php endif; ?>
                <?php if ($receipts) : ?>
                    <details>
                        <summary><?= h(__('Publication recipients')) ?> (<?= count($receipts) ?>)</summary>
                        <?php foreach ($receipts as $item) : ?>
                            <div class="review-event">
                                <strong><?= h($names[$item->user_id] ?? $item->user_id) ?></strong>
                                <div><?= h(match ($item->status) {
                                    'sent' => __('Email sent') . ' · ' . $item->sent,
                                    'failed' => __('Email failed'),
                                    'skipped' => __('Email skipped'),
                                    default => __('Email queued'),
                                     }) ?></div>
                                <div><?= h($item->acknowledged
                                    ? __('Receipt acknowledged') . ' · ' . $item->acknowledged
                                    : __('Receipt pending')) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </details>
                <?php endif; ?>
            </div>
            <?php if ($canDecide || $canPublish) : ?>
                <?= $this->element('review_decision', compact('decide', 'version')) ?>
            <?php endif; ?>
            <div id="review-history" class="review-history"<?= !$internal ? ' hidden' : '' ?>>
                <?php if ($internal && !$events) : ?>
                    <p><?= h(__('No review activity yet.')) ?></p>
                <?php endif; ?>
                <?php if ($events) : ?>
                    <h2><?= h(__('Review history')) ?></h2>
                    <?php foreach ($events as $event) : ?>
                        <div class="review-event">
                            <?php $carried = $event->action === 'comment' && $event->source_annotation_id; ?>
                            <strong><?= h($actions[$carried ? 'note_carried' : $event->action]) ?></strong>
                            <?php $origin = $carry['earlier'][$event->source_annotation_id ?? 0] ?? null; ?>
                            <?php if ($origin) : ?>
                                <?= $this->Html->link(sprintf('R%02d', $carry['sources'][$origin->revision_id]->number)
                                    . ' · ' . mb_substr($origin->comment, 0, 100), [
                                    'action' => 'review', $id, $origin->revision_id, '?' => ['note' => $origin->id],
                                ]) ?>
                            <?php endif; ?>
                            <?php if ($event->reviewer_id) : ?>
                                · <?= h($names[$event->reviewer_id] ?? $event->reviewer_id) ?>
                            <?php endif; ?>
                            <div class="event-author">
                                <?= h($names[$event->actor_id] ?? $event->actor_id) ?> · <?= h($event->created) ?>
                            </div>
                            <?php
                            $source = $event->annotation_id ?? $event->id;
                            $pin = $pinNumbers[$source] ?? null;
                            ?>
                            <?php if (isset($notes[$source])) : ?>
                                <button type="button" disabled data-jump="<?= $pin ?>">
                                    #<?= $pin ?>
                                    <?php if ($mode === AnnotationMode::Page) : ?>
                                        · <?= h(__('Page')) ?> <?= (int)$notes[$source]->anchor['page'] ?>
                                    <?php endif; ?>
                                    · <?= h(__('Show on document')) ?>
                                </button>
                            <?php elseif ($pin !== null) : ?>
                                <span>#<?= $pin ?></span>
                            <?php endif; ?>
                            <?php if ($event->comment !== null) : ?>
                                <p><?= nl2br(h($event->comment)) ?></p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
