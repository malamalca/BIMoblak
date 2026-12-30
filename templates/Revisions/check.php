<?php
declare(strict_types=1);

use App\Lib\DocumentMetadata;

/** @var \App\View\AppView $this */
$meta = DocumentMetadata::submitted($printed);
$valid = $current && $current->id === $printed->id;
$message = match (true) {
    $revoked => __('Publication revoked. Do not use this revision for construction.'),
    $valid => __('Authorized for construction'),
    default => __('Superseded revision. Do not use for current work.'),
};
?>
<section class="document-card site-check" data-online>
    <p><?= h(__('Drawing verification')) ?> · PZI</p>
    <h1><?= h(DocumentMetadata::label($meta)) ?></h1>
    <p><?= h(__('Printed revision')) ?> · <?= sprintf('R%02d', $printed->number) ?></p>
    <?= $this->element('online') ?>
    <div data-result>
        <p class="message <?= $valid ? 'authorized' : 'error' ?>" role="status"><?= h($message) ?></p>
        <?php if ($current) : ?>
            <?= $this->Html->link(
                __('Open current revision') . sprintf(' · R%02d', $current->number),
                ['controller' => 'Reviews', 'action' => 'review', $id, $current->id],
                ['class' => 'btn', 'role' => 'button'],
            ) ?>
        <?php else : ?>
            <p><?= h(__('No current revision is authorized for construction.')) ?></p>
        <?php endif; ?>
    </div>
    <p><?= $this->Html->link(__('Construction site'), [
        'controller' => 'Documents', 'action' => 'index', $id, '?' => ['stage' => 'PZI', 'tab' => 'site'],
    ]) ?></p>
</section>
