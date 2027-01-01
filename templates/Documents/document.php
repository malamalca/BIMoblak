<?php
declare(strict_types=1);

use App\Lib\CdeRole;
use App\Lib\DocumentCatalog;
use App\Lib\DocumentClassification;
use App\Lib\DocumentMetadata;
use App\Lib\LinkedDocuments;
use App\Lib\NamingRules;
use App\Lib\Viewer\IfcViewer;
use App\Lib\Viewer\PdfViewer;
use App\Lib\Viewer\ThumbnailInterface;
use App\Lib\Viewer\ViewerRegistry;
use App\Lib\Workflow;

/** @var \App\View\AppView $this */
$viewer = $role === CdeRole::Viewer;
$catalog = [
    'controller' => 'Documents', 'action' => 'index', $id,
    '?' => ['stage' => $stage, 'tab' => $viewer ? 'published' : 'catalog'],
];
$types = DocumentMetadata::types();
$classification = $metadata['classification'] ?? '';
$system = $editable ? ($space->naming['system'] ?? '') : '';
$suggestions = DocumentClassification::suggestions($system);
$source = $metadata['source_document_id'] ?? '';
$reference = $metadata['reference_revision_id'] ?? '';
$latest = $rows[0] ?? null;
$published = array_find($rows, fn($revision) => $revision->number === $doc->published);
$previewPath = $latest ? $latest->storage_path : $doc->path;
$preview = ViewerRegistry::resolve($previewPath);
$download = $latest
    ? ['controller' => 'Files', 'action' => 'snapshot', $id, $latest->id]
    : ['controller' => 'Files', 'action' => 'download', $id, $stage, '?' => ['path' => $doc->path]];
$open = $latest
    ? ['controller' => 'Reviews', 'action' => 'review', $id, $latest->id]
    : [
        'controller' => 'Previews', 'action' => 'preview', $id, $stage,
        '?' => ['path' => $doc->path, 'from' => 'catalog'],
    ];
