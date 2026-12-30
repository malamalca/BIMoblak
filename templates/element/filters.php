<?php
declare(strict_types=1);

use App\Lib\DocumentCatalog;
use App\Lib\DocumentMetadata;
use App\Lib\Issue;

/** @var \App\View\AppView $this */
$release = !$site && in_array($tab, ['shared', 'published'], true);
$states = DocumentCatalog::labels();
if ($tab !== 'catalog' || !$canWork) {
    unset($states['wip'], $states['changed'], $states['missing']);
}
?>
<?php if (!$site || array_diff($filters, [''])) : ?>
    <div class="tools">
        <?php if (!$site) : ?>
            <h2><?= h($heading) ?> <small><?= $count ?></small></h2>
        <?php endif; ?>
        <?php if (array_diff($filters, [''])) : ?>
            <?= $this->Html->link(__('Clear filters'), $url([])) ?>
        <?php endif; ?>
    </div>
<?php endif; ?>
<form method="get" class="catalog-filter<?= $site ? ' site-filter' : ($release ? ' release-filter' : '') ?>"
    action="<?= $this->Url->build(['controller' => 'Documents', 'action' => 'index', $id]) ?>">
    <input type="hidden" name="tab" value="<?= h($tab) ?>">
    <input type="hidden" name="stage" value="<?= h($stage) ?>">
    <input type="search" name="q" value="<?= h($filters['q']) ?>"
        aria-label="<?= h(__('Search')) ?>" placeholder="<?= h(__('Number, title or location')) ?>">
    <?= $this->Form->select('discipline', array_combine($activeDisciplines, $activeDisciplines), [
        'empty' => __('All disciplines'), 'value' => $filters['discipline'],
        'aria-label' => __('Discipline'),
    ]) ?>
    <?= $this->Form->select('type', DocumentMetadata::types(), [
        'empty' => __('All types'), 'value' => $filters['type'],
        'aria-label' => __('Document type'),
    ]) ?>
    <?php if (!$site && !$release) : ?>
        <?= $this->Form->select('state', $states, [
            'empty' => __('All states'), 'value' => $filters['state'],
            'aria-label' => __('State'),
        ]) ?>
    <?php endif; ?>
    <?php if (!$site) : ?>
        <?= $this->Form->select('purpose', Issue::options($stage), [
            'empty' => __('All purposes'), 'value' => $filters['purpose'],
            'aria-label' => __('Purpose'),
        ]) ?>
    <?php endif; ?>
    <button type="submit"><?= h(__('Search')) ?></button>
</form>
