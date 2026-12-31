<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<div class="no-preview">
    <svg aria-hidden="true"><use href="#file"/></svg>
    <strong><?= h($filename) ?></strong>
    <span><?= h(__('Preview is not available for this file type.')) ?></span>
    <?= $this->Html->link(__('Download file'), $download, ['class' => 'btn', 'role' => 'button']) ?>
</div>
