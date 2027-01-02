<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<section class="pdf-reader" data-review-workspace data-pdf="<?= h($this->Url->build($download, ['escape' => false])) ?>"
    data-module="<?= h($this->Url->webroot('js/vendor/pdfjs/pdf.min.mjs')) ?>"
    data-worker="<?= h($this->Url->webroot('js/vendor/pdfjs/pdf.worker.min.mjs')) ?>"
    data-error="<?= h(__('Cannot display this PDF. Refresh the list or download the file.')) ?>">
    <div class="pdf-tools">
        <button type="button" disabled data-prev aria-label="<?= h(__('Previous page')) ?>">‹</button>
        <input type="number" disabled data-page value="1" min="1" aria-label="<?= h(__('Page')) ?>">
        <span>/ <span data-pages>–</span></span>
        <button type="button" disabled data-next aria-label="<?= h(__('Next page')) ?>">›</button>
        <button type="button" disabled data-out aria-label="<?= h(__('Zoom out')) ?>">−</button>
        <button type="button" disabled data-fit><?= h(__('Fit width')) ?></button>
        <button type="button" disabled data-fit-page><?= h(__('Fit page')) ?></button>
        <button type="button" disabled data-in aria-label="<?= h(__('Zoom in')) ?>">+</button>
        <output data-scale></output>
        <?php if (!empty($comparisons)) : ?>
            <button type="button" disabled data-compare aria-haspopup="dialog"
                data-src="<?= h($this->Url->webroot('js/pdf/compare.mjs')) ?>">
                <?= h(__('Compare revisions')) ?>
            </button>
        <?php endif; ?>
    </div>
    <div class="pdf-window" tabindex="0">
        <p data-notice role="status"><?= h(__('Loading PDF…')) ?></p>
        <canvas data-review-surface hidden></canvas>
    </div>
</section>
<?php if (!empty($comparisons)) : ?>
    <?= $this->element('pdf_compare') ?>
<?php endif; ?>
<?= $this->Html->script('pdf', ['defer' => true, 'timestamp' => 'force']) ?>
