<?php
declare(strict_types=1);

use App\Lib\Workflow;

/** @var \App\View\AppView $this */
$unshared = array_any($events, fn($event) => $event->action === 'unshared');
?>
<?php if ($revision->source_revision) : ?>
    <?= $this->element($revision->document->source_type === 'BIMquants' ? 'bimquants' : 'bimcomposites') ?>
<?php elseif ($pdf) : ?>
    <?= $this->element('pdf') ?>
<?php elseif ($image) : ?>
    <?= $this->element('image', compact('filename')) ?>
<?php elseif ($markdown) : ?>
    <?= $this->element('markdown', compact('filename')) ?>
<?php elseif ($ifc) : ?>
    <?= $this->element('ifc', [
        'primary' => Workflow::destination($doc) . sprintf(' · R%02d', $revision->number),
        'filename' => $filename,
    ]) ?>
<?php endif; ?>
<?php if (array_any($events, fn($event) => $event->action === 'revoked')) : ?>
    <p class="message error" role="alert">
        <?= h(__('Publication revoked. Do not use this revision for construction.')) ?>
    </p>
<?php elseif (in_array('archive', $states, true) && $unshared) : ?>
    <p class="message error" role="alert"><?= h(__('Withdrawn from Shared')) ?></p>
<?php elseif (in_array('archive', $states, true)) : ?>
    <p class="message error" role="alert">
        <?= h(__('Superseded revision. Do not use for current work.')) ?>
    </p>
<?php elseif ($revision->review_result) : ?>
    <p class="message error"><?= h(__('Correct the working file and submit a new revision.')) ?></p>
<?php endif; ?>
