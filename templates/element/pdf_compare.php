<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
$current = isset($revision) ? sprintf('R%02d', $revision->number) : __('Working copy');
?>
<dialog class="pdf-compare" aria-label="<?= h(__('Compare revisions')) ?>"
    data-loading="<?= h(__('Loading PDF…')) ?>"
    data-error="<?= h(__('Comparison unavailable. Check access and try again.')) ?>"
    data-first="<?= h(__('Select two reference points on the earlier plan.')) ?>"
    data-second="<?= h(__('Select the same points in order on the current plan.')) ?>"
    data-area="<?= h(__('Drag a rectangle around the area to compare.')) ?>"
    data-distance="<?= h(__('Choose points farther apart.')) ?>"
    data-help="<?= h(__('Drag to pan. Scroll to zoom. Space switches revisions.')) ?>">
    <div class="compare-head">
        <div class="compare-pair">
            <select data-base aria-label="<?= h(__('Earlier revision')) ?>">
                <?php foreach ($comparisons as $key => $label) : ?>
                    <option value="<?= h($this->Url->build([
                        'controller' => 'Files', 'action' => 'snapshot', $id, $key,
                    ], ['escape' => false])) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
            <label data-earlier hidden>
                <input data-before type="number" min="1" value="1" aria-label="<?= h(__('Earlier page')) ?>">
                / <span data-count></span>
            </label>
            <span aria-hidden="true">→</span>
            <strong data-current><?= h($current) ?></strong>
            <label data-later hidden>
                <input data-after type="number" min="1" value="1" aria-label="<?= h(__('Current page')) ?>">
                / <span data-total></span>
            </label>
        </div>
        <div class="compare-modes" role="group" aria-label="<?= h(__('Display mode')) ?>">
            <button type="button" data-mode="diff"><?= h(__('Differences')) ?></button>
            <button type="button" data-mode="overlay"><?= h(__('Overlay')) ?></button>
            <button type="button" data-mode="split"><?= h(__('Side by side')) ?></button>
            <button type="button" data-mode="old"></button>
            <button type="button" data-mode="new"><?= h($current) ?></button>
        </div>
        <div class="compare-actions">
            <button type="button" data-panel aria-controls="compare-panel" aria-expanded="true">
                <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="2"/>
                    <path d="M14 4v16"/></svg>
                <?= h(__('Tools')) ?>
            </button>
            <button type="button" data-close aria-label="<?= h(__('Close')) ?>">×</button>
        </div>
    </div>
    <div class="compare-body">
        <div class="compare-stage">
            <div class="compare-strip">
                <div data-diff>
                    <span class="removed">− <?= h(__('Removed')) ?></span>
                    <span class="added">+ <?= h(__('Added')) ?></span>
                    <label><input type="checkbox" checked data-boxes><?= h(__('Mark changes')) ?></label>
                </div>
                <label data-opacity hidden>
                    <span data-left></span>
                    <input data-alpha type="range" min="0" max="100" value="50">
                    <?= h($current) ?>
                    <output data-value>50%</output>
                </label>
                <div class="compare-zoom">
                    <button type="button" data-minus aria-label="<?= h(__('Zoom out')) ?>">−</button>
                    <output data-zoom></output>
                    <button type="button" data-plus aria-label="<?= h(__('Zoom in')) ?>">+</button>
                    <button type="button" data-fit><?= h(__('Fit page')) ?></button>
                </div>
            </div>
            <canvas data-screen tabindex="0" aria-label="<?= h(__('Compare revisions')) ?>"></canvas>
            <div class="compare-hint">
                <span data-message role="status"></span>
                <button type="button" data-cancel hidden><?= h(__('Cancel')) ?></button>
            </div>
        </div>
        <div id="compare-panel">
            <div class="compare-settings">
                <button type="button" data-align>
                    <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="7"/>
                        <path d="M12 1v6m0 10v6M1 12h6m10 0h6"/></svg>
                    <?= h(__('Align by two points')) ?>
                </button>
                <button type="button" data-reset hidden><?= h(__('Reset alignment')) ?></button>
                <button type="button" data-select>
                    <svg aria-hidden="true" viewBox="0 0 24 24">
                        <rect x="3" y="4" width="18" height="16" rx="1" stroke-dasharray="4 3"/>
                    </svg>
                    <?= h(__('Select area')) ?>
                </button>
                <button type="button" data-clear hidden><?= h(__('Entire sheet')) ?></button>
            </div>
            <div class="compare-nav">
                <strong><?= h(__('Change areas')) ?></strong>
                <output data-index aria-live="polite"></output>
                <button type="button" data-prev aria-label="<?= h(__('Previous change')) ?>">‹</button>
                <button type="button" data-next aria-label="<?= h(__('Next change')) ?>">›</button>
            </div>
            <div data-list data-label="<?= h(__('Change area')) ?>" data-added="<?= h(__('Added')) ?>"
                data-removed="<?= h(__('Removed')) ?>" data-changed="<?= h(__('Changed')) ?>"></div>
            <span data-empty hidden><?= h(__('No change areas detected.')) ?></span>
        </div>
    </div>
</dialog>
