<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<?php if ($space->scan_requested) : ?>
    <p><?= h(__('Full export scan queued for the next scheduled run.')) ?></p>
<?php endif; ?>
<p class="scan-status"><?= h($space->scanned
    ? __('Last export scan · {0}', $space->scanned->i18nFormat('dd MMM yyyy HH:mm'))
    : __('Waiting for first export scan')) ?></p>
