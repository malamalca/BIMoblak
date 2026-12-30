<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$query = array_filter($filters ?? [], static fn($value) => $value !== '');
?>
<?php if ($pageCount > 1) : ?>
    <nav class="views" aria-label="<?= h(__('Pages')) ?>">
        <?php if ($page > 1) : ?>
            <?= $this->Html->link(__('Previous page'), $url($query + ['page' => $page - 1])) ?>
        <?php endif; ?>
        <span><?= h(__('Page {0} of {1}', $page, $pageCount)) ?></span>
        <?php if ($page < $pageCount) : ?>
            <?= $this->Html->link(__('Next page'), $url($query + ['page' => $page + 1])) ?>
        <?php endif; ?>
    </nav>
<?php endif; ?>
