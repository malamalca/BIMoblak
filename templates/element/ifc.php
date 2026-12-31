<?php
declare(strict_types=1);

use App\Lib\Workflow;

/** @var \App\View\AppView $this */
?>
<section class="ifc-reader"
    data-failed="<?= h(__('Cannot open model. Check WebGL, the file and your access.')) ?>"
    data-loading="<?= h(__('Loading geometry…')) ?>">
    <div class="ifc-workspace">
        <div class="ifc-view" data-review-workspace>
            <canvas data-review-surface tabindex="0" aria-label="<?= h(__('IFC preview')) ?>"></canvas>
            <svg class="ifc-marks" aria-hidden="true"></svg>
            <div class="measure-help" hidden
                data-distance="<?= h(__('Pick two points. Esc exits.')) ?>"
                data-area="<?= h(__('Pick corners in order. Click the first point to finish. Esc exits.')) ?>"
                data-invalid="<?= h(__('Use points on one plane and avoid crossing edges.')) ?>"></div>
            <p role="status"></p>
            <div class="clash-focus" hidden>
                <button type="button" data-previous-hit aria-label="<?= h(__('Previous clash')) ?>">‹</button>
                <strong data-hit-number></strong>
                <button type="button" data-next-hit aria-label="<?= h(__('Next clash')) ?>">›</button>
                <span data-hit-a></span>
                <span data-hit-b></span>
                <span data-hit-volume></span>
                <button type="button" data-clash-reset aria-label="<?= h(__('Default view')) ?>">×</button>
            </div>
            <div class="walk-pad" hidden>
                <?php
                $moves = [
                    'up' => ['+', __('Move up')], 'forward' => ['↑', __('Forward')],
                    'down' => ['−', __('Move down')], 'left' => ['←', __('Left')],
                    'back' => ['↓', __('Backward')], 'right' => ['→', __('Right')],
                ];
                ?>
                <?php foreach ($moves as $direction => [$icon, $label]) : ?>
                    <button type="button" data-move="<?= $direction ?>" title="<?= h($label) ?>"
                        aria-label="<?= h($label) ?>"><?= $icon ?></button>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="ifc-tools">
            <section>
                <div class="ifc-navigation">
                    <button type="button" data-orbit aria-pressed="true">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <circle cx="12" cy="12" r="3"/>
                            <ellipse cx="12" cy="12" rx="11" ry="5" transform="rotate(-35 12 12)"/>
                            <path d="m13 3 5 .5-2 4"/>
                        </svg>
                        <?= h(__('Orbit')) ?>
                    </button>
                    <button type="button" data-walk disabled aria-pressed="false" aria-keyshortcuts="R"
                        title="<?= h(__('R · Stand 1.65 m above the floor')) ?>">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <circle cx="14" cy="4" r="2"/>
                            <path d="M5 13l2-4 5-1 4 5h4m-8-5-2 7 5 3 1 4m-6-7-2 4-4 3"/>
                        </svg>
                        <?= h(__('Walk')) ?>
                    </button>
                </div>
                <h2><?= h(__('Display')) ?></h2>
                <label><?= h(__('Show edges')) ?>
                    <input type="checkbox" role="switch" data-edges checked></label>
                <label><?= h(__('Translucent')) ?><input type="checkbox" role="switch" data-transparent></label>
            </section>
            <section class="ifc-measure">
                <h2><?= h(__('Measure')) ?><output data-result aria-live="polite"></output></h2>
                <div class="ifc-navigation">
                    <button type="button" data-measure="distance" aria-pressed="false" disabled>
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="M4 6v12M20 6v12M4 12h16M8 9l-4 3 4 3m8-6 4 3-4 3"/>
                        </svg>
                        <?= h(__('Distance')) ?>
                    </button>
                    <button type="button" data-measure="area" aria-pressed="false" disabled>
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="M4 8l12-5 5 15-17 3zM4 15l10-10M6 20l12-12M13 19l7-7"/>
                        </svg>
                        <?= h(__('Area')) ?>
                    </button>
                </div>
                <div class="measure-actions">
                    <button type="button" data-undo disabled title="<?= h(__('Undo')) ?>"
                        aria-label="<?= h(__('Undo')) ?>">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="m9 4-6 6 6 6M3 10h11a7 7 0 0 1 7 7v2"/>
                        </svg>
                    </button>
                    <button type="button" data-finish disabled title="<?= h(__('Finish')) ?>"
                        aria-label="<?= h(__('Finish')) ?>">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="m4 12 5 5L20 6"/>
                        </svg>
                    </button>
                    <button type="button" data-clear-measures disabled title="<?= h(__('Clear')) ?>"
                        aria-label="<?= h(__('Clear')) ?>">
                        <svg aria-hidden="true" viewBox="0 0 24 24">
                            <path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/>
                        </svg>
                    </button>
                </div>
            </section>
            <section>
                <h2 id="ifc-section"><?= h(__('Section')) ?></h2>
                <div class="ifc-axes" role="radiogroup" aria-labelledby="ifc-section">
                    <label>
                        <input type="radio" name="ifc-axis" value="" checked>
                        <span><?= h(__('Off')) ?></span>
                    </label>
                    <?php foreach (['X', 'Y', 'Z'] as $axis) : ?>
                        <label>
                            <input type="radio" name="ifc-axis" value="<?= $axis ?>">
                            <span><?= $axis ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <label for="ifc-cut"><?= h(__('Section position')) ?><output for="ifc-cut">50%</output></label>
                <input type="range" id="ifc-cut" min="0" max="100" value="50" data-cut disabled>
                <label><?= h(__('Reverse direction')) ?>
                    <input type="checkbox" role="switch" data-flip disabled></label>
            </section>
            <button type="button" data-fit>
                <svg aria-hidden="true" viewBox="0 0 24 24">
                    <path d="M8 3H3v5m13-5h5v5M3 16v5h5m8 0h5v-5M8 8h8v8H8z"/>
                </svg>
                <?= h(__('Default view')) ?>
            </button>
        </div>
    </div>
    <div class="walk-help" hidden>
        <strong><?= h(__('R · Stand 1.65 m above the floor')) ?></strong>
        <?= h(__(
            'Drag to look around. Walk with WASD or arrows. Q raises the view, E lowers it. Click a floor to ' .
            'relocate. Esc exits.',
        )) ?>
    </div>
    <div class="ifc-info">
        <div class="ifc-models">
            <h2><?= h(__('Models')) ?> <span data-model-count></span></h2>
            <label><input type="checkbox" checked data-src="<?= $this->Url->build($download) ?>"
                data-name="<?= h($primary) ?>" data-zip="<?= (int)str_ends_with(strtolower($filename), '.ifczip') ?>">
                <?= h($primary) ?></label>
            <?php foreach ($layers as $layer) : ?>
                <?php
                $destination = Workflow::destination($layer->document);
                $number = sprintf('R%02d', $layer->number);
                $name = $destination . ' · ' . $number;
                $reference = in_array($viewerPath ?? $filename, [$destination, $layer->document->path], true)
                    ? $number : $name;
                $state = $layer->number === $layer->document->published
                    ? __('Published') : __('Shared');
                ?>
                <label><input type="checkbox"
                    data-src="<?= $this->Url->build([
                        'controller' => 'Files', 'action' => 'snapshot', $id, $layer->id,
                    ]) ?>"
                    data-checksum="<?= h($layer->checksum) ?>"
                    data-name="<?= h($name) ?>"
                    data-zip="<?= (int)str_ends_with(strtolower($layer->storage_path), '.ifczip') ?>">
                    <?= h($name . ' · ' . $state) ?>
                    <?php $match = __('Content matches revision {0} ({1}).', $reference, $state); ?>
                    <span class="ifc-match" hidden><?= h($match) ?></span>
                </label>
            <?php endforeach; ?>
        </div>
        <div class="ifc-properties">
            <h2><?= h(__('Element properties')) ?></h2>
            <div data-properties><?= h(__('Select a model element to inspect it.')) ?></div>
        </div>
        <section class="ifc-clashes"
            data-running="<?= h(__('Checking geometry…')) ?>"
            data-error="<?= h(__('Could not complete the clash check.')) ?>"
            data-empty="<?= h(__('No clashes found.')) ?>"
            data-count="<?= h(__('Clashes found')) ?>"
            data-none="<?= h(__('No physical elements to check.')) ?>"
            data-skipped="<?= h(__('Elements with unchecked geometry')) ?>"
            data-failed="<?= h(__('Unchecked pairs')) ?>"
            data-limit="<?= h(__('Result limit reached. The check is incomplete.')) ?>">
            <div class="clash-title">
                <h2><?= h(__('Clash detection')) ?></h2>
                <button type="button" data-clash-export class="outline" hidden><?= h(__('Export CSV')) ?></button>
            </div>
            <div class="clash-settings">
                <label><?= h(__('Scope')) ?>
                    <select data-scope>
                        <option value="within"><?= h(__('Within each model')) ?></option>
                        <option value="between"><?= h(__('Between models')) ?></option>
                        <option value="all"><?= h(__('All visible elements')) ?></option>
                    </select>
                </label>
                <label><?= h(__('Minimum overlap')) ?> (cm³)
                    <input type="number" min="0" step="any" value="1" required data-min-volume>
                </label>
                <button type="button" data-check-clashes disabled><?= h(__('Check clashes')) ?></button>
                <button type="button" data-cancel-check class="outline" hidden><?= h(__('Cancel')) ?></button>
            </div>
            <div class="clash-summary">
                <output data-check-status aria-live="polite"></output>
                <input type="search" data-clash-filter hidden
                    placeholder="<?= h(__('Filter by model or element')) ?>"
                    aria-label="<?= h(__('Filter by model or element')) ?>">
            </div>
            <details data-clash-warning hidden>
                <summary></summary>
                <div></div>
            </details>
            <div class="clash-heading" hidden>
                <span>#</span>
                <span><?= h(__('Element A')) ?></span>
                <span><?= h(__('Element B')) ?></span>
                <span><?= h(__('Overlap')) ?> ↓</span>
            </div>
            <div data-clash-list></div>
            <div class="clash-pages" hidden>
                <button type="button" class="outline" data-clash-prev><?= h(__('Previous page')) ?></button>
                <span></span>
                <button type="button" class="outline" data-clash-next><?= h(__('Next page')) ?></button>
            </div>
        </section>
    </div>
    <?= $this->Form->create(null, [
        'url' => ['controller' => 'Previews', 'action' => 'capture', $project->id],
        'type' => 'file', 'hidden' => true, 'data-capture' => '1',
    ]) ?>
    <?= $this->Form->text('ticket') ?>
    <?= $this->Form->file('image') ?>
    <?= $this->Form->end() ?>
</section>
<?= $this->Html->script('ifc/viewer', ['type' => 'module', 'timestamp' => 'force']) ?>
