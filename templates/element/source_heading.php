<?php
declare(strict_types=1);

use Cake\I18n\Date;

$this->Html->css('composites', ['block' => true, 'timestamp' => 'force']);
$provider = $revision->document->source_type;
$resource = $provider === 'BIMquants' ? '/category-revisions/view/' : '/project-revisions/view/';
$meta = $revision->document_metadata;
$source = $meta['source'];
$issued = new Date($source['date']);
?>
<div class="composites-heading">
    <h2><?= h($meta['title'] ?: $meta['document_no']) ?></h2>
    <span class="composites-revision"><?= sprintf('R%02d', $revision->number) ?></span>
    <?php if ($sourceUrl) : ?>
        <a href="<?= h($sourceUrl . $resource . $revision->source_revision) ?>"
            target="_blank" rel="noopener noreferrer" title="Odpri izdajo v <?= h($provider) ?>">
            <?= h($provider) ?>
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M14 4h6v6M20 4 10 14M10 5H5v14h14v-5"/>
            </svg>
        </a>
    <?php endif; ?>
</div>
<div class="composites-meta">
    <time datetime="<?= h($source['date']) ?>"><?= h($issued->format('j. n. Y')) ?></time>
    <?php if ($source['author'] !== '') : ?>
        <span><?= h($source['author']) ?></span>
    <?php endif; ?>
</div>
<?php if ($source['description'] !== '') : ?>
    <p class="composites-description"><?= nl2br(h($source['description'])) ?></p>
<?php endif; ?>
<?php if ($review && $canDecide) : ?>
    <template data-add-composite-note>
        <button type="button" class="composite-add">
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M5 18H3V4h18v14h-9l-5 4v-4Z M12 7v8M8 11h8"/>
            </svg>
            <span><?= $provider === 'BIMquants' ? 'Pripomba na poglavje' : 'Pripomba na sestavo' ?></span>
        </button>
    </template>
<?php endif; ?>
