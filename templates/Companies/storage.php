<?php
$this->assign('title', 'Shramba');
$providers = [
    'synology' => 'Synology', 'nextcloud' => 'Nextcloud', 'sharepoint' => 'SharePoint', 'dropbox' => 'Dropbox',
];
$labels = [
    'synology' => ['url' => 'Naslov DSM', 'account' => 'Storitveni račun', 'password' => 'Geslo'],
    'nextcloud' => ['url' => 'Naslov Nextcloud', 'account' => 'ID uporabnika', 'password' => 'Geslo aplikacije'],
    'sharepoint' => [
        'url' => 'Naslov mesta SharePoint', 'tenant' => 'ID najemnika (Tenant ID)',
        'account' => 'ID aplikacije (Client ID)', 'password' => 'Skrivnost aplikacije (Client secret)',
    ],
    'dropbox' => ['account' => 'App key'],
][$form->provider];
$examples = [
    'synology' => ['https://nas.example.com:5001', '/Projekti'],
    'nextcloud' => ['https://cloud.example.com', '/Projekti'],
    'sharepoint' => ['https://example.sharepoint.com/sites/Projekti', '/Dokumenti/Projekti'],
    'dropbox' => ['', '/Projekti'],
][$form->provider];
$active = $saved?->provider === $form->provider;
?>
<article class="editor">
<small><?= h($company->name) ?></small>
<h1>Shramba</h1>
<p>
    <?= $saved ? 'V uporabi: ' . h($providers[$saved->provider] ?? $saved->provider)
        : 'Podjetje še nima shrambe za datoteke projektov.' ?>
</p>
<nav class="actions" aria-label="Ponudnik shrambe">
    <?php foreach ($providers as $key => $name) : ?>
        <?= $this->Html->link(
            $name,
            ['action' => 'storage', $company->id, '?' => ['provider' => $key]],
            $key === $form->provider ? ['aria-current' => 'page'] : [],
        ) ?>
    <?php endforeach; ?>
</nav>
<?= $this->Form->create(null, ['type' => 'post', 'autocomplete' => 'off']) ?>
<?= $this->Form->hidden('provider', ['value' => $form->provider]) ?>
<?php foreach (['url', 'tenant', 'account'] as $field) : ?>
    <?php if (isset($labels[$field])) : ?>
        <?= $this->Form->control($field, [
            'type' => 'text', 'label' => $labels[$field], 'value' => $form->$field, 'required' => true,
            'maxlength' => $field === 'url' ? 500 : 255, 'placeholder' => $field === 'url' ? $examples[0] : '',
        ]) ?>
    <?php endif; ?>
<?php endforeach; ?>
<?php if (isset($labels['password'])) : ?>
    <?= $this->Form->control('password', [
        'type' => 'password', 'label' => $labels['password'], 'value' => '', 'required' => !$active,
        'autocomplete' => 'new-password',
        'placeholder' => $active ? 'Prazno ohrani shranjeno geslo' : '',
    ]) ?>
<?php endif; ?>
<?= $this->Form->control('root', [
    'type' => 'text', 'label' => 'Mapa podjetja', 'value' => $form->root, 'required' => true, 'maxlength' => 500,
    'placeholder' => $examples[1],
]) ?>
<p>Mapa mora že obstajati. Podjetja ne smejo uporabljati skupnih ali gnezdenih map.</p>
<?php if ($connect) : ?>
    <p><?= $this->Html->link('Odpri Dropbox in odobri dostop', $connect, [
        'target' => '_blank', 'rel' => 'noopener noreferrer',
    ]) ?></p>
    <?= $this->Form->control('code', ['type' => 'text', 'label' => 'Koda iz Dropboxa', 'value' => '']) ?>
<?php elseif ($connected) : ?>
    <p>Račun Dropbox je povezan. Nastavitve še niso shranjene.</p>
<?php elseif ($form->provider === 'dropbox' && $active) : ?>
    <?= $this->Form->control('reconnect', ['type' => 'checkbox', 'label' => 'Ponovno poveži račun Dropbox']) ?>
<?php endif; ?>
<?php if ($linked && $saved) : ?>
    <?= $this->Form->control('confirm', [
        'type' => 'checkbox',
        'label' => 'Dovoli spremembo strežnika ali mape. Povezani projekti (' . $linked .
            ') bodo zaprti, dokler jih skrbnik strežnika ne preseli z ukazom cde relocate.',
    ]) ?>
<?php endif; ?>
<?= $this->Form->button(
    $form->provider === 'dropbox' && !$active && !$connect && !$connected ? 'Nadaljuj' : 'Preveri povezavo in shrani',
) ?>
<?= $this->Form->end() ?>
</article>
