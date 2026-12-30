<?php
declare(strict_types=1);

use App\Lib\Viewer\MarkdownViewer;

/** @var \App\View\AppView $this */
?>
<div class="markdown-reader" data-review-workspace data-review-surface
    data-markdown="<?= $this->Url->build($download) ?>"
    data-limit="<?= MarkdownViewer::MAX_BYTES ?>"
    data-error="<?= h(__('Cannot display this Markdown file. Refresh the list or download the file.')) ?>"
    data-empty="<?= h(__('This document is empty.')) ?>"
    data-large="<?= h(__('This document is too large to preview. Download the file.')) ?>">
    <div data-notice role="status"><?= h(__('Loading preview…')) ?></div>
    <div class="markdown-window" hidden tabindex="0" role="region" aria-label="<?= h($filename) ?>">
        <article class="markdown-body"></article>
    </div>
    <?php if (!empty($canDecide)) : ?>
        <button type="button" data-comment-selection hidden
            data-max="<?= MarkdownViewer::MAX_SELECTION ?>"
            data-long="<?= h(__('Select up to {0} characters.', MarkdownViewer::MAX_SELECTION)) ?>">
            <?= h(__('Add annotation')) ?>
        </button>
    <?php endif; ?>
</div>
<?= $this->Html->script('markdown/viewer', ['defer' => true, 'timestamp' => 'force']) ?>
