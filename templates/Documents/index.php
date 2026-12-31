<?php
declare(strict_types=1);

use App\Lib\CdeRole;

/** @var \App\View\AppView $this */
$id = $project->id;
$admin = $this->getCurrentUser()->manages($project->owner_id);
$viewer = $role === CdeRole::Viewer;
$tabs = [];
if ($canWork) {
    $tabs['documents'] = 'WIP';
}
if (!$viewer) {
    $tabs['catalog'] = __('Register');
    $tabs['annotations'] = __('Annotations') . ' (' . ($openCount ?? 0) . ')';
}
if ($canApprove) {
    $tabs['reviews'] = __('My reviews') . ' (' . count($reviews) . ')';
}
if (!$viewer) {
    $tabs['shared'] = __('Shared');
}
$tabs['published'] = $viewer ? __('Authorized for construction') : __('Published');
if (!$viewer) {
    $tabs['handovers'] = __('Handovers') . (empty($handoverCount) ? '' : ' (' . $handoverCount . ')');
}
$register = [
    'catalog' => __('Documents'),
    'activity' => __('Revision history'),
    'archive' => __('Archive'),
];
$current = match ($tab) {
    'models', 'trash' => 'documents',
    'activity', 'archive' => 'catalog',
    default => $tab,
};
$url = fn(array $query) => $this->stageUrl($id, $query + ['stage' => $stage, 'tab' => $tab]);
$activeDisciplines = $stage === null ? [] : $stages[$stage]['disciplines'];
?>
<?php if ($stage && !$site && !$viewer) : ?>
    <nav class="primary" aria-label="BIMoblak">
        <?php foreach ($tabs as $key => $label) : ?>
            <?= $this->Html->link($label, $url(['tab' => $key]), [
                'aria-current' => $current === $key ? 'page' : null,
            ]) ?>
        <?php endforeach; ?>
    </nav>
    <?php if ($current === 'catalog') : ?>
        <nav class="views" aria-label="<?= h($tabs['catalog']) ?>">
            <?php foreach ($register as $key => $label) : ?>
                <?= $this->Html->link($label, $url(['tab' => $key]), [
                    'aria-current' => $tab === $key ? 'page' : null,
                ]) ?>
            <?php endforeach; ?>
            <?php if (!$readOnly && $role->managesFiles()) : ?>
                <?= $this->Html->link('BIMcomposites', [
                    'controller' => 'Bimcomposites', 'action' => 'manage', $id, $stage,
                ]) ?>
                <?= $this->Html->link('BIMquants', [
                    'controller' => 'Bimquants', 'action' => 'manage', $id, $stage,
                ]) ?>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
<?php elseif ($stage && !$site) : ?>
    <?= $this->Html->link('← ' . $tabs['published'], $url(['tab' => 'published'])) ?>
<?php endif; ?>
<?php if (!$space) : ?>
    <p><?= h(__('This project has no linked storage folder.')) ?></p>
    <?php if ($admin && $project->active) : ?>
        <?= $this->Form->postButton(__('Create CDE'), [
            'controller' => 'Projects', 'action' => 'create', $id,
        ]) ?>
        <?= $this->Html->link(__('Link project folder'), [
            'controller' => 'Projects', 'action' => 'setup', $id,
        ], [
            'class' => 'btn', 'role' => 'button',
        ]) ?>
    <?php endif; ?>
<?php elseif (!$stage && $admin) : ?>
    <p><?= h(__('Select stages in the project settings.')) ?></p>
<?php elseif (!$stage) : ?>
    <p><?= h(__('You have no assigned stage in this project.')) ?></p>
<?php elseif ($site) : ?>
    <?= $this->element('site', compact('id', 'url', 'activeDisciplines')) ?>
<?php elseif (in_array($tab, ['notifications', 'audit'], true)) : ?>
    <?= $this->element('feed', compact('id', 'url')) ?>
<?php elseif ($tab === 'annotations') : ?>
    <?= $this->element('annotation_list', compact('id', 'url')) ?>
<?php elseif ($tab === 'handovers') : ?>
    <?= $this->element('handovers', compact('id')) ?>
<?php elseif ($tab === 'catalog') : ?>
    <?= $this->element('catalog', compact('id', 'url', 'activeDisciplines')) ?>
<?php elseif (in_array($tab, ['documents', 'models', 'trash'], true)) : ?>
    <?= $this->element('register', compact('id', 'url')) ?>
<?php else : ?>
    <section class="catalog">
        <?= $this->element('revisions', [
            'id' => $id, 'tabs' => $tabs + $register, 'url' => $url, 'activeDisciplines' => $activeDisciplines,
        ]) ?>
    </section>
<?php endif; ?>
