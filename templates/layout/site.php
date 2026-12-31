<?php
declare(strict_types=1);

use Cake\Routing\Router;

/** @var \App\View\AppView $this */
/** @var array<string, string> $site */
$action = $this->getRequest()->getParam('action');
$title = $this->fetch('title');
$description = $this->fetch('description');
$address = Router::url(
    $action === 'home' ? '/' : ['controller' => 'Site', 'action' => $action],
    true,
);
$links = ['features' => 'Funkcije', 'pricing' => 'Cenik', 'install' => 'Namestitev'];
?>
<!doctype html>
<html lang="sl">
<head>
    <?= $this->Html->charset() ?>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($title) ?> · BIMoblak</title>
    <meta name="description" content="<?= h($description) ?>">
    <meta property="og:title" content="<?= h($title) ?>">
    <meta property="og:description" content="<?= h($description) ?>">
    <meta property="og:type" content="website">
    <meta property="og:url" content="<?= h($address) ?>">
    <link rel="canonical" href="<?= h($address) ?>">
    <?= $this->Html->meta('icon', '/favicon.svg', ['type' => 'image/svg+xml']) ?>
    <?= $this->Html->css('site', ['timestamp' => 'force']) ?>
</head>
<body>
<a class="skip" href="#vsebina">Na vsebino</a>
<header class="top">
    <a class="brand" href="<?= $this->Url->build('/') ?>">BIMoblak.si</a>
    <nav aria-label="Glavni meni">
        <?php foreach ($links as $key => $label) : ?>
            <?= $this->Html->link(
                $label,
                ['controller' => 'Site', 'action' => $key],
                $key === $action ? ['aria-current' => 'page'] : [],
            ) ?>
        <?php endforeach; ?>
        <?php if ($this->getCurrentUser()) : ?>
            <?= $this->Html->link('Projekti', '/') ?>
        <?php else : ?>
            <?= $this->Html->link('Prijava', ['controller' => 'Users', 'action' => 'login']) ?>
        <?php endif; ?>
    </nav>
</header>
<main id="vsebina">
    <?= $this->fetch('content') ?>
</main>
<footer class="bottom">
    <span>BIMoblak, skupno podatkovno okolje (CDE) za BIM projekte</span>
    <nav aria-label="Povezave v nogi">
        <a href="<?= h($site['source']) ?>">Izvorna koda</a>
        <?= $this->Html->link('Namestitev', ['controller' => 'Site', 'action' => 'install']) ?>
        <?= $this->Html->link('Zasebnost', ['controller' => 'Site', 'action' => 'privacy']) ?>
        <?php if ($site['email']) : ?>
            <a href="mailto:<?= h($site['email']) ?>"><?= h($site['email']) ?></a>
        <?php endif; ?>
    </nav>
</footer>
</body>
</html>
