<?php
declare(strict_types=1);

use App\Lib\DocumentMetadata;
use App\Lib\LinkedDocuments;

$quants = $service->provider === LinkedDocuments::QUANTS;
?>
<section class="document-card">
    <?= $this->Html->link('← Register dokumentov', [
        'controller' => 'Documents', 'action' => 'index', $id, '?' => ['stage' => $stage, 'tab' => 'catalog'],
    ]) ?>
    <h1><?= h($service->provider) ?> · <?= h($stage) ?></h1>
    <?php foreach ($links as $link) : ?>
        <?php $doc = $documents[$link->id]; ?>
        <h2><?= $this->Html->link(DocumentMetadata::label(DocumentMetadata::current($doc)), [
            'controller' => 'Documents', 'action' => 'document', $id, $doc->id,
        ]) ?></h2>
        <p><?= h(explode('/', $doc->path)[0]) ?> · <?= (int)$doc->latest ?> izdaj ·
            <?= $link->active ? 'Zadnja osvežitev ' . h($link->synced) : 'Uvoz je ustavljen' ?></p>
        <?php if ($link->active && !$readOnly) : ?>
            <?= $this->Form->postLink('Osveži izdaje', ['action' => 'manage', $id, $stage], [
                'data' => ['link' => $link->id, 'operation' => 'refresh'],
            ]) ?> ·
            <?= $this->Form->postLink('Ustavi uvoz', ['action' => 'manage', $id, $stage], [
                'data' => ['link' => $link->id, 'operation' => 'pause'],
                'confirm' => 'Ustavim uvoz novih izdaj? Obstoječe izdaje bodo ostale vidne.',
            ]) ?>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$service->url()) : ?>
        <p class="message error">Na strežniku BIMoblak nastavite <?= h(strtoupper($service->provider)) ?>_URL.</p>
    <?php elseif (!$readOnly) : ?>
        <h2><?= $quants ? 'Poveži glavno poglavje' : 'Poveži seznam konstrukcij' ?></h2>
        <p>
            <?php if ($quants) : ?>
                V projektu BIMquants izberite BIMoblak in ustvarite ključ za glavno poglavje.
                Vsako poglavje povežite posebej in zanj izberite stroko ter oznako dokumenta.
            <?php else : ?>
                V BIMcomposites odprite projekt, izberite Orodja → BIMoblak in ustvarite ključ za to fazo.
            <?php endif; ?>
            Vse dosedanje in prihodnje izdaje bodo vidne kot revizije enega dokumenta.
            Za zamenjavo ključa ali nadaljevanje uvoza izberite isto disciplino in vnesite veljaven ključ.</p>
        <?= $this->Form->create(null) ?>
        <?= $this->Form->control('discipline', [
            'label' => $quants ? 'Stroka poglavja' : 'Disciplina',
            'options' => array_combine($disciplines, $disciplines),
            'empty' => $quants ? 'Izberite stroko' : false, 'required' => true,
        ]) ?>
        <?= $this->Form->control('number', [
            'label' => 'Oznaka novega dokumenta', 'required' => true, 'maxlength' => 100,
            'default' => $quants ? '' : 'A-10',
        ]) ?>
        <?php if ($quants) : ?>
            <?= $this->Form->control('with_prices', [
                'type' => 'checkbox', 'label' => 'Predračun s cenami za vse bralce dokumenta (ločen ključ)',
            ]) ?>
        <?php endif; ?>
        <?= $this->Form->control('token', [
            'type' => 'password', 'label' => 'Ključ ' . $service->provider, 'required' => true, 'autocomplete' => 'off',
        ]) ?>
        <?= $this->Form->button('Poveži in osveži') ?>
        <?= $this->Form->end() ?>
    <?php endif; ?>
</section>
