<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
/** @var array<string, string> $site */
$this->assign('title', 'Namestitev CDE na svoj strežnik');
$this->assign('description', 'Kako na svoj strežnik namestite BIMoblak, odprtokodno skupno podatkovno okolje (CDE) za '
    . 'BIM projekte.');
$docs = $site['source'] . '/blob/main/';
?>
<section class="page lead">
    <h1>BIMoblak na vašem strežniku</h1>
    <p>Aplikacija teče na običajnem strežniku PHP. Koda je odprta in jo smete uporabljati brezplačno.</p>
</section>

<section class="group">
    <h2 class="pzr">Kaj potrebujete</h2>
    <dl>
        <div><dt>PHP 8.4 ali novejši</dt><dd>Z razširitvami za MySQL, OpenSSL, GD, intl in zip. Odvisnosti namesti
            Composer.</dd></div>
        <div><dt>MySQL ali MariaDB</dt><dd>Ločena baza <code>bimoblak</code> s svojim uporabnikom.</dd></div>
        <div><dt>Spletni strežnik s HTTPS</dt><dd>Javna mapa je <code>webroot</code>.</dd></div>
        <div><dt>Poppler</dt><dd>Za sličice in branje besedila iz datotek PDF.</dd></div>
    </dl>
</section>

<section class="group">
    <h2 class="pzi">Postopek</h2>
    <ol class="procedure">
        <li>
            <h3>Prenesite kodo</h3>
            <pre tabindex="0"><code>git clone <?= h($site['source']) ?>.git
cd BIMoblak
composer install</code></pre>
        </li>
        <li>
            <h3>Nastavite povezavo z bazo</h3>
            <p>Datoteko <code>config/app_local.example.php</code> kopirajte v <code>config/app_local.php</code>. Vanjo
                vpišite geslo baze, naslov aplikacije in naključno sol.</p>
        </li>
        <li>
            <h3>Pripravite tabele in ključe</h3>
            <pre tabindex="0"><code>php bin/cake.php migrations migrate
php bin/cake.php cache clear_all
php bin/cake.php oauth_keys</code></pre>
        </li>
        <li>
            <h3>Ustvarite skrbnika</h3>
            <pre tabindex="0"><code>php bin/cake.php admin skrbnik@example.com "Ime Priimek"</code></pre>
            <p>Ukaz enkrat izpiše začetno geslo. Po prijavi ga spremenite.</p>
        </li>
    </ol>
</section>

<section class="page">
    <h2>Podrobna navodila</h2>
    <ul class="links">
        <li><a href="<?= h($docs) ?>README.md">Namestitev, nadgradnja in nastavitve</a></li>
        <li><a href="<?= h($docs) ?>docs/Ubuntu.md">Celoten postopek za Ubuntu Server</a></li>
        <li><a href="<?= h($docs) ?>docs/CDE.md">Povezava shrambe in delo s projekti (v angleščini)</a></li>
    </ul>
</section>
