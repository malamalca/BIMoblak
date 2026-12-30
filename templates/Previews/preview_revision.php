<?php
declare(strict_types=1);

use App\Lib\DocumentCatalog;
use App\Lib\ImagePreview;
use App\Lib\Issue;
use App\Lib\MarkdownPreview;

/** @var \App\View\AppView $this */
$filename = basename($revision->storage_path);
$pdf = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'pdf';
$image = ImagePreview::supports($filename);
$markdown = MarkdownPreview::supports($filename);
$states = DocumentCatalog::states($revision);
$labels = DocumentCatalog::labels();
$number = sprintf('R%02d', $revision->number);
[$tab, $back] = match ($this->getRequest()->getQuery('from')) {
    'activity' => ['activity', __('Revision history')],
    'archive' => ['archive', __('Archive')],
    default => ['catalog', __('Register')],
};
?>
<section class="document-card file-preview">
    <h1>
        <span class="open-label preview">
            <svg aria-hidden="true"><use href="#preview"/></svg>
            <?= h(__('Preview') . ' ' . $number) ?>
        </span>
        <?= h($filename) ?>
    </h1>
    <p><?= h(implode(' · ', array_map(fn($key) => $labels[$key], $states)) . ' · ' . Issue::usage($revision)) ?></p>
    <?= $this->element('revision_content', compact('pdf', 'image', 'markdown', 'filename', 'states')) ?>
    <div class="preview-footer">
        <?= $this->element('file_download', compact('pdf', 'image', 'markdown')) ?>
        <p><?= $this->Html->link(__('Review {0}', $number), [
            'controller' => 'Reviews', 'action' => 'review', $id, $revision->id,
        ]) ?></p>
        <?= $this->Html->link('← ' . $back, [
            'controller' => 'Documents', 'action' => 'index', $id,
            '?' => compact('stage', 'tab'),
        ]) ?>
    </div>
</section>
