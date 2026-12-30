<?php $this->assign('title', 'Moj račun'); ?>
<h1>Moj račun</h1>
<article>
    <h2><?= h($user->name) ?></h2>
    <p><?= h($user->email) ?></p>
    <strong>Moja koda za sodelovanje</strong>
    <code><?= h($user->id) ?></code>
    <p>Za dostop do projekta drugega podjetja pošljite to kodo njegovemu skrbniku.</p>
</article>
<div class="grid">
<article>
<h2>Sprememba gesla</h2>
<?= $this->Form->create() ?>
<?= $this->Form->hidden('operation', ['value' => 'change_password']) ?>
<?= $this->Form->control('current', [
    'type' => 'password',
    'label' => 'Trenutno geslo',
    'autocomplete' => 'current-password',
    'required' => true,
]) ?>
<?= $this->element('new_password', ['creating' => false, 'required' => true]) ?>
<p>Sprememba gesla prekliče seje, povezave OAuth in žetone MCP.</p>
<?= $this->Form->button('Spremeni geslo') ?>
<?= $this->Form->end() ?>
</article>
<article>
<h2>Dostop MCP</h2>
<code><?= h($this->Url->build('/mcp', ['fullBase' => true])) ?></code>
<h3>Povezave OAuth</h3>
<p>V odjemalcu MCP izberite prijavo OAuth in potrdite dostop v BIMoblaku.</p>
<?php foreach ($grants as $grant) : ?>
    <p><?= h($grant->label) ?> · <?= $grant->scope === 'write' ? 'Pisanje' : 'Branje' ?>
        · <?= h($grant->expires->format('d.m.Y')) ?>
        <?php if ($grant->last_used) : ?>
            · Zadnja uporaba: <?= h($grant->last_used->format('d.m.Y H:i')) ?>
        <?php endif; ?>
    <?= $this->Form->postLink('Prekliči', ['action' => 'disconnect', $grant->id], ['class' => 'danger']) ?></p>
<?php endforeach; ?>
<h3>Osebni žetoni</h3>
<?php if (isset($secret)) : ?>
    <p>Žeton je prikazan samo enkrat. Shranite ga na varno.</p><code><?= h($secret) ?></code>
<?php endif; ?>
<?php foreach ($tokens as $token) : ?>
    <p><?= h($token->name) ?> · <?= $token->scope === 'write' ? 'Pisanje' : 'Branje' ?>
        · <?= h($token->expires->format('d.m.Y')) ?>
    <?= $this->Form->postLink('Prekliči', ['action' => 'revoke', $token->id], ['class' => 'danger']) ?></p>
<?php endforeach; ?>
<?= $this->Form->create(null, ['id' => 'token']) ?>
<?= $this->Form->hidden('operation', ['value' => 'token']) ?>
<?= $this->Form->control('name', ['label' => 'Ime povezave', 'maxlength' => 80, 'required' => true]) ?>
<?= $this->Form->control('scope', [
    'label' => 'Dovoljenja',
    'options' => ['read' => 'Branje', 'write' => 'Branje in pisanje'],
]) ?>
<?= $this->Form->control('current', [
    'id' => 'verify', 'type' => 'password',
    'label' => 'Trenutno geslo',
    'autocomplete' => 'current-password',
    'required' => true,
]) ?>
<?= $this->Form->button('Ustvari žeton za 90 dni') ?>
<?= $this->Form->end() ?>
</article></div>
