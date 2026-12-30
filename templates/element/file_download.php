<?php
declare(strict_types=1);

if (!empty($revision->source_revision)) {
    return;
}

/** @var \App\View\AppView $this */
?>
<?php if ($pdf || $ifc || $image || $markdown) : ?>
    <p><?= $this->Html->link(__('Download file'), $download) ?></p>
<?php else : ?>
    <p class="message">
        <?= h(__('Preview is not available for this file type.')) ?>
        <?= $this->Html->link(__('Download file'), $download, ['class' => 'btn', 'role' => 'button']) ?>
    </p>
<?php endif; ?>
