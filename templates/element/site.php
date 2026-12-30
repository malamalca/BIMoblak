<?php
declare(strict_types=1);

use App\Lib\DocumentMetadata;

/** @var \App\View\AppView $this */
$groups = array_fill_keys($activeDisciplines, []);
foreach ($rows as $revision) {
    $code = DocumentMetadata::discipline($revision->document->path, $stages[$stage]);
    $groups[$code][] = $revision;
}
?>
<section class="site-home" data-online>
    <div data-result>
        <h2><?= h(__('Authorized for construction')) ?> <small><?= count($rows) ?></small></h2>
        <?= $this->Html->link(__('Annotations') . ' (' . $openCount . ')', $url(['tab' => 'annotations'])) ?>
        <details class="site-search"<?= array_diff($filters, ['']) ? ' open' : '' ?>>
            <summary>
                <svg aria-hidden="true"><use href="#lens"/></svg>
                <?= h(__('Search')) ?>
                <svg aria-hidden="true"><use href="#arrow"/></svg>
            </summary>
            <?= $this->element('filters', compact('id', 'url', 'activeDisciplines')) ?>
        </details>
        <?php foreach (array_filter($groups) as $code => $revisions) : ?>
            <section class="site-discipline">
                <h3><?= h($code !== '' ? $code : __('No discipline')) ?></h3>
                <?php foreach ($revisions as $revision) : ?>
                    <?php
                    $meta = DocumentMetadata::submitted($revision);
                    $file = basename($revision->storage_path);
                    $label = DocumentMetadata::label($meta);
                    $info = [
                        $meta['location'],
                        strtoupper(pathinfo($file, PATHINFO_EXTENSION)),
                        $revision->published_at->i18nFormat('dd.MM.yyyy'),
                    ];
                    ?>
                    <article>
                        <a class="drawing"
                            href="<?= $this->Url->build([
                                'controller' => 'Reviews', 'action' => 'review', $id, $revision->id,
                            ]) ?>"
                            title="<?= h($file) ?>">
                            <strong><?= h($label) ?></strong>
                            <b><?= sprintf('R%02d', $revision->number) ?></b>
                            <small><?= h(implode(' · ', array_filter($info, 'strlen'))) ?></small>
                        </a>
                        <div class="site-actions">
                            <?= $this->Html->link(__('Download'), [
                                'controller' => 'Files', 'action' => 'snapshot', $id, $revision->id,
                            ], ['aria-label' => __('Download') . ' · ' . $label]) ?>
                            <?= $this->Html->link(__('Check revision'), [
                                'controller' => 'Revisions', 'action' => 'check', $id, $revision->id,
                            ], ['aria-label' => __('Check revision') . ' · ' . $label]) ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
        <?php if (!$rows) : ?>
            <p class="empty"><?= h(__('No revisions to display.')) ?></p>
        <?php endif; ?>
    </div>
    <?= $this->element('online') ?>
</section>