$caption = $latest ? __('Review {0}', sprintf('R%02d', $latest->number)) : __('WIP preview');
$choices = static function (array $options, ?string $current): array {
    if ($current && !isset($options[$current])) {
        $options[$current] = __('Keep current value (no longer available)');
    }

    return $options;
};
$back = $viewer ? __('Authorized for construction') : __('Document register');
$thumbnail = $preview instanceof ThumbnailInterface || $preview instanceof IfcViewer;
$loading = $preview instanceof PdfViewer ? __('Loading PDF…') : __('Loading preview…');
?>
<section class="document-card">
    <p class="document-trail">
        <?= $this->Html->link('← ' . $back, $catalog) ?>
        · <?= h($stage) ?><?= $discipline ? ' / ' . h($discipline) : '' ?>
    </p>
    <div class="document-heading">
        <?php if (($latest || $editable) && $thumbnail) : ?>
            <a class="document-thumbnail" href="<?= $this->Url->build($open) ?>"
                <?php if ($preview instanceof PdfViewer) : ?>
                data-pdf="<?= $this->Url->build($download) ?>"
                data-module="<?= h($this->Url->webroot('js/vendor/pdfjs/pdf.min.mjs')) ?>"
                data-worker="<?= h($this->Url->webroot('js/vendor/pdfjs/pdf.worker.min.mjs')) ?>"
                <?php else : ?>
                data-media="<?= $this->Url->build($download) ?>"
                <?php endif; ?>>
                <span class="thumbnail-page">
                    <span data-notice><?= h($loading) ?></span>
                    <canvas hidden></canvas>
                </span>
                <strong class="open-label <?= $latest ? 'revision' : 'preview' ?>">
                    <svg aria-hidden="true"><use href="#<?= $latest ? 'review' : 'preview' ?>"/></svg>
                    <?= h($caption) ?>
                </strong>
            </a>
            <?= $this->Html->script($preview instanceof PdfViewer ? 'pdf' : 'media', [
                'defer' => true, 'timestamp' => 'force',
            ]) ?>
        <?php endif; ?>
        <h1><?= h(DocumentMetadata::label($metadata)) ?></h1>
        <dl class="document-facts">
            <div>
                <dt><?= h(__('Document type')) ?></dt>
                <dd><?= h($types[$metadata['document_type']]) ?></dd>
            </div>
            <div>
                <dt><?= h(__('Responsible designer')) ?></dt>
                <dd><?= h($names[$metadata['responsible_id'] ?? ''] ?? '—') ?></dd>
            </div>
            <?php if ($classification !== '') : ?>
            <div>
                <dt><?= h(__('Classification')) ?></dt>
                <dd><?= h(DocumentClassification::label($metadata, $system)) ?></dd>
            </div>
            <?php endif; ?>
        </dl>
        <?php if ($origin) : ?>
            <p><?= h(__('Copied from')) ?> ·
            <?= $this->Html->link(
                $origin->document->stage . ' · ' . basename($origin->storage_path) .
                    sprintf(' · R%02d', $origin->number),
                ['controller' => 'Reviews', 'action' => 'review', $id, $origin->id],
            ) ?></p>
        <?php endif; ?>
        <?php if ($doc->source_link) : ?>
            <div class="document-links">
                <span><?= h($doc->source_type) ?></span>
                <?= $latest ? $this->Html->link($caption, $open) : 'Čakanje na prvo izdajo' ?>
                <?php if (isset($sourceLink) && !$readOnly) : ?>
                    <?php if ($sourceLink->active) : ?>
                        <?= $this->Form->postButton('Osveži izdaje', [
                            'controller' => $doc->source_type === LinkedDocuments::QUANTS
                                ? 'Bimquants' : 'Bimcomposites',
                            'action' => 'manage', $id, $stage, '?' => ['from' => 'document'],
                        ], ['data' => ['link' => $sourceLink->id, 'operation' => 'refresh']]) ?>
                    <?php else : ?>
                        <small>Uvoz je ustavljen</small>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php elseif ($published || $editable) : ?>
            <div class="document-links">
                <?php if ($published) : ?>
                    <?= $this->Html->link(
                        __('Download published revision {0}', sprintf('R%02d', $published->number)),
                        ['controller' => 'Files', 'action' => 'snapshot', $id, $published->id],
                        ['class' => 'published-download'],
                    ) ?>
                <?php endif; ?>
                <?php if ($editable) : ?>
                    <?= $this->Html->link(__('Download WIP'), [
                        'controller' => 'Files', 'action' => 'download', $id, $stage, '?' => ['path' => $doc->path],
                    ]) ?>
                    <?php $workingViewer = ViewerRegistry::resolve($doc->path); ?>
                    <?php if ($workingViewer instanceof PdfViewer || $workingViewer instanceof IfcViewer) : ?>
                        <?= $this->Html->link(__('WIP preview'), [
                            'controller' => 'Previews', 'action' => 'preview', $id, $stage,
                            '?' => ['path' => $doc->path],
                        ]) ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php if (!$readOnly && isset($sharedRevision)) : ?>
        <details class="document-section" id="public-link">
            <summary><?= h(__('Public link')) ?></summary>
            <?= $this->Form->create(null, [
                'class' => 'metadata',
                'url' => [
                    'controller' => 'Links', 'action' => 'publicLink', $id, $sharedRevision->id,
                    $publicToken ? 'revoke' : 'create',
                ],
            ]) ?>
            <p>
                <strong><?= sprintf('R%02d', $sharedRevision->number) ?></strong> ·
                <?= h(__('Anyone with the link can download the latest shared revision without signing in.')) ?>
            </p>
            <?php if ($publicToken) : ?>
                <input type="url" readonly id="public-url" aria-label="<?= h(__('Public link')) ?>"
                    value="<?= $this->Url->build([
                        'controller' => 'Links', 'action' => 'download', $doc->id, $publicToken,
                    ], ['fullBase' => true]) ?>">
                <p>
                    <button class="btn" type="button" hidden data-copy-link
                        data-success="<?= h(__('Link copied')) ?>"
                        data-fallback="<?= h(__('Copy the selected link manually.')) ?>">
                        <?= h(__('Copy link')) ?>
                    </button>
                    <span role="status"></span>
                </p>
                <?= $this->Form->button(__('Revoke public link'), ['class' => 'secondary']) ?>
            <?php else : ?>
                <?= $this->Form->button(__('Create public link')) ?>
            <?php endif; ?>
            <?= $this->Form->end() ?>
        </details>
    <?php endif; ?>
    <details class="document-section">
        <summary><?= h(__('File details')) ?></summary>
        <dl class="document-paths">
            <?php if ($editable && !$doc->source_link) : ?>
                <dt><?= h(__('Working file path')) ?></dt>
                <dd><?= $this->Html->link('WIP / ' . $doc->path, [
                    'controller' => 'Files', 'action' => 'index', $id,
                    '?' => [
                        'stage' => $stage,
                        'tab' => 'documents', 'folder' => dirname($doc->path) === '.' ? '' : dirname($doc->path),
                    ],
                ]) ?></dd>
            <?php endif; ?>
            <?php if ($rows && !$doc->source_link) : ?>
                <dt><?= h(__('Release filename')) ?></dt>
                <dd><?= h(Workflow::destination($doc)) ?></dd>
            <?php endif; ?>
            <dt><?= h(__('Document ID')) ?></dt>
            <dd><?= h($doc->id) ?></dd>
        </dl>
    </details>
    <?php if ($editable) : ?>
        <?php $open = $proposed || $this->getRequest()->is('post') || $this->getRequest()->getQuery('edit'); ?>
        <details class="document-section"<?= $open ? ' open' : '' ?>>
            <summary><?= h($readOnly ? __('Document details') : __('Edit details')) ?></summary>
            <?= $this->Form->create(null, ['class' => 'metadata']) ?>
            <fieldset <?= $readOnly ? 'disabled' : '' ?>>
            <?= $this->Form->hidden('edit_version', ['value' => $doc->edit_version]) ?>
            <div class="metadata-fields">
                <?= $this->Form->control('document_no', [
                    'label' => __('Document number'), 'default' => $metadata['document_no'],
                    'maxlength' => 100, 'required' => true,
                ]) ?>
                <?= $this->Form->control('title', [
                    'label' => __('Document title'), 'default' => $metadata['title'],
                    'maxlength' => 255, 'required' => false, 'placeholder' => __('e.g. Ground floor plan'),
                ]) ?>
                <?= $this->Form->control('document_type', [
                    'label' => __('Document type'),
                    'options' => $types, 'default' => $metadata['document_type'],
                ]) ?>
                <?php if ($system !== '' || $classification !== '') : ?>
                    <?= $this->Form->control('classification', [
                        'label' => __('Classification') . ($system === '' ? '' : ' (' . $system . ')'),
                        'default' => $classification, 'maxlength' => 64, 'required' => false,
                    ] + ($suggestions ? ['list' => 'classification-codes'] : [])) ?>
                    <?php if ($suggestions) : ?>
                        <datalist id="classification-codes">
                            <?php foreach ($suggestions as $code => $description) : ?>
                                <option value="<?= h($code) ?>" label="<?= h($description) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <?php if ($system !== '') : ?>
                <p><small>
                    <?= h(NamingRules::requiresClassification($space->naming)
                        ? __('A content classification code is required on submission.')
                        : __('The content classification code is optional.')) ?>
                    <?= $suggestions ? h(__('Choose a suggestion or enter another Uniclass code.')) : '' ?>
                </small></p>
            <?php endif; ?>
            <?php if (!empty($space->naming['fields'])) : ?>
                <p><small><?= h(__('Document number') . ' · ' . implode(' · ', explode(
                    "\n",
                    NamingRules::values($space->naming)['number_fields'],
                )) . ' · ' . __('Separator') . ' ' . $space->naming['separator']) ?></small></p>
            <?php endif; ?>
            <details<?= $this->getRequest()->is('post') ? ' open' : '' ?>>
                <summary>+ <?= h(__('Additional settings')) ?></summary>
                <div class="metadata-fields">
                    <?= $this->Form->control('responsible_id', [
                        'label' => __('Responsible designer'),
                        'options' => $choices($people, $metadata['responsible_id']),
                        'empty' => '—', 'default' => $metadata['responsible_id'],
                    ]) ?>
                    <?php if ($isExport || $source !== '') : ?>
                        <?= $this->Form->control('source_document_id', [
                            'label' => __('Source document'),
                            'options' => $choices($sources, $source), 'empty' => '—', 'default' => $source,
                        ]) ?>
                    <?php endif; ?>
                    <?= $this->Form->control('reference_revision_id', [
                        'label' => __('Reference revision'), 'options' => $choices($references, $reference),
                        'empty' => '—', 'default' => $reference,
                    ]) ?>
                    <?php if (count($references) >= 50) : ?>
                        <input type="search" hidden data-target="reference-revision-id"
                            data-reference-search="<?= $this->Url->build([
                                'controller' => 'Documents', 'action' => 'references', $id, $doc->id,
                            ]) ?>" aria-label="<?= h(__('Search reference revisions')) ?>"
                            placeholder="<?= h(__('Search reference revisions')) ?>">
                    <?php endif; ?>
                </div>
            </details>
            <?php if (!$doc->source_link) : ?>
            <details<?= $this->getRequest()->getData('path', $proposed ?? $doc->path) !== $doc->path ? ' open' : '' ?>>
                <summary>+ <?= h(__('Relink a moved or renamed file')) ?></summary>
                <p>
                    <?= h(__(
                        'Enter the existing path relative to WIP. This does not move files or rename ' .
                        'releases.',
                    )) ?>
                </p>
                <?= $this->Form->control('path', [
                    'label' => __('Working file path'), 'default' => $proposed ?? $doc->path,
                ]) ?>
            </details>
            <?php endif; ?>
            <?= $this->Form->button(__('Save changes')) ?>
            </fieldset>
            <?= $this->Form->end() ?>
        </details>
        <?php if ($outputs || isset($sources[$source]) || isset($references[$reference])) : ?>
            <h2><?= h(__('Related documents')) ?></h2>
            <ul>
                <?php if (isset($sources[$source])) : ?>
                    <li><?= $this->Html->link($sources[$source], [
                        'controller' => 'Documents', 'action' => 'document', $id, $source,
                    ]) ?></li>
                <?php endif; ?>
                <?php foreach ($outputs as $outputId => $label) : ?>
                    <li><?= $this->Html->link($label, [
                        'controller' => 'Documents', 'action' => 'document', $id, $outputId,
                    ]) ?></li>
                <?php endforeach; ?>
                <?php if (isset($references[$reference])) : ?>
                    <li><?= $this->Html->link($references[$reference], [
                        'controller' => 'Reviews', 'action' => 'review', $id, $reference,
                    ]) ?></li>
                <?php endif; ?>
            </ul>
        <?php endif; ?>
    <?php endif; ?>
    <?= $this->element('revisions', [
        'tab' => 'history', 'tabs' => ['history' => __('Revision history')],
        'rows' => DocumentCatalog::revisionRows($rows, $stages[$stage]),
    ]) ?>
</section>
