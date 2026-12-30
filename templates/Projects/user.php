<?php
use App\Lib\CdeRole;

$this->assign('title', 'Projektne pravice');
$codes = array_keys(CdeRole::stages());
?>
<article class="editor">
<?= $this->Html->link('← ' . $project->title, ['action' => 'view', $project->id]) ?>
<h1><?= h($userId ? $member->user->name : 'Dodaj sodelavca') ?></h1>
<?php if ($member->hasErrors()) : ?>
    <p class="danger" role="alert">Preverite izbiro sodelavca, vloge in dovoljenih faz.</p>
<?php endif; ?>
<?= $this->Form->create($member, ['type' => 'post']) ?>
<?php if (!$userId) : ?>
    <?= $this->Form->control('user_id', [
        'label' => 'Član podjetja',
        'options' => $people,
        'empty' => 'Izberi …',
        'required' => false,
    ]) ?>
    <?= $this->Form->control('external', ['label' => 'Ali koda zunanjega sodelavca', 'maxlength' => 36]) ?>
    <p>Sodelavec naj vam pošlje kodo iz svojega računa BIMoblak. Vnesena koda ima prednost pred izbiro na seznamu.</p>
<?php endif; ?>
<?= $this->Form->control('cde_role', [
    'label' => 'Vloga na projektu',
    'options' => CdeRole::labels(),
    'empty' => 'Izberi …',
    'required' => true,
]) ?>
<?= $this->Form->control('cde_discipline', [
    'label' => 'Disciplina projektanta',
    'options' => array_combine($disciplines, $disciplines),
    'empty' => '—',
]) ?>
<?= $this->Form->control('cde_stages', [
    'label' => 'Dovoljene faze',
    'options' => array_combine($codes, $codes),
    'multiple' => true, 'size' => count($codes),
    'required' => true,
]) ?>
<p>Za izbor več faz držite Ctrl ali ⌘. Dostop velja samo za vključene faze. Projektant potrebuje tudi disciplino.</p>
<?= $this->Form->button('Shrani pravice') ?>
<?= $this->Form->end() ?>
</article>
