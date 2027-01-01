<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$user = $this->getCurrentUser()->id;
$headings = [
    'mine' => __('Awaiting my decision'),
    'pending' => __('Pending handovers'),
    'history' => __('Completed handovers'),
];
$groups = array_fill_keys(array_keys($headings), []);
foreach ($handovers as $handover) {
    $group = match (true) {
        $handover->decision !== null => 'history',
        $handover->client_id === $user && $project->active => 'mine',
        default => 'pending',
    };
    $groups[$group][] = $handover;
}
?>
<section class="handovers">
    <h2><?= h(__('Handovers')) ?></h2>
    <?php if ($canCreate) : ?>
        <details class="new-handover">
            <summary><?= h(__('New handover')) ?></summary>
            <?php if (!$options) : ?>
                <p><?= h(__('This stage has no published revisions.')) ?></p>
            <?php elseif (!$clients) : ?>
                <p><?= h(__('Add the client to the project as a reviewer of this stage.')) ?></p>
            <?php else : ?>
                <?= $this->Form->create(null, ['url' => [
                    'controller' => 'Handovers', 'action' => 'approve', $id, $stage,
                ]]) ?>
                <div class="handover-fields">
                    <?= $this->Form->control('title', [
                        'label' => __('Handover title'), 'required' => true, 'maxlength' => 255,
                    ]) ?>
                    <?= $this->Form->control('client_id', [
                        'label' => __('Client or their representative'), 'options' => $clients,
                        'empty' => __('Choose'), 'required' => true,
                    ]) ?>
                </div>
                <?= $this->Form->control('criteria', [
                    'type' => 'textarea', 'label' => __('Requirements and acceptance criteria'),
                    'maxlength' => 4000, 'rows' => 3,
                ]) ?>
                <fieldset class="handover-selection">
                    <legend><?= h(__('Published revisions')) ?></legend>
                    <div class="selection-tools" hidden>
                        <?php if ($selected) : ?>
                            <label><input type="checkbox" data-all><?= h(__('Select all')) ?></label>
                        <?php endif; ?>
                        <span><?= h(__('Selected revisions')) ?> <output></output></span>
                    </div>
                    <div class="revision-options">
                        <?= $this->Form->multiCheckbox('revisions', $options, ['default' => $selected]) ?>
                    </div>
                </fieldset>
                <?= $this->Form->button(__('Approve and hand over')) ?>
                <?= $this->Form->end() ?>
            <?php endif; ?>
        </details>
    <?php endif; ?>
    <?php foreach ($groups as $group => $records) : ?>
        <?php if ($records) : ?>
            <section class="handover-group">
                <h3><?= h($headings[$group]) ?> <span><?= count($records) ?></span></h3>
                <?php foreach ($records as $index => $handover) : ?>
                    <?= $this->element('handover', [
                        'id' => $id, 'handover' => $handover, 'canDecide' => $group === 'mine',
                        'expanded' => $group === 'mine' && $index === 0,
                    ]) ?>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$handovers) : ?>
        <p class="empty"><?= h(__('No handovers to display.')) ?></p>
    <?php endif; ?>
</section>
