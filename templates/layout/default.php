<?php
$me = $this->getCurrentUser();
$page = $this->getRequest()->getParam('controller');
$account = $page === 'Users' && $this->getRequest()->getParam('action') === 'account';
?>
<!doctype html>
<html lang="sl" data-theme="light">
<head>
    <?= $this->Html->charset() ?>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= $this->Html->meta('icon', '/favicon.svg', ['type' => 'image/svg+xml']) ?>
    <title><?= h($this->fetch('title')) ?> · BIMoblak</title>
    <?= $this->Html->css('portal', ['timestamp' => 'force']) ?>
    <?= $this->Html->css('app', ['timestamp' => 'force']) ?>
    <?= $this->Html->script('portal', ['defer' => true, 'timestamp' => 'force']) ?>
</head>
<body>
<main class="administration<?= !$me ? ' login-page' : '' ?>">
    <header class="switches">
        <a class="project-home" href="<?= $this->Url->build('/') ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M2 21h20M5 21V4h9v17m0-12h5v12M8 8h2m-2 4h2m-2 4h2"/>
            </svg>
            <strong>BIMoblak</strong>
        </a>
        <?php if ($me) : ?>
            <details class="menu account">
                <summary aria-label="Moj račun">
                    <svg viewBox="0 0 24 24" aria-hidden="true">
                        <circle cx="12" cy="12" r="9"/><circle cx="12" cy="10" r="3"/><path d="M6 19q6-8 12 0"/>
                    </svg>
                </summary>
                <div>
                    <strong><?= h($me->name) ?></strong>
                    <span><?= h($me->email) ?></span>
                    <?= $this->Html->link('Moj račun', ['controller' => 'Users', 'action' => 'account']) ?>
                    <?= $this->Form->postLink('Odjava', ['controller' => 'Users', 'action' => 'logout']) ?>
                </div>
            </details>
        <?php endif; ?>
    </header>
    <?php if ($me) : ?>
        <nav class="primary">
            <?php
            $links = ['Projects' => 'Projekti'];
            if ($me->isSystem()) {
                $links['Companies'] = 'Podjetja';
                if ($page === 'Users' && !$account) {
                    $page = 'Companies';
                }
            } elseif ($me->isAdmin()) {
                $links['Users'] = 'Uporabniki';
            }
            ?>
            <?php foreach ($links as $key => $label) : ?>
                <?= $this->Html->link(
                    $label,
                    ['controller' => $key, 'action' => 'index'],
                    $key === $page && !$account ? ['aria-current' => 'page'] : [],
                ) ?>
            <?php endforeach; ?>
            <?php if ($me->isAdmin() && !$me->isSystem()) : ?>
                <?= $this->Html->link(
                    'Shramba',
                    ['controller' => 'Companies', 'action' => 'storage', $me->company_id],
                    $page === 'Companies' ? ['aria-current' => 'page'] : [],
                ) ?>
            <?php endif; ?>
            <?= $this->Html->link(
                'Moj račun',
                ['controller' => 'Users', 'action' => 'account'],
                $account ? ['aria-current' => 'page'] : [],
            ) ?>
        </nav>
    <?php endif; ?>
    <div class="flashes"><?= $this->Flash->render() ?></div>
    <?= $this->fetch('content') ?>
</main>
</body>
</html>
