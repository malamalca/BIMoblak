<?php
declare(strict_types=1);

// Without a viewer, the no_preview element shows the download button.
if (!$viewer || !empty($revision->source_revision)) {
    return;
}

/** @var \App\View\AppView $this */
?>
<p><?= $this->Html->link(__('Download file'), $download) ?></p>
