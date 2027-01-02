<?php $this->assign('title', 'Povezava z Google Drive') ?>
<article class="editor">
    <small><?= h($company->name) ?></small>
    <h1>Povezava z Google Drive</h1>
    <p>Izbrali ste mapo <strong><?= h($form->root) ?></strong>
        na disku <strong><?= h($drive ?: 'Moj disk') ?></strong>.</p>
    <p>Prijavite se z namenskim računom podjetja. Google bo zahteval dovoljenje za branje in spreminjanje
        vseh datotek tega računa. Po vrnitvi v BIMoblak preverite mapo in shranite povezavo.</p>
    <nav class="actions">
        <?= $this->Html->link('Odpri Google in odobri dostop', $url, ['rel' => 'noreferrer']) ?>
        <?= $this->Html->link('Prekliči', ['action' => 'storage', $company->id]) ?>
    </nav>
</article>
