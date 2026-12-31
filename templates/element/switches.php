<?php
declare(strict_types=1);

use App\Lib\CdeRole;
use App\Lib\StageLayout;
use App\Lib\Storage\StorageProvider;

/** @var \App\View\AppView $this */
$id = $project->id;
$admin = $this->getCurrentUser()->manages($project->owner_id);
$view = fn(string $page) => $this->stageUrl($id, ['stage' => $stage, 'tab' => $page]);
?>
<?php if ($projects) : ?>
    <details class="menu projects">
        <summary aria-label="<?= h(__('Switch project')) ?>"
            title="<?= h(__('Switch project')) ?>">
            <svg aria-hidden="true"><use href="#building"/></svg>
            <span><?= h(__('Switch project')) ?></span>
            <svg aria-hidden="true"><use href="#arrow"/></svg>
        </summary>
        <div>
            <?php foreach ($projects as $option) : ?>
                <?php $optionLabel = $option->no . ' · ' . $option->title; ?>
                <?= $this->Html->link($optionLabel, ['controller' => 'Documents', 'action' => 'index', $option->id], [
                    'aria-current' => $option->id === $project->id ? 'true' : null,
                ]) ?>
            <?php endforeach; ?>
        </div>
    </details>
<?php endif; ?>
<?php if ($stages) : ?>
    <?php $statuses = StageLayout::statuses(); ?>
    <details class="menu stages">
        <summary><?= h($stage ?? 'Vse faze') ?><svg aria-hidden="true"><use href="#arrow"/></svg></summary>
        <div>
            <?php foreach ($stages as $code => $layout) : ?>
                <?php $status = $layout['status'] ?? 'active'; ?>
                <a href="<?= $this->Url->build($this->stageUrl($id, ['stage' => $code, 'tab' => $tab ?? null])) ?>"
                    <?= $code === $stage ? 'aria-current="true"' : '' ?>>
                    <?= h($code) ?>
                    <span class="phase-state <?= h($status) ?>"><?= h($statuses[$status]) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </details>
<?php endif; ?>
<?php if ($stage) : ?>
    <?php $noticeCount = count($unseen) > 99 ? '99+' : (string)count($unseen); ?>
    <?php $noticeLabel = $unseen
        ? __('New notifications: {0}', $noticeCount)
        : __('Notifications'); ?>
    <a class="icon notices" href="<?= $this->Url->build($view('notifications')) ?>"
        aria-label="<?= h($noticeLabel) ?>" title="<?= h($noticeLabel) ?>"
        data-label="<?= h(__('Notifications')) ?>"
        <?= ($tab ?? '') === 'notifications' ? 'aria-current="page"' : '' ?>>
        <svg aria-hidden="true"><use href="#bell"/></svg>
        <?php if ($unseen) : ?>
            <span class="notice-count"><?= h($noticeCount) ?></span>
        <?php endif; ?>
    </a>
<?php endif; ?>
<?php if ($admin || ($space && $role->managesFiles() && $stages)) : ?>
    <details class="menu project-settings">
        <summary aria-label="<?= h(__('Project settings')) ?>"
            title="<?= h(__('Project settings')) ?>">
            <svg aria-hidden="true"><use href="#gear"/></svg>
        </summary>
        <div>
            <?= $this->Html->link('Pregled projekta', ['controller' => 'Projects', 'action' => 'overview', $id]) ?>
            <?php if ($admin) : ?>
                <?= $this->Html->link('Projekt in člani', ['controller' => 'Projects', 'action' => 'view', $id]) ?>
            <?php endif; ?>
            <?php if ($space && $admin && $project->active) : ?>
                <?= $this->Html->link(__('Stages and disciplines'), [
                    'controller' => 'Projects', 'action' => 'setup', $id, '?' => ['stage' => $stage],
                ]) ?>
                <?php if (StorageProvider::supportsSmb($project->owner_id)) : ?>
                    <?= $this->Html->link(__('Team and permissions'), [
                        'controller' => 'Projects', 'action' => 'permissions', $id, '?' => ['stage' => $stage],
                    ]) ?>
                <?php endif; ?>
                <?= $this->Html->link(__('Storage and synchronization'), [
                    'controller' => 'Projects', 'action' => 'storage', $id,
                    '?' => ['stage' => $stage],
                ]) ?>
            <?php endif; ?>
            <?php if ($stage) : ?>
                <?= $this->Html->link(__('Audit trail'), $view('audit'), ['class' => 'audit']) ?>
            <?php endif; ?>
        </div>
    </details>
<?php endif; ?>
<?php if (isset($stages['PZI']) && $role !== CdeRole::Viewer) : ?>
    <a class="icon site-link" href="<?= $this->Url->build([
        'controller' => 'Documents', 'action' => 'index', $id, '?' => ['stage' => 'PZI', 'tab' => 'site'],
    ]) ?>" aria-label="<?= h(__('Construction site')) ?>" title="<?= h(__('Construction site')) ?>"
        <?= ($tab ?? '') === 'site' ? 'aria-current="page"' : '' ?>>
        <svg aria-hidden="true"><use href="#hard-hat"/></svg>
    </a>
<?php endif; ?>
