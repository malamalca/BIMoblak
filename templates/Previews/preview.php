<?php
declare(strict_types=1);

use App\Lib\FileSort;
use App\Lib\ImagePreview;
use App\Lib\MarkdownPreview;

/** @var \App\View\AppView $this */
$pdf = strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf';
$image = ImagePreview::supports($path);
$markdown = MarkdownPreview::supports($path);
$folders = explode('/', $path);
$filename = array_pop($folders);
$folder = '';
$search = $this->getRequest()->getQuery('q');
[$label, $back] = match ($this->getRequest()->getQuery('from')) {
    'models' => [__('Models'), ['tab' => 'models']],
    'trash' => [__('Trash'), ['tab' => 'trash']],
    'all' => [__('All files'), ['tab' => 'documents', 'all' => 1]],
    'catalog', 'exports' => [__('Register'), ['tab' => 'catalog']],
    default => [null, []],
};
$trash = ($back['tab'] ?? null) === 'trash';
$sortParams = (new FileSort($this->getRequest()->getQueryParams()))->params();
$back['stage'] = $stage;
$back += $sortParams;
if (is_string($search) && $search !== '') {
    $back['q'] = $search;
}
?>
<section class="document-card file-preview">
    <h1>
        <span class="open-label preview">
            <svg aria-hidden="true"><use href="#preview"/></svg>
            <?= h($trash ? __('Preview') : __('WIP preview')) ?>
        </span>
        <?php foreach ($folders as $name) : ?>
            <?php $folder = ltrim($folder . '/' . $name, '/'); ?>
            <?= $this->Html->link($name, ['controller' => 'Files', 'action' => 'index', $id, '?' => [
                'stage' => $stage, 'tab' => $trash ? 'trash' : 'documents', 'folder' => $folder,
            ] + $sortParams]) ?>
            <span aria-hidden="true">/</span>
        <?php endforeach; ?>
        <?= h($filename) ?>
    </h1>
    <?php if ($pdf) : ?>
        <?= $this->element('pdf') ?>
    <?php elseif ($image) : ?>
        <?= $this->element('image', compact('filename')) ?>
    <?php elseif ($markdown) : ?>
        <?= $this->element('markdown', compact('filename')) ?>
    <?php elseif ($ifc) : ?>
        <?= $this->element('ifc', [
            'primary' => $path . ' · ' . ($trash ? __('Moved to Trash') : __('Working copy')),
            'filename' => $path,
        ]) ?>
    <?php endif; ?>
    <div class="preview-footer">
        <?= $this->element('file_download', compact('pdf', 'image', 'markdown')) ?>
        <?php if ($submission) : ?>
            <?= $this->element('submit_revision', $submission + compact('id', 'stage')) ?>
        <?php endif; ?>
        <p><?= h($trash ? __('Moved to Trash') : __('Working copy. This file may change.')) ?></p>
        <?php if ($label !== null) : ?>
            <?= $this->Html->link('← ' . $label, $this->stageUrl($id, $back)) ?>
        <?php endif; ?>
    </div>
</section>
