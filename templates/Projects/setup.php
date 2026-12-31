<?php
declare(strict_types=1);

use App\Lib\CdeRole;
use App\Lib\NamingRules;
use App\Lib\StageLayout;

/** @var \App\View\AppView $this */
$naming = NamingRules::values($space?->naming);
$saved = $stages + ($space->disabled_stages ?? []);
$templates = array_replace(CdeRole::stages(), array_map(fn($stage) => $stage['folder'], $saved));
$disciplines = CdeRole::disciplines($saved);
$folderOptions = [];
foreach ($folders as $path) {
    if (str_contains($path, '/')) {
        $folderOptions[explode('/', $path, 2)[0]][$path] = $path;
    } else {
        $folderOptions[$path] = $path;
    }
}
?>
<h1>
    <?= h($space
        ? __('Stages and disciplines') : __('Link a project folder in storage')) ?>
</h1>
<?php if ($setupError !== null) : ?>
    <p class="message error" role="alert"><?= h($setupError) ?></p>
    <?php if ($root) : ?>
        <code><?= h($root) ?></code>
    <?php endif; ?>
    <?= $this->Html->link(__('Storage settings'), [
        'controller' => 'Companies', 'action' => 'storage', $project->owner_id,
    ]) ?>
<?php elseif ($space || $folders) : ?>
    <?= $this->Form->create(null, ['class' => 'setup']) ?>
    <?php if ($space) : ?>
        <?= $this->Form->hidden('version', ['value' => $version]) ?>
        <strong><?= h($space->folder) ?></strong>
    <?php else : ?>
        <label for="folder"><?= h(__('Project folder')) ?></label>
        <?= $this->Form->select('folder', $folderOptions, [
            'empty' => true, 'required' => true, 'id' => 'folder',
        ]) ?>
    <?php endif; ?>
    <p>
        <?= h(__(
            'Select the disciplines for each stage. Deselecting a stage or discipline removes only empty ' .
            'standard folders created by CDE. Existing folders and files are kept.',
        )) ?>
    </p>
    <p>
        <?= h(__('Disabled stages retain their settings. Complete a stage with current releases instead.')) ?>
    </p>
    <?= $this->Form->control('independent_review', [
        'type' => 'checkbox', 'checked' => (bool)($space->independent_review ?? false),
        'label' => __('Require someone other than the submitter to approve sharing and publication'),
    ]) ?>
    <details class="naming"<?= $space?->naming ? ' open' : '' ?>>
        <summary>+ <?= h(__('Document numbers and classification')) ?></summary>
        <p>
            <?= h(__(
                'Optional. Checked on every submission. Enter one part of the number per line with its allowed ' .
                'codes. Use # for one digit and * for any value.',
            )) ?>
        </p>
        <?= $this->Form->control('number_fields', [
            'type' => 'textarea', 'rows' => 6, 'label' => __('Parts of the document number'),
            'default' => $naming['number_fields'],
            'placeholder' => __("Project: VILA\nDiscipline: ARC, STR\nType: DR, M3\nNumber: ####"),
        ]) ?>
        <?= $this->Form->control('number_separator', [
            'label' => __('Separator'), 'options' => ['-' => '-', '_' => '_', '.' => '.'],
            'default' => $naming['number_separator'],
        ]) ?>
        <?= $this->Form->control('classification_system', [
            'label' => __('Classification system'), 'maxlength' => 64, 'required' => false,
            'default' => $naming['classification_system'], 'placeholder' => 'CC-SI',
        ]) ?>
    </details>
    <div class="stage-list">
        <?php foreach ($templates as $code => $folder) : ?>
            <fieldset class="stage-row">
                <legend>
                    <label>
                        <?= $this->Form->checkbox('stages.' . $code, [
                            'value' => $code,
                            'checked' => $space ? isset($stages[$code]) : !in_array($code, ['IDZ', 'IDP', 'PZR'], true),
                        ]) ?>
                        <?= h($folder) ?>
                    </label>
                </legend>
                <?= $this->Form->control('status.' . $code, [
                    'options' => StageLayout::statuses(), 'default' => $saved[$code]['status'] ?? 'active',
                    'label' => __('Stage status'),
                ]) ?>
                <div class="discipline-list" data-stage="<?= h($code) ?>">
                    <?= $this->Form->multiCheckbox('disciplines.' . $code, array_combine($disciplines, $disciplines), [
                        'val' => $saved[$code]['disciplines'] ?? CdeRole::disciplines(),
                    ]) ?>
                    <details class="add-discipline">
                        <summary>+ <?= h(__('Add discipline')) ?></summary>
                        <?= $this->Form->control('additional.' . $code, [
                            'type' => 'text', 'label' => __('Discipline code'), 'maxlength' => 24,
                            'autocomplete' => 'off', 'placeholder' => 'GEO', 'id' => 'discipline-' . $code,
                            'data-invalid' => __('Enter a valid discipline code.'),
                        ]) ?>
                        <button type="button" hidden><?= h(__('Add discipline')) ?></button>
                        <p>
                            <?= h(__(
                                'Start with a letter. Use A–Z, digits, underscores or hyphens. Save the ' .
                                'project settings to create the folders.',
                            )) ?>
                        </p>
                    </details>
                </div>
            </fieldset>
        <?php endforeach; ?>
    </div>
    <p><?= h(__('Automatic project folders')) ?> · 00_PROJECT · 04_CONSTRUCTION · 06_HANDOVER</p>
    <?php if (!$space) : ?>
        <p>
            <?= h(__(
                'CDE adds missing WIP, Shared and Published folders for each stage and a shared revision store.',
            )) ?>
        </p>
    <?php endif; ?>
    <?= $this->Form->button($space ? __('Save changes') : __('Link and create folders')) ?>
    <?= $this->Form->end() ?>
<?php else : ?>
    <p><?= h(__('No available project folders.')) ?></p>
    <code><?= h($root) ?></code>
<?php endif; ?>
<?= $this->Html->link(__('Back to documents'), [
    'controller' => 'Documents', 'action' => 'index', $project->id, '?' => ['stage' => $stage],
]) ?>
