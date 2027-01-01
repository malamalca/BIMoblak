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
<section class="project-setup">
    <div class="settings-heading">
        <h1><?= h($space ? __('Stages and disciplines') : __('Link a project folder in storage')) ?></h1>
        <?= $this->Html->link(__('Back to documents'), [
            'controller' => 'Documents', 'action' => 'index', $project->id, '?' => ['stage' => $stage],
        ]) ?>
    </div>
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
            <div class="settings-path">
                <svg aria-hidden="true"><use href="#folder"/></svg>
                <?= h(__('Project folder')) ?> · <code><?= h($space->folder) ?></code>
            </div>
        <?php else : ?>
            <div class="setup-folder">
                <label for="project-folder"><?= h(__('Project folder')) ?></label>
                <?= $this->Form->select('folder', $folderOptions, [
                    'empty' => true, 'required' => true, 'id' => 'project-folder',
                ]) ?>
            </div>
        <?php endif; ?>
        <fieldset class="stage-picker">
            <legend><?= h(__('Documentation stages')) ?></legend>
            <div class="stage-options">
                <?php foreach (array_keys($templates) as $code) : ?>
                    <label>
                        <?= $this->Form->checkbox('stages.' . $code, [
                            'value' => $code, 'aria-controls' => 'phase-' . $code,
                            'checked' => $space ? isset($stages[$code]) : !in_array($code, ['IDZ', 'IDP', 'PZR'], true),
                        ]) ?>
                        <?= h($code) ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <p>
                <?= h(__('Disabled stages retain their settings. Complete a stage with current releases instead.')) ?>
            </p>
        </fieldset>
        <div class="stage-list">
            <?php foreach ($templates as $code => $folder) : ?>
                <section class="stage-card" id="phase-<?= h($code) ?>" aria-labelledby="phase-name-<?= h($code) ?>">
                    <div class="stage-heading">
                        <div>
                            <h2 id="phase-name-<?= h($code) ?>"><?= h($code) ?></h2>
                            <span><svg aria-hidden="true"><use href="#folder"/></svg><?= h($folder) ?></span>
                        </div>
                        <?= $this->Form->control('status.' . $code, [
                            'options' => StageLayout::statuses(), 'default' => $saved[$code]['status'] ?? 'active',
                            'label' => __('Stage status'),
                        ]) ?>
                    </div>
                    <div class="discipline-list" data-stage="<?= h($code) ?>">
                        <h3><?= h(__('Disciplines')) ?> <output></output></h3>
                        <div class="discipline-options">
                            <?= $this->Form->multiCheckbox(
                                'disciplines.' . $code,
                                array_combine($disciplines, $disciplines),
                                ['val' => $saved[$code]['disciplines'] ?? CdeRole::disciplines()],
                            ) ?>
                        </div>
                        <details class="add-discipline">
                            <summary>+ <?= h(__('Add discipline')) ?></summary>
                            <div class="discipline-entry">
                                <?= $this->Form->control('additional.' . $code, [
                                    'type' => 'text', 'label' => __('Discipline code'), 'maxlength' => 24,
                                    'autocomplete' => 'off', 'placeholder' => 'GEO', 'id' => 'discipline-' . $code,
                                    'data-invalid' => __('Enter a valid discipline code.'),
                                ]) ?>
                                <button type="button" hidden><?= h(__('Add discipline')) ?></button>
                            </div>
                            <p>
                                <?= h(__(
                                    'Start with a letter. Use A–Z, digits, underscores or hyphens. Save the ' .
                                    'project settings to create the folders.',
                                )) ?>
                            </p>
                        </details>
                    </div>
                </section>
            <?php endforeach; ?>
            <p class="no-stages" hidden><?= h(__('Select a stage to set its status and disciplines.')) ?></p>
        </div>
        <details class="folder-help">
            <summary>
                <?= h(__('Automatic project folders')) ?>
                <svg aria-hidden="true"><use href="#arrow"/></svg>
            </summary>
            <p>00_PROJECT · 04_CONSTRUCTION · 06_HANDOVER</p>
            <p>
                <?= h(__(
                    'Select the disciplines for each stage. Deselecting a stage or discipline removes only empty ' .
                    'standard folders created by CDE. Existing folders and files are kept.',
                )) ?>
            </p>
            <?php if (!$space) : ?>
                <p>
                    <?= h(__(
                        'CDE adds missing WIP, Shared and Published folders for each stage and a shared ' .
                        'revision store.',
                    )) ?>
                </p>
            <?php endif; ?>
        </details>
        <section class="submission-settings">
            <h2><?= h(__('Submission rules')) ?></h2>
            <?= $this->Form->control('independent_review', [
                'type' => 'checkbox', 'checked' => (bool)($space->independent_review ?? false),
                'label' => __('Require someone other than the submitter to approve sharing and publication'),
            ]) ?>
            <details class="naming"<?= $space?->naming ? ' open' : '' ?>>
                <summary>
                    <?= h(__('Document numbers and classification')) ?>
                    <svg aria-hidden="true"><use href="#arrow"/></svg>
                </summary>
                <p>
                    <?= h(__(
                        'Optional. Checked on every submission. Enter one part of the number per line with its ' .
                        'allowed codes. Use # for one digit and * for any value.',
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
                    'default' => $naming['classification_system'], 'placeholder' => 'Uniclass',
                    'list' => 'classification-systems',
                ]) ?>
                <datalist id="classification-systems">
                    <option value="Uniclass"></option>
                </datalist>
                <p><?= h(__('Choose Uniclass for code suggestions or enter another system agreed in the EIR.')) ?></p>
                <?= $this->Form->control('classification_required', [
                    'type' => 'checkbox', 'default' => $naming['classification_required'],
                    'label' => __('Require a code on submission when a classification system is set'),
                ]) ?>
            </details>
        </section>
        <div class="setup-actions">
            <span hidden><?= h(__('Enabled stages')) ?> <output></output></span>
            <?= $this->Form->button($space ? __('Save changes') : __('Link and create folders')) ?>
        </div>
        <?= $this->Form->end() ?>
    <?php else : ?>
        <p><?= h(__('No available project folders.')) ?></p>
        <code><?= h($root) ?></code>
    <?php endif; ?>
</section>
