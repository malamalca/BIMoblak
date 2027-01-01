<?php
declare(strict_types=1);

use App\Lib\CdeRole;

/** @var \App\View\AppView $this */
$roles = CdeRole::labels();
$stages = $project->space->stages ?? [];
$stageNote = static function ($member, string $code) use ($stages): string {
    $stage = $stages[$code] ?? null;
    if (!$stage) {
        return 'Nevključene faze';
    }
    if ($member->cde_role === CdeRole::Contributor->value) {
        $disciplines = is_array($stage) ? $stage['disciplines'] : CdeRole::disciplines();
        if (!in_array($member->cde_discipline, $disciplines, true)) {
            return 'Brez discipline ' . $member->cde_discipline;
        }
    }

    return '';
};
?>
<section class="project-members">
    <?php if ($manage) : ?>
        <div class="row">
            <h2>Sodelavci (<?= count($members) ?>)</h2>
            <?= $this->Html->link('+ Dodaj sodelavca', ['action' => 'user', $project->id], [
                'class' => 'btn', 'role' => 'button',
            ]) ?>
        </div>
        <p>Skrbniki podjetja imajo dostop do vseh faz. Drugim sodelavcem določite vlogo in faze projekta.</p>
    <?php endif; ?>
    <?php if ($members->isEmpty()) : ?>
        <p>Za ta projekt še ni dodanih sodelavcev.</p>
    <?php else : ?>
        <table>
            <thead>
                <tr>
                    <th scope="col">Sodelavec</th>
                    <th scope="col">Vloga</th>
                    <th scope="col">Disciplina</th>
                    <th scope="col">Dovoljene faze</th>
                    <?php if ($manage) : ?>
                        <th scope="col">Upravljanje</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($members as $member) : ?>
                    <?php
                    $phases = [];
                    foreach ((array)$member->cde_stages as $code) {
                        $phases[$stageNote($member, $code)][] = $code;
                    }
                    $removeLabel = 'Odstrani dostop za ' . $member->user->name;
                    ?>
                    <tr>
                        <th scope="row">
                            <strong><?= h($member->user->name) ?></strong>
                            <?php if (!$member->user->active || !$member->user->company->active) : ?>
                                <span class="danger">Neaktiven</span>
                            <?php endif; ?>
                            <small><?= h($member->user->company->name) ?></small>
                        </th>
                        <td data-label="Vloga"><?= h($roles[$member->cde_role ?? ''] ?? 'Brez dostopa') ?></td>
                        <td data-label="Disciplina"><?= h($member->cde_discipline ?: '—') ?></td>
                        <td data-label="Dovoljene faze">
                            <div class="member-stages">
                                <?php foreach ($phases[''] ?? [] as $code) : ?>
                                    <span class="tag"><?= h($code) ?></span>
                                <?php endforeach; ?>
                                <?php foreach (array_diff_key($phases, ['' => true]) as $note => $codes) : ?>
                                    <small class="unavailable"><?= h($note . ' · ' . implode(', ', $codes)) ?></small>
                                <?php endforeach; ?>
                                <?= empty($member->cde_stages) ? '—' : '' ?>
                            </div>
                        </td>
                        <?php if ($manage) : ?>
                            <td>
                                <div class="actions row-actions">
                                    <?= $this->rowAction('edit', 'Uredi pravice za ' . $member->user->name, [
                                        'action' => 'user', $project->id, $member->user_id,
                                    ]) ?>
                                    <?= $this->Form->postLink(
                                        '<svg aria-hidden="true"><use href="#remove"/></svg>',
                                        ['action' => 'revoke', $project->id, $member->user_id],
                                        [
                                            'confirm' => 'Odstranim dostop do projekta za ' . $member->user->name . '?',
                                            'aria-label' => $removeLabel, 'title' => $removeLabel,
                                            'escapeTitle' => false, 'class' => 'row-action danger',
                                        ],
                                    ) ?>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
