<?php
declare(strict_types=1);

use App\Lib\Audience;
use App\Lib\Issue;
use App\Lib\Journal;

/** @var \App\View\AppView $this */
$labels = Journal::labels();
?>
<section class="catalog">
    <div class="tools">
        <h2><?= h($audit ? __('Audit trail') : __('Notifications')) ?></h2>
        <?php if ($new && $project->active) : ?>
            <?= $this->Form->postButton(__('Mark as read'), [
                'controller' => 'Notifications', 'action' => 'seen', $id, $stage,
            ], [
                'data' => ['activities' => implode(',', $new)],
                'form' => ['data-notices' => count($new)],
            ]) ?>
        <?php endif; ?>
    </div>
    <table>
        <thead><tr>
            <th><?= h(__('Document')) ?></th>
            <th><?= h(__('Action')) ?></th>
            <th><?= h(__('User')) ?></th>
            <th><?= h(__('Date')) ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($events as $event) : ?>
            <?php $revision = $event->revision; ?>
            <tr>
                <td>
                    <?php if ($revision && !$audit && Audience::withdrawal($event->action)) : ?>
                        <?= h($event->path . sprintf(' · R%02d', $revision->number)) ?>
                        <small><?= h(Issue::usage($revision)) ?></small>
                    <?php elseif ($revision) : ?>
                        <?= $this->Html->link($event->path . sprintf(' · R%02d', $revision->number), [
                            'controller' => 'Reviews', 'action' => 'review', $id, $revision->id,
                            '?' => $event->annotation_id ? ['note' => $event->annotation_id] : [],
                        ]) ?>
                        <small><?= h(Issue::purpose($revision)) ?></small>
                    <?php elseif ($event->document_id) : ?>
                        <?= $this->Html->link($event->path, [
                            'controller' => 'Documents', 'action' => 'document', $id, $event->document_id,
                        ]) ?>
                    <?php else : ?>
                        <?= h($event->path) ?>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if (in_array($event->id, $new, true)) : ?>
                        <span class="new-notice"><?= h(__('New')) ?></span>
                    <?php endif; ?>
                    <?= h($labels[$event->action]) ?>
                </td>
                <td>
                    <?= h(match ($event->actor_id) {
                        Journal::SCANNER => 'BIMoblak',
                        Journal::ANONYMOUS => __('Anonymous'),
                        default => $names[$event->actor_id] ?? $event->actor_id,
                    }) ?>
                </td>
                <td><?= h($event->created->i18nFormat('dd.MM.yyyy HH:mm:ss')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (!$events) : ?>
        <p class="empty"><?= h(__('No events to display.')) ?></p>
    <?php endif; ?>
    <?php if ($next) : ?>
        <?= $this->Html->link(__('Older events'), $url(['before' => $next])) ?>
    <?php endif; ?>
</section>
