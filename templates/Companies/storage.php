<?php
$this->assign('title', 'Shramba');
$providers = [
    'synology' => 'Synology', 'nextcloud' => 'Nextcloud', 'sharepoint' => 'SharePoint', 'dropbox' => 'Dropbox',
    'googledrive' => 'Google Drive', 's3' => 'S3',
    'connector' => 'Lokalna shramba (SMB)',
];
$labels = [
    'connector' => [],
    'synology' => ['url' => 'Naslov DSM', 'account' => 'Storitveni račun', 'password' => 'Geslo'],
    'nextcloud' => ['url' => 'Naslov Nextcloud', 'account' => 'ID uporabnika', 'password' => 'Geslo aplikacije'],
    'sharepoint' => [
        'url' => 'Naslov mesta SharePoint', 'tenant' => 'ID najemnika (Tenant ID)',
        'account' => 'ID aplikacije (Client ID)', 'password' => 'Skrivnost aplikacije (Client secret)',
    ],
    'dropbox' => ['account' => 'App key'],
    'googledrive' => [],
    's3' => [
        'url' => 'Naslov storitve S3 (endpoint)', 'account' => 'ID ključa (Access Key ID)',
        'password' => 'Tajni ključ (Secret Access Key)',
    ],
][$form->provider];
$examples = [
    'connector' => ['', '/Projekti'],
    'synology' => ['https://nas.example.com:5001', '/Projekti'],
    'nextcloud' => ['https://cloud.example.com', '/Projekti'],
    'sharepoint' => ['https://example.sharepoint.com/sites/Projekti', '/Dokumenti/Projekti'],
    'dropbox' => ['', '/Projekti'],
    'googledrive' => ['', '/Projekti'],
    's3' => ['https://s3.eu-central-1.amazonaws.com', '/Projekti'],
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
<?php if (isset($googleSetup)) : ?>
    <p><?= h(__('Configure the Google Drive OAuth client on the server.')) ?>
        Skrbnik strežnika naj nastavi <code>GOOGLE_DRIVE_CLIENT_ID</code> in
        <code>GOOGLE_DRIVE_CLIENT_SECRET</code> ter v Googlu registrira povratni naslov
        <code><?= h($googleSetup) ?></code>.</p>
</article>
    <?php

    return;
endif;
?>
<?= $this->Form->create(null, ['type' => 'post', 'autocomplete' => 'off']) ?>
<?= $this->Form->hidden('provider', ['value' => $form->provider]) ?>
<?php if ($form->provider === 'connector') : ?>
    <?= $this->Form->hidden('device', ['value' => $device]) ?>
    <p>Namestite BIMoblak Connector na računalnik z dostopom do projektov.
        V namestitvi izberite mapo na disku ali vnesite omrežno pot, na primer <code>\\SERVER\Projekti</code>.</p>
    <?php if ($installerAvailable) : ?>
        <p><?= $this->Html->link('Prenesi Connector za Windows (x64)', [
            'action' => 'storage', $company->id, '?' => ['provider' => 'connector', 'download' => 'windows'],
        ]) ?></p>
    <?php endif; ?>
    <?php if (isset($connectorConfig)) : ?>
        <p>V namestitveni program kopirajte naslov HTTPS in ključ. Ključ je prikazan samo enkrat.
            Po zagonu Connectorja v 30 minutah potrdite povezavo na tej strani.</p>
        <label>Naslov portala HTTPS
            <input readonly value="<?= h($connectorConfig['server']) ?>">
        </label>
        <label>Ključ naprave
            <input readonly value="<?= h($connectorConfig['key']) ?>">
        </label>
        <details>
            <summary>Ročna nastavitev s connector.json</summary>
            <p>Shranite zunaj skupne mape in prilagodite pot <code>root</code>.</p>
            <pre><?= h(json_encode($connectorConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
        </details>
    <?php elseif (!$newDevice) : ?>
        <p>Povezana naprava <code><?= h(substr($device, 0, 12)) ?></code>.
            Nova konfiguracija pomeni spremembo lokacije projektov.</p>
    <?php endif; ?>
    <?= $this->Form->button('Ustvari novo konfiguracijo', [
        'name' => 'generate', 'value' => '1', 'formnovalidate' => true,
    ]) ?>
    <p>Mapa <code>/Projekti</code> predstavlja izbrano lokalno mapo.
        Za podmapo vnesite na primer <code>/Projekti/Biro</code>.</p>
<?php endif; ?>
<?php foreach (['url', 'tenant', 'account'] as $field) : ?>
    <?php if (isset($labels[$field])) : ?>
        <?= $this->Form->control($field, [
            'type' => 'text', 'label' => $labels[$field], 'value' => $form->$field, 'required' => true,
            'maxlength' => $field === 'url' ? 500 : 255, 'placeholder' => $field === 'url' ? $examples[0] : '',
        ]) ?>
    <?php endif; ?>
    <?php if ($field === 'url' && $form->provider === 's3') : ?>
        <?php [$region, $bucket, $style] = array_pad(explode('/', $form->tenant), 3, ''); ?>
        <p>Vnesite naslov HTTPS brez imena vedra in poti. Uporabite podatke za podpisovanje AWS Signature V4.</p>
        <?= $this->Form->control('region', [
            'type' => 'text', 'label' => 'Regija', 'value' => $region, 'required' => true,
            'maxlength' => 63, 'placeholder' => 'eu-central-1',
        ]) ?>
        <?= $this->Form->control('bucket', [
            'type' => 'text', 'label' => 'Ime vedra (bucket)', 'value' => $bucket, 'required' => true,
            'maxlength' => 63, 'placeholder' => 'bimoblak',
        ]) ?>
        <?= $this->Form->control('virtual', [
            'type' => 'checkbox', 'label' => 'Ime vedra v poddomeni namesto v poti (virtual-hosted style)',
            'checked' => $style === 'virtual',
        ]) ?>
    <?php endif; ?>
<?php endforeach; ?>
<?php if ($form->provider === 'googledrive') : ?>
    <p>Uporabite namenski Googlov račun. Portal potrebuje dostop do vseh datotek tega računa,
        tudi do obstoječih projektov.</p>
    <?= $this->Form->control('drive', [
        'type' => 'text', 'label' => 'ID diska v skupni rabi', 'value' => $drive, 'maxlength' => 240,
        'placeholder' => 'Prazno za Moj disk',
    ]) ?>
    <p>Za disk v skupni rabi odprite njegovo vrhnjo mapo in prepišite ID za <code>/folders/</code>.
        Pot do mape podjetja se začne na izbranem disku.</p>
    <?php if ($googlePending) : ?>
        <?= $this->Form->hidden('pending', ['value' => $googlePending]) ?>
        <p>Račun Google Drive je povezan. Nastavitve še niso shranjene.</p>
    <?php endif; ?>
    <?php if ($googleConnected) : ?>
        <?= $this->Form->control('reconnect', ['type' => 'checkbox', 'label' => 'Ponovno poveži račun Google Drive']) ?>
    <?php endif; ?>
<?php endif; ?>
<?php if (isset($labels['password'])) : ?>
    <?= $this->Form->control('password', [
        'type' => 'password', 'label' => $labels['password'], 'value' => '', 'required' => !$active,
        'autocomplete' => 'new-password',
        'placeholder' => $active ? 'Prazno ohrani shranjeno geslo' : '',
    ]) ?>
<?php endif; ?>
<?= $this->Form->control('root', [
    'type' => 'text', 'label' => 'Mapa podjetja', 'required' => true, 'maxlength' => 500,
    'value' => $form->root ?: ($form->provider === 'connector' ? '/Projekti' : ''),
    'placeholder' => $examples[1],
]) ?>
<p>Mapa mora že obstajati. Podjetja ne smejo uporabljati skupnih ali gnezdenih map.</p>
<?php if ($form->provider === 's3') : ?>
    <p>Vnesite pot znotraj vedra. Za prazno mapo ustvarite prazen objekt s končno poševnico,
        npr. <code>Projekti/</code>.
        Portal preveri branje. Pred prvo uporabo naj skrbnik strežnika z ukazom <code>cde check_storage</code>
        preveri še pogojno zapisovanje in brisanje.</p>
<?php endif; ?>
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
<?= $this->Form->button(match (true) {
    $form->provider === 'googledrive' && !$googleConnected => 'Poveži Google Drive',
    $form->provider === 'dropbox' && !$active && !$connect && !$connected => 'Nadaljuj',
    default => 'Preveri povezavo in shrani',
}) ?>
<?= $this->Form->end() ?>
</article>
