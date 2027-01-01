<?php
declare(strict_types=1);

use App\Lib\CdeRole;
use App\Lib\StageLayout;

/** @var \App\View\AppView $this */
$title = $userId ? 'Uredi pravice' : 'Dodaj sodelavca';
$this->assign('title', $title);
$back = ['action' => 'view', $project->id, '?' => ['tab' => 'users']];
$descriptions = [
    'administrator' => 'Upravlja datoteke vseh disciplin, objave in predaje.',
    'manager' => 'Ima enake pravice do dokumentacije kot skrbnik CDE.',
    'contributor' => 'Ureja delovne datoteke svoje discipline in oddaja revizije.',
    'reviewer' => 'Pregleduje dodeljene revizije in odloča o predajah, ki jih prejme.',
    'viewer' => 'Vidi samo dokumente, odobrene za gradnjo.',
];
$roles = [];
foreach (CdeRole::labels() as $key => $name) {
    $roles[$key] = '<span><strong>' . h($name) . '</strong><small>' . h($descriptions[$key]) . '</small></span>';
}
$stages = $project->space->stages ?? [];
$groups = ['Vključene v projekt' => [], 'Še niso vključene v projekt' => []];
foreach (array_keys(CdeRole::stages()) as $code) {
    $stage = $stages[$code] ?? null;
    if (!$stage) {
        $groups['Še niso vključene v projekt'][$code] = $code;
        continue;
    }
    $groups['Vključene v projekt'][] = [
        'value' => $code, 'text' => $code . (is_array($stage) && !StageLayout::active($stage) ? ' · samo branje' : ''),
        'data-disciplines' => implode(' ', is_array($stage) ? $stage['disciplines'] : CdeRole::disciplines()),
    ];
}
?>
<article class="member-editor">
    <?= $this->Html->link('← ' . $project->title . ' / Sodelavci in pravice', $back) ?>
    <h1><?= h($title) ?></h1>
    <?php if ($member->hasErrors()) : ?>
        <p class="danger" role="alert">Preverite izbiro sodelavca, vloge in dovoljenih faz.</p>
    <?php endif; ?>
    <?= $this->Form->create($member, ['type' => 'post', 'valueSources' => ['data', 'context']]) ?>
    <?php if ($userId) : ?>
        <div class="member-identity">
            <svg aria-hidden="true"><use href="#person"/></svg>
            <strong><?= h($member->user->name) ?></strong>
            <span><?= h($member->user->company->name) ?></span>
        </div>
    <?php else : ?>
        <fieldset class="member-source">
            <legend>Sodelavec</legend>
            <?php if ($people) : ?>
                <div class="source-options" role="group" aria-label="Vrsta sodelavca" hidden>
                    <button type="button" aria-controls="internal-member">Iz podjetja</button>
                    <button type="button" aria-controls="external-member">Zunanji sodelavec</button>
                </div>
                <div id="internal-member">
                    <?= $this->Form->control('user_id', [
                        'label' => 'Član podjetja', 'options' => $people,
                        'empty' => 'Izberi sodelavca …', 'required' => false, 'error' => false,
                    ]) ?>
                </div>
                <noscript>Namesto izbire s seznama lahko vnesete kodo. Koda ima prednost.</noscript>
            <?php else : ?>
                <p>V podjetju ni drugih članov za dodajanje. Dodate lahko zunanjega sodelavca.</p>
            <?php endif; ?>
            <div id="external-member">
                <?= $this->Form->control('external', [
                    'label' => 'Koda zunanjega sodelavca', 'maxlength' => 36, 'required' => !$people,
                    'aria-describedby' => 'external-help',
                ]) ?>
                <p id="external-help">Sodelavec naj vam pošlje kodo iz razdelka Moj račun v BIMoblaku.</p>
            </div>
            <?= $this->Form->error('user_id') ?>
        </fieldset>
    <?php endif; ?>
    <div class="member-rights">
        <fieldset class="member-roles">
            <legend>Vloga na projektu</legend>
            <?= $this->Form->radio('cde_role', $roles, ['required' => true, 'escape' => false]) ?>
            <?= $this->Form->error('cde_role') ?>
        </fieldset>
        <div>
            <div class="member-discipline">
                <?= $this->Form->control('cde_discipline', [
                    'label' => 'Disciplina projektanta', 'options' => array_combine($disciplines, $disciplines),
                    'empty' => 'Izberi disciplino …', 'required' => false,
                ]) ?>
                <noscript>Disciplina je obvezna samo za projektanta.</noscript>
            </div>
            <fieldset class="member-phases">
                <legend>Dovoljene faze</legend>
                <p>Izberite vsaj eno fazo. Dostop velja, ko je faza vključena v projekt.</p>
                <?= $this->Form->multiCheckbox('cde_stages', array_filter($groups)) ?>
                <?= $this->Form->error('cde_stages') ?>
                <p class="danger" role="status" hidden></p>
            </fieldset>
        </div>
    </div>
    <div class="actions">
        <?= $this->Form->button($userId ? 'Shrani pravice' : 'Dodaj sodelavca') ?>
        <?= $this->Html->link('Prekliči', $back) ?>
    </div>
    <?= $this->Form->end() ?>
</article>
