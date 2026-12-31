<?php
declare(strict_types=1);

$priced = $revision->document_metadata['source']['with_prices'] ?? false;
$number = static fn($value): string => number_format((float)$value, 2, ',', '.');
$quantity = static function ($value): string {
    $parts = explode('.', (string)$value, 2);
    $precision = max(2, strlen(rtrim($parts[1] ?? '', '0')));

    return number_format((float)$value, $precision, ',', '.');
};
$chapters = $sourceContent ?? [];
$count = 0;
$cards = 0;
foreach ($chapters as $chapter) {
    $count += count($chapter['items']);
    $cards += (int)(bool)$chapter['items'];
}
$first = true;
$surface = $review ? ' data-review-workspace data-review-surface data-composites' : '';
?>
<section class="composites-view quants-view"<?= $surface ?>>
    <?= $this->element('source_heading', compact('review')) ?>
    <?php if ($sourceContent === null) : ?>
        <p class="message error" role="alert">Izdaje trenutno ni mogoče odpreti.
            Preverite povezavo z BIMquants ali poskusite pozneje.</p>
    <?php else : ?>
        <div class="composites-tools">
            <span>Število postavk <strong><?= $count ?></strong></span>
            <?php if ($priced && $chapters) : ?>
                <span>Skupaj <strong><?= $number($chapters[0]['total']) ?></strong></span>
            <?php else : ?>
                <span>Popis brez cen</span>
            <?php endif; ?>
            <?php if ($cards > 1) : ?>
                <button type="button" hidden data-toggle-composites>Razpri vse</button>
            <?php endif; ?>
        </div>
        <?php foreach ($chapters as $index => $chapter) : ?>
            <?php
            if ($review) {
                $target = h(json_encode($viewer->target($chapter, $index + 1), JSON_THROW_ON_ERROR));
            }
            ?>
            <?php if (!$chapter['items']) : ?>
                <h3 class="quants-group">
                    <?= h(trim($chapter['no'] . ' ' . $chapter['title'])) ?>
                    <?php if ($priced && $chapter['level'] > 1) : ?>
                        <span><?= $number($chapter['total']) ?></span>
                    <?php endif; ?>
                </h3>
                <?php if (!empty($chapter['descript'])) : ?>
                    <p><?= nl2br(h($chapter['descript'])) ?></p>
                <?php endif; ?>
                <?php if ($review) : ?>
                    <div data-composite-target="<?= $target ?>"></div>
                <?php endif; ?>
                <?php continue; ?>
            <?php endif; ?>
            <details class="composite-card"<?= $first ? ' open' : '' ?>>
                <?php $first = false; ?>
                <summary>
                    <span class="composite-code"><?= h($chapter['no']) ?></span>
                    <span class="composite-name"><?= h($chapter['title']) ?></span>
                    <span class="composite-info">
                        <span>Postavke · <?= count($chapter['items']) ?></span>
                        <span>Zadnja sprememba <?= sprintf('R%02d', $chapter['revision_no']) ?></span>
                        <?php if ($review) : ?>
                            <span data-composite-count hidden></span>
                        <?php endif; ?>
                    </span>
                    <?php if ($priced) : ?>
                        <span class="composite-total">
                            <small>Skupaj</small>
                            <strong><?= $number($chapter['total']) ?></strong>
                        </span>
                    <?php endif; ?>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </summary>
                <?php if ($review) : ?>
                    <div data-composite-target="<?= $target ?>"></div>
                <?php endif; ?>
                <?php if (!empty($chapter['descript'])) : ?>
                    <p class="composite-empty"><?= nl2br(h($chapter['descript'])) ?></p>
                <?php endif; ?>
                <?php foreach ($chapter['items'] as $position => $item) : ?>
                    <div class="quants-item">
                        <div>
                            <?php if ($review) : ?>
                                <?php $anchor = $viewer->target($chapter, $index + 1, $position + 1); ?>
                                <span data-composite-target="<?=
                                    h(json_encode($anchor, JSON_THROW_ON_ERROR))
                                ?>"></span>
                            <?php endif; ?>
                            <strong><?= h($item['no']) ?></strong>
                            <?= nl2br(h((string)$item['title'])) ?>
                            <?php if (!empty($item['descript'])) : ?>
                                <p><?= nl2br(h($item['descript'])) ?></p>
                            <?php endif; ?>
                        </div>
                        <div class="quants-values">
                            <b><?= $quantity($item['qty']) ?> <?= h(strtr((string)$item['unit'], [
                                '^2' => '²', '^3' => '³',
                            ])) ?></b>
                            <?php if ($priced) : ?>
                                <span>× <?= $number($item['price']) ?></span>
                                <b>= <?= $number($item['amount']) ?></b>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </details>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
