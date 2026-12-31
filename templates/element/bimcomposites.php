<?php
declare(strict_types=1);

$composites = $sourceContent;
$review = $annotate && $composites;
$layerCount = static function (int $count): string {
    return $count . ' ' . match ($count % 100) {
        1 => 'sloj',
        2 => 'sloja',
        3, 4 => 'sloji',
        default => 'slojev',
    };
};
$thickness = static function (string $display): string {
    // Drop alignment padding only for numbers and ranges. Preserve custom labels and precision.
    if (!preg_match('/^\d+(?:,\d+)?(?:-\d+(?:,\d+)?)?$/D', $display)) {
        return $display;
    }

    return str_replace('-', '–', (string)preg_replace('/(?:^|(?<=-))0+(?=\d)/', '', $display));
};
?>
<section class="composites-view"<?= $review ? ' data-review-workspace data-review-surface data-composites' : '' ?>>
    <?= $this->element('source_heading') ?>
    <?php if ($review && $canDecide) : ?>
        <template data-add-composite-note>
            <button type="button" class="composite-add">
                <svg viewBox="0 0 24 24" aria-hidden="true">
                    <path d="M5 18H3V4h18v14h-9l-5 4v-4Z M12 7v8M8 11h8"/>
                </svg>
                <span>Pripomba na sestavo</span>
            </button>
        </template>
    <?php endif; ?>
    <?php if ($composites === null) : ?>
        <p class="message error" role="alert">Izdaje trenutno ni mogoče odpreti.
            Preverite povezavo z BIMcomposites ali poskusite pozneje.</p>
    <?php elseif (!$composites) : ?>
        <p>V tej izdaji ni konstrukcij.</p>
    <?php else : ?>
        <?php if (count($composites) > 1) : ?>
            <div class="composites-tools">
                <span>Število konstrukcij <strong><?= count($composites) ?></strong></span>
                <button type="button" hidden data-toggle-composites>Razpri vse</button>
            </div>
        <?php endif; ?>
        <?php foreach ($composites as $index => $item) : ?>
            <?php
            $targets = $review ? $viewer->targets($item, $index) : [];
            $count = count(array_filter($item['layers'], static fn($layer) => !isset($layer['heading'])));
            ?>
            <details class="composite-card"<?= $index === 0 ? ' open' : '' ?>>
                <summary>
                    <span class="composite-code"><?= h($item['code']) ?></span>
                    <span class="composite-name"><?= h($item['name']) ?></span>
                    <span class="composite-info">
                        <span><?= h($layerCount($count)) ?></span>
                        <span>Zadnja sprememba <?= sprintf('R%02d', $item['changed']) ?></span>
                        <?php if ($review) : ?>
                            <span data-composite-count hidden></span>
                        <?php endif; ?>
                    </span>
                    <span class="composite-total">
                        <small>Skupaj</small>
                        <strong><?= h($thickness($item['thickness'])) ?> cm</strong>
                    </span>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </summary>
                <?php if ($review) : ?>
                    <div data-composite-target="<?= h(json_encode($targets[0], JSON_THROW_ON_ERROR)) ?>"></div>
                <?php endif; ?>
                <?php if ($count) : ?>
                    <table aria-label="<?= h('Sloji konstrukcije ' . $item['code']) ?>">
                        <thead>
                            <tr><th scope="col">Št.</th><th scope="col">Sloj</th><th scope="col">Debelina (cm)</th></tr>
                        </thead>
                        <tbody>
                        <?php $position = 1; ?>
                        <?php foreach ($item['layers'] as $layer) : ?>
                            <?php if (isset($layer['heading'])) : ?>
                                <tr class="composite-group"><th colspan="3"><?= h($layer['heading']) ?></th></tr>
                            <?php else : ?>
                                <tr>
                                    <td><?= $position ?></td>
                                    <td>
                                        <?php if ($review) : ?>
                                            <span data-composite-target="<?=
                                                h(json_encode($targets[$position], JSON_THROW_ON_ERROR))
                                            ?>"></span>
                                        <?php endif; ?>
                                        <?php if ($layer['code'] !== '') : ?>
                                            <strong><?= h($layer['code']) ?></strong>
                                        <?php endif; ?>
                                        <?= h($layer['text']) ?>
                                    </td>
                                    <td>
                                        <?= $layer['thickness'] === '' ? '—' : h($thickness($layer['thickness'])) ?>
                                    </td>
                                </tr>
                                <?php $position++; ?>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else : ?>
                    <p class="composite-empty">Ni prikazanih slojev.</p>
                <?php endif; ?>
            </details>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
