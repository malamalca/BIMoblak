<?php
declare(strict_types=1);

/** @var \App\View\AppView $this */
/** @var array<string, string> $site */
$this->assign('title', 'Zasebnost');
$this->assign('description', 'Kateri piškotki in podatki so potrebni za javne strani in prijavo v BIMoblak.');
?>
<section class="page text">
    <h1>Zasebnost</h1>
    <p>Javne strani ne uporabljajo analitike in oglasov. Pisave, slike in slogi se naložijo z istega strežnika.</p>

    <h2>Piškotki</h2>
    <p>Uporabljamo samo piškotke, ki so nujni za varno delovanje in prijavo.</p>
    <dl>
        <div><dt><code>bimoblak_csrf</code></dt><dd>Varuje obrazce pred ponarejenimi zahtevami.</dd></div>
        <div><dt><code>BIMOBLAK</code></dt><dd>Ohranja prijavo v aplikacijo.</dd></div>
        <div><dt><code>bimoblak_remember</code></dt><dd>Ohranja prijavo 30 dni, če to izberete ob prijavi.</dd></div>
    </dl>

    <h2>Podatki uporabnikov</h2>
    <p>Aplikacija hrani ime, e-naslov in izvleček gesla. Dnevnik projekta vsebuje oddaje, odločitve, objave in prenose
        uporabnika. Datoteke projektov ostanejo v shrambi, ki jo poveže podjetje.</p>
    <p>Spletni strežnik lahko zaradi varnosti in odpravljanja napak zapiše naslov IP in čas zahteve.</p>

    <?php if ($site['operator'] || $site['email']) : ?>
        <h2>Upravljavec</h2>
        <p>
            <?= h($site['operator']) ?>
            <?php if ($site['email']) : ?>
                <a href="mailto:<?= h($site['email']) ?>"><?= h($site['email']) ?></a>
            <?php endif; ?>
        </p>
    <?php endif; ?>
</section>
