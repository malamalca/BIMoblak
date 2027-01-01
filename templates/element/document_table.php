<?php
declare(strict_types=1);

use App\Lib\DocumentMetadata;
use App\Lib\Issue;
use App\Lib\LinkedDocuments;
use App\Lib\Review\ReviewWorkflow;

/** @var \App\View\AppView $this */
$types = DocumentMetadata::types();
$selectedState = $filters['state'] ?? '';
$register = in_array($tab, ['catalog', 'activity', 'archive'], true);
?>
<table class="document-register">
    <thead><tr>
        <th><?= h(__('Document')) ?></th>
        <th><?= h(__('State and revision')) ?></th>
        <th><?= h(__('Purpose')) ?></th>
        <th><?= h(__('Responsible designer')) ?></th>
        <th aria-label="<?= h(__('File actions')) ?>"></th>
    </tr></thead>
    <tbody>
    <?php foreach ($items as $row) : ?>
        <?php
        $meta = $row['metadata'];
        $revision = $row['states'][$selectedState] ?? $row['revision'];
        $entry = $row['working'] ? ($exports[$row['filename']] ?? null) : null;
        $link = ['controller' => 'Documents', 'action' => 'document', $id, $row['doc']->id];
        $path = $row['filename'];
        $linked = !empty($row['doc']->source_link);
        $working = !$linked && $row['working'] && !array_key_exists('missing', $row['states']);
        $draft = $working && array_key_exists('wip', $row['states']);
        $name = DocumentMetadata::label($meta);
        $designer = $names[$meta['responsible_id'] ?? ''] ?? null;
        $format = $linked ? 'BC' : strtoupper(pathinfo($path, PATHINFO_EXTENSION));
        $attributes = [$row['discipline'], $types[$meta['document_type']]];
        if (!in_array(pathinfo($path, PATHINFO_FILENAME), [$meta['document_no'], $meta['title']], true)) {
            $attributes[] = basename($path);
        }
        if ($working) {
            $target = [
                'controller' => 'Previews', 'action' => 'preview', $id, $stage,
                '?' => ['path' => $path, 'from' => 'catalog'],
            ];
            $open = __('WIP preview');
        } elseif ($revision && $register) {
            $target = [
                'controller' => 'Previews', 'action' => 'previewRevision', $id, $revision->id,
                '?' => ['from' => $tab],
            ];
            $open = __('Preview') . sprintf(' R%02d', $revision->number);
        } elseif ($revision) {
            $target = ['controller' => 'Reviews', 'action' => 'review', $id, $revision->id];
            $open = __('Review {0}', sprintf('R%02d', $revision->number));
        } else {
            $target = $link;
            $open = __('Document details');
        }
        ?>
        <tr>
            <td>
                <a class="file" href="<?= $this->Url->build($target) ?>" title="<?= h($open . ' · ' . $path) ?>"
                    aria-haspopup="dialog" aria-keyshortcuts="Shift+F10">
                    <span class="file-format"><?= h($format ?: '—') ?></span>
                    <span>
                        <strong><?= h($name) ?></strong>
                        <small><?= h(implode(' · ', array_filter([
                            !$working && $revision ? sprintf('R%02d', $revision->number) : '',
                            ...$attributes,
                        ]))) ?></small>
                    </span>
                </a>
            </td>
            <td>
                <?= $this->element('states', ['id' => $id, 'versions' => $draft ? ['wip' => null] : $row['states']]) ?>
                <?php $source = $linked ? ($compositeLinks[$row['doc']->source_link] ?? null) : null; ?>
                <?php if ($source && !$readOnly) : ?>
                    <?php if (!$source->active) : ?>
                        <small>Uvoz je ustavljen</small>
                    <?php elseif (LinkedDocuments::needsRefresh($source)) : ?>
                        <?= $this->Form->create(null, [
                            'url' => [
                                'controller' => 'Bimcomposites', 'action' => 'manage', $id, $stage,
                                '?' => ['from' => 'catalog'],
                            ],
                            'hidden' => true, 'data-check-revision' => (string)$row['doc']->latest,
                        ]) ?>
                        <?= $this->Form->hidden('link', ['value' => $source->id]) ?>
                        <?= $this->Form->hidden('operation', ['value' => 'refresh']) ?>
                        <?= $this->Form->end() ?>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($tab !== 'catalog') : ?>
                    <small title="<?= h(__('Submitted')) ?>"><?= h($revision->created) ?></small>
                <?php endif; ?>
                <?php if ($working && isset($conflicts[$row['doc']->id])) : ?>
                    <small><?= h(__('Release name also used by {0}', $conflicts[$row['doc']->id])) ?></small>
                <?php endif; ?>
                <?php foreach ($suggestions[$row['doc']->id] ?? [] as $match) : ?>
                    <?php $hint = __('Possible move. Relink to {0}', $match); ?>
                    <small><?= $this->Html->link($hint, $link + ['?' => ['relink' => $match]]) ?></small>
                <?php endforeach; ?>
                <?php if ($entry && !$entry->ready && !$entry->read_failed) : ?>
                    <small><?= h(__('Waiting for stable scan')) ?></small>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($revision && !$draft) : ?>
                    <?= h(Issue::purpose($revision)) ?>
                    <small><?= h(Issue::usage($revision)) ?></small>
                <?php else : ?>
                    <span class="placeholder">—</span>
                <?php endif; ?>
            </td>
            <td><?= $designer ? h($designer) : '<span class="placeholder">—</span>' ?></td>
            <td>
                <div class="row-tools">
                    <?php if ($tab !== 'history') : ?>
                        <a href="<?= $this->Url->build($link) ?>" title="<?= h(__('Document details')) ?>"
                            aria-label="<?= h(__('Document details') . ' · ' . $name) ?>">
                            <svg aria-hidden="true" viewBox="0 0 24 24">
                                <circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-9v.5"/>
                            </svg>
                        </a>
                    <?php endif; ?>
                    <button type="button" data-row-actions aria-haspopup="dialog" aria-expanded="false"
                        aria-controls="file-actions" title="<?= h(__('File actions')) ?>"
                        aria-label="<?= h(__('File actions') . ' · ' . $name) ?>">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="M5 12h.1m6.9 0h.1m6.9 0h.1" stroke-width="3.5"/>
                        </svg>
                    </button>
                </div>
                <template>
                    <strong><?= h($name) ?></strong>
                    <?= $this->Html->link($open, $target) ?>
                    <?php if ($tab !== 'history' && ($working || $revision)) : ?>
                        <?= $this->Html->link(__('Document details'), $link) ?>
                    <?php endif; ?>
                    <?php if (!$linked && $tab === 'shared' && !$readOnly && $role->managesFiles()) : ?>
                        <?= $this->Html->link(__('Public link'), $link + ['#' => 'public-link']) ?>
                    <?php endif; ?>
                    <?= $this->element('states', [
                        'id' => $id, 'versions' => $row['states'], 'menu' => true,
                        'skip' => $register ? null : $revision?->id,
                    ]) ?>
                    <?php if ($working) : ?>
                        <?= $this->Html->link(__('Download WIP'), [
                            'controller' => 'Files', 'action' => 'download', $id, $stage, '?' => ['path' => $path],
                        ]) ?>
                    <?php elseif ($revision && !$linked) : ?>
                        <?= $this->Html->link(__('Download file') . sprintf(' · R%02d', $revision->number), [
                            'controller' => 'Files', 'action' => 'snapshot', $id, $revision->id,
                        ]) ?>
                    <?php endif; ?>
                    <?php if ($tab !== 'catalog') : ?>
                        <details>
                            <summary><?= h(__('Revision details')) ?></summary>
                            <div>
                                <?= h(__('Document ID')) ?> · <?= h($row['doc']->id) ?><br>
                                <?php if (!$linked) : ?>
                                    SHA-256 · <?= h($revision->checksum) ?><br>
                                <?php else : ?>
                                    <?= h($row['doc']->source_type) ?> ·
                                    <?= h($revision->document_metadata['source']['date']) ?><br>
                                <?php endif; ?>
                                <?php $events = [
                                    [__('Submitted'), $revision->created, $revision->author_id],
                                    [__('Shared'), $revision->shared_at, $revision->shared_by],
                                    [__('Published'), $revision->published_at, $revision->published_by],
                                ]; ?>
                                <?php foreach ($events as [$label, $date, $actor]) : ?>
                                    <?php if ($date) : ?>
                                        <?= h($label . ' · ' . $date . ' · ' . ($names[$actor] ?? $actor)) ?><br>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        </details>
                    <?php endif; ?>
                    <?php if (in_array($tab, ['shared', 'published'], true)) : ?>
                        <?= $this->element('withdraw', ['id' => $id, 'revision' => $revision, 'state' => $tab]) ?>
                    <?php endif; ?>
                    <?php if ($tab === 'catalog' && $working && !$readOnly && !isset($conflicts[$row['doc']->id])) : ?>
                        <?php $canSubmit = !$entry &&
                            ($draft || !$revision || ReviewWorkflow::canResubmit($revision, $row['doc'])); ?>
                        <?php if ($entry?->ready && $entry->checksum && !$entry->read_failed) : ?>
                            <?= $this->element('submit_revision', [
                                'id' => $id, 'item' => $entry, 'last' => $row['revision'], 'direct' => false,
                            ]) ?>
                        <?php elseif ($canSubmit) : ?>
                            <?php $target['?']['submission'] = 1; ?>
                            <details data-submission="<?= $this->Url->build($target) ?>">
                                <summary><?= h(__('Submit revision')) ?></summary>
                                <?php $error = __('The working file changed. Refresh and try again.'); ?>
                                <div role="status" data-error="<?= h($error) ?>">…</div>
                            </details>
                        <?php endif; ?>
                    <?php endif; ?>
                </template>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<div id="file-actions" popover="auto" role="dialog" aria-label="<?= h(__('File actions')) ?>"></div>
