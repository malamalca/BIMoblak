<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<div class="image-reader" data-review-workspace data-media="<?= $this->Url->build($download) ?>"
    data-error="<?= h(__('Cannot display this image. Refresh the list or download the file.')) ?>">
    <span data-notice role="status"><?= h(__('Loading preview…')) ?></span>
    <canvas data-review-surface hidden role="img" aria-label="<?= h($filename) ?>"></canvas>
</div>
<?= $this->Html->script('media', ['defer' => true, 'timestamp' => 'force']) ?>
