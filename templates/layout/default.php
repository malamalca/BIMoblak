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
<svg class="icons" aria-hidden="true">
    <symbol id="edit" viewBox="0 0 24 24">
        <path d="M4 16 16.5 3.5a2.83 2.83 0 0 1 4 4L8 20l-5 1zM14 6l4 4"/>
    </symbol>
    <symbol id="remove" viewBox="0 0 24 24">
        <path d="M3 6h18M9 6V3h6v3m-10 0 1 14a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1l1-14M10 10v7m4-7v7"/>
    </symbol>
    <symbol id="add-project" viewBox="0 0 24 24">
        <path d="M12 20H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h6l2 3h8a2 2 0 0 1 2 2v3M14 17h8m-4-4v8"/>
    </symbol>
    <symbol id="settings" viewBox="0 0 24 24">
        <path d="M3 7h3m5 0h10M3 17h10m5 0h3"/>
        <circle cx="8.5" cy="7" r="2.5"/><circle cx="15.5" cy="17" r="2.5"/>
    </symbol>
    <symbol id="building" viewBox="0 0 24 24">
        <path d="M2 21h20M5 21V4h9v17m0-12h5v12M8 8h2m-2 4h2m-2 4h2"/>
    </symbol>
    <symbol id="person" viewBox="0 0 24 24">
        <circle cx="12" cy="12" r="9"/><circle cx="12" cy="10" r="3"/><path d="M6 19q6-8 12 0"/>
    </symbol>
    <symbol id="folder" viewBox="0 0 24 24">
        <path d="M3 6a2 2 0 0 1 2-2h5l2 3h7a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2ZM3 10h18"/>
    </symbol>
    <symbol id="team" viewBox="0 0 24 24">
        <circle cx="8.5" cy="8" r="3.5"/>
        <path d="M2 20v-1a5 5 0 0 1 5-5h3a5 5 0 0 1 5 5v1M16 5a3.5 3.5 0 0 1 0 6.5M18 14a5 5 0 0 1 4 5v1"/>
    </symbol>
    <symbol id="drive" viewBox="0 0 24 24">
        <path d="M3 13l3-9h12l3 9v6H3ZM3 13h18M16 16h1M12 16h.1"/>
    </symbol>
</svg>
<main class="administration<?= !$me ? ' login-page' : '' ?>">
    <header class="switches">
        <a class="project-home" href="<?= $this->Url->build('/') ?>">
            <svg aria-hidden="true"><use href="#building"/></svg>
            <strong>BIMoblak</strong>
        </a>
        <?php if ($me) : ?>
            <details class="menu account">
                <summary aria-label="Moj račun">
                    <svg aria-hidden="true"><use href="#person"/></svg>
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
        <nav class="primary" aria-label="Glavni meni">
            <?php
            $links = [
                ['Projekti', ['controller' => 'Projects', 'action' => 'index'], 'folder', $page === 'Projects'],
            ];
            if ($me->isSystem()) {
                $links[] = ['Podjetja', ['controller' => 'Companies', 'action' => 'index'], 'building',
                    $page === 'Companies' || ($page === 'Users' && !$account)];
            } elseif ($me->isAdmin()) {
                $links[] = ['Uporabniki', ['controller' => 'Users', 'action' => 'index'], 'team',
                    $page === 'Users' && !$account];
                $links[] = ['Shramba', ['controller' => 'Companies', 'action' => 'storage', $me->company_id],
                    'drive', $page === 'Companies'];
            }
            $links[] = ['Moj račun', ['controller' => 'Users', 'action' => 'account'], 'person', $account];
            ?>
            <?php foreach ($links as [$label, $url, $icon, $current]) : ?>
                <a href="<?= $this->Url->build($url) ?>"<?= $current ? ' aria-current="page"' : '' ?>>
                    <svg aria-hidden="true"><use href="#<?= h($icon) ?>"/></svg>
                    <?= h($label) ?>
                </a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <div class="flashes"><?= $this->Flash->render() ?></div>
    <?= $this->fetch('content') ?>
</main>
</body>
</html>
