<?php $this->assign('title', 'Povezava MCP'); ?>
<article class="editor">
    <small>OAuth · <?= h($this->getCurrentUser()->email) ?></small>
    <h1>Dovolite povezavo z BIMoblakom?</h1>
    <p>Aplikacija <strong><?= h($clientName) ?></strong> želi dostop do vaših projektov.
        Ime aplikacije ni preverjeno. Nadaljujte le, če poznate aplikacijo in ciljni naslov.</p>
    <code><?= h($redirect) ?></code>
    <p>Dovoljenje velja največ 90 dni. V razdelku Moj račun ga lahko kadarkoli prekličete.</p>
    <?= $this->Form->create(null, ['type' => 'post']) ?>
    <?php $this->Form->unlockField('decision'); ?>
    <?= $this->Form->hidden('request_id', ['value' => $requestId]) ?>
    <?php if ($requestedScope === 'write') : ?>
        <?= $this->Form->control('scope', ['label' => 'Dovoljenja', 'options' => [
            'read' => 'Samo branje in prenos datotek', 'write' => 'Branje, prenos in spreminjanje podatkov',
        ]]) ?>
    <?php else : ?>
        <p>Dostop je omejen na branje in prenos datotek.</p>
    <?php endif; ?>
    <?= $this->Form->button('Dovoli', ['name' => 'decision', 'value' => 'allow']) ?>
    <?= $this->Form->button('Zavrni', ['name' => 'decision', 'value' => 'deny', 'class' => 'secondary']) ?>
    <?= $this->Form->end() ?>
</article>
