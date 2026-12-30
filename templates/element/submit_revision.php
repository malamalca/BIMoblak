<?php
declare(strict_types=1);

use App\Lib\Issue;
use App\Lib\Review\ReviewWorkflow;

/** @var \App\View\AppView $this */
$same = !$direct && $last && $last->checksum === $item->checksum;
$samePurpose = $same && ReviewWorkflow::canResubmit($last, $last->document);
$fieldId = $direct ? hash('sha256', $item->path) : $item->id;
?>
<details>
    <summary>
        <?= h($same && !$samePurpose ? __('Reissue for another purpose') : __('Submit revision')) ?>
    </summary>
    <?= $this->Form->create(null, ['url' => $direct
        ? ['controller' => 'Revisions', 'action' => 'submitWorking', $id, $stage]
        : ['controller' => 'Revisions', 'action' => 'submit', $id, $item->id]]) ?>
    <?php if ($direct) : ?>
        <?php foreach (['path', 'size', 'mtime'] as $key) : ?>
            <?= $this->Form->hidden($key, ['value' => $item->$key]) ?>
        <?php endforeach; ?>
        <?php if ($last) : ?>
            <?= $this->Form->hidden('reissue', ['value' => $last->id]) ?>
        <?php endif; ?>
    <?php else : ?>
        <?= $this->Form->hidden('checksum', ['value' => $item->checksum]) ?>
    <?php endif; ?>
    <?php $purposes = Issue::options($stage); ?>
    <?php if ($same) : ?>
        <?php if (!$samePurpose && $last->purpose_code !== null) : ?>
            <?php unset($purposes[$last->purpose_code]); ?>
        <?php endif; ?>
        <?= $this->Form->hidden('reissue', ['value' => $last->id]) ?>
    <?php endif; ?>
    <?= $this->Form->control('purpose', [
        'label' => __('Purpose'), 'required' => true, 'options' => $purposes,
        'empty' => '—', 'id' => 'purpose-' . $fieldId,
    ]) ?>
    <?= $this->Form->control('reviewer_id', [
        'label' => __('Reviewer'), 'options' => $reviewers,
        'empty' => __('Project coordinators'), 'id' => 'reviewer-' . $fieldId,
    ]) ?>
    <?= $this->Form->button(__('Submit revision')) ?>
    <?= $this->Form->end() ?>
</details>
