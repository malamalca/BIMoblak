<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
?>
<p><?= h(__('No active CDE projects are available to you.')) ?></p>
<?= $this->Html->link('Projekti', [
    'controller' => 'Projects', 'action' => 'index',
]) ?>
