<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<?php if (isset($filters)) : ?>
    <?= $this->element('filters', [
        'id' => $id, 'url' => $url, 'activeDisciplines' => $activeDisciplines,
        'heading' => $tabs[$tab], 'count' => $total ?? count($rows),
    ]) ?>
<?php else : ?>
    <h2>
        <?= h($tabs[$tab]) ?>
        <?php if ($tab !== 'reviews') : ?>
            <small><?= count($rows) ?></small>
        <?php endif; ?>
    </h2>
<?php endif; ?>
<?php if ($rows) : ?>
    <?= $this->element('document_table', ['id' => $id, 'items' => $rows, 'tab' => $tab]) ?>
    <?php if (isset($pageCount)) : ?>
        <?= $this->element('pages', ['url' => $url]) ?>
    <?php endif; ?>
<?php else : ?>
    <div class="empty"><?= h(__('No revisions to display.')) ?></div>
<?php endif; ?>
