<?php
declare(strict_types=1);

use App\Lib\Issue;

/** @var \App\View\AppView $this */
$events = [
    [__('Submitted'), $version->created, $version->author_id],
    [__('Shared'), $version->shared_at, $version->shared_by],
    [__('Published'), $version->published_at, $version->published_by],
];
?>
<div class="revision-detail is-<?= h($status) ?>" popover="auto" id="<?= h($detailId) ?>">
    <a href="<?= $reviewUrl ?>">
        <strong><?= h($heading) ?></strong>
        <span><?= h(__('Purpose') . ' · ' . Issue::purpose($version)) ?></span>
    </a>
    <span><?= h(Issue::usage($version)) ?></span>
    <div class="revision-events">
        <b><?= h(__('History')) ?></b>
        <?php foreach ($events as [$event, $date, $actor]) : ?>
            <?php if ($date) : ?>
                <div>
                    <?= h($event) ?> · <time><?= h($date->i18nFormat('dd.MM.yyyy HH:mm')) ?></time>
                    <?= isset($names[$actor]) ? ' · ' . h($names[$actor]) : '' ?>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
</div>
