<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<p class="message error" data-offline hidden>
    <?= h(__('Offline. Current authorization cannot be verified.')) ?>
</p>
<p data-result><?= h(__('Checked online at {0}', date('d.m.Y H:i:s'))) ?> ·
    <?= $this->Html->link(__('Refresh'), $this->getRequest()->getRequestTarget()) ?></p>
