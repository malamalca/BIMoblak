<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$pending = $carry['pending'];
if (!$pending) {
    return;
}
$options = compact('canMark', 'version') + ['local' => false];
?>
<details class="previous-notes" open>
    <summary><?= h(__('Unchecked annotations from earlier revisions ({0})', count($pending))) ?></summary>
    <?php if (count($pending) > 1) : ?>
        <small><?= h(__('Bulk carry leaves marked locations for individual confirmation.')) ?></small>
        <?= $this->element('carry_form', $options + ['candidate' => null]) ?>
    <?php endif; ?>
    <?php foreach ($pending as $candidate) : ?>
        <?php $previous = $carry['sources'][$candidate->revision_id]; ?>
        <div class="carry-card">
            <?= $this->Html->link(sprintf('R%02d', $previous->number)
                . ($candidate->anchor ? ' · #' . $candidate->pin_number : ''), [
                'action' => 'review', $id, $previous->id, '?' => ['note' => $candidate->id],
            ], ['target' => '_blank', 'rel' => 'noopener']) ?>
            · <?= h($names[$candidate->actor_id] ?? $candidate->actor_id) ?>
            <?php if (isset($candidate->anchor['page'])) : ?>
                · <?= h(__('Page')) ?> <?= (int)$candidate->anchor['page'] ?>
            <?php endif; ?>
            <?php if (isset($candidate->anchor['quote'])) : ?>
                <div class="note-quote"><?= h($candidate->anchor['quote']) ?></div>
            <?php endif; ?>
            <div class="note-body"><?= h($candidate->comment) ?></div>
            <?= $this->element('replies', ['replies' => $candidate->replies]) ?>
            <?= $this->element('carry_form', $options + compact('candidate')) ?>
        </div>
    <?php endforeach; ?>
</details>
