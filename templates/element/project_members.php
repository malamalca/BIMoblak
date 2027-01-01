<?php
declare(strict_types=1);

use App\Lib\CdeRole;

/** @var \App\View\AppView $this */
$roles = CdeRole::labels();
$stages = $project->space->stages ?? [];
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
                    <?php if ($manage) : ?><th scope="col">Upravljanje</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($members as $member) : ?>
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
                                <?php foreach ((array)$member->cde_stages as $code) : ?>
                                    <?php
                                    $stage = $stages[$code] ?? null;
                                    $note = match (true) {
                                        !$stage => 'ni vključena',
                                        is_array($stage) && $member->cde_role === CdeRole::Contributor->value &&
                                            !in_array($member->cde_discipline, $stage['disciplines'], true)
                                            => 'brez discipline ' . $member->cde_discipline,
                                        default => '',
                                    };
                                    ?>
                                    <span class="tag<?= $note ? ' unavailable' : '' ?>">
                                        <?= h($code . ($note ? ' · ' . $note : '')) ?>
                                    </span>
                                <?php endforeach; ?>
                                <?= empty($member->cde_stages) ? '—' : '' ?>
                            </div>
                        </td>
                        <?php if ($manage) : ?>
                            <td>
                                <div class="actions">
                                    <?= $this->Html->link('Uredi pravice', [
                                        'action' => 'user', $project->id, $member->user_id,
                                    ], ['aria-label' => 'Uredi pravice za ' . $member->user->name]) ?>
                                    <?= $this->Form->postLink(
                                        'Odstrani',
                                        ['action' => 'revoke', $project->id, $member->user_id],
                                        [
                                            'confirm' => 'Odstranim dostop do projekta za ' . $member->user->name . '?',
                                            'aria-label' => 'Odstrani dostop za ' . $member->user->name,
                                            'class' => 'danger',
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
