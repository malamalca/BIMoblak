<?php
declare(strict_types=1);

use App\Lib\CdeRole;

/** @var \App\View\AppView $this */
$id = $project->id;
$roles = CdeRole::labels();
$modes = [
    'preview' => __('Dry run only. No NAS changes.'),
    'disabled' => __('Managed access is off.'),
    'applied' => __('Managed groups and folder permissions synchronized.'),
    'error' => __('Synchronization failed. Check the NAS task log.'),
];
$checks = [
    'verified' => __('Verified by DSM'),
    'missing' => __('Username not found in DSM'),
    'blocked' => __('Disabled or restricted DSM account'),
    'changed' => __('DSM identity changed. Check and relink.'),
    'error' => __('DSM verification failed'),
];
?>
<section class="permissions">
    <div class="tools">
        <h1><?= h(__('Team and permissions')) ?></h1>
        <?= $this->Html->link(__('Back to documents'), [
            'controller' => 'Documents', 'action' => 'index', $id, '?' => ['stage' => $stage],
        ]) ?>
    </div>
    <div class="tools">
        <?= $this->Html->link(__('Manage project members'), [
            'controller' => 'Projects', 'action' => 'view', $id, '?' => ['tab' => 'users'],
        ]) ?>
    </div>
    <div class="message">
        <strong><?= h(__('SMB permission preview')) ?></strong> · <code><?= h($path) ?></code>
        <p><?= h($space->smb_sync
            ? __('Automatic SMB updates enabled. Saved changes go to the NAS on its next scheduled run.')
            : __('Automatic SMB updates are off.')) ?></p>
        <p>
            <?= h(__(
                'Only listed WIP folders get read/write access. Parent folders allow navigation only. No ' .
                'Shared, Published or Archive access is planned.',
            )) ?>
        </p>
        <p role="status"><?= h(!$configured ? __('Configure the DSM task to verify accounts.')
            : ($fresh ? $modes[$report['mode']] : __('Waiting for a current DSM report.'))) ?>
            <?php if ($report) : ?>
                · <?= h(date('d.m.Y H:i', $report['time'])) ?>
            <?php endif; ?>
        </p>
        <?php if ($project->active && ($ready || $space->smb_sync)) : ?>
            <?= $this->Form->create(null, ['url' => ['action' => 'permissions', $id]]) ?>
            <?= $this->Form->hidden('version', ['value' => $plan['version']]) ?>
            <?= $this->Form->hidden('sync', ['value' => $space->smb_sync ? '0' : '1']) ?>
            <?= $this->Form->button($space->smb_sync
                ? __('Disable sync and withdraw managed access')
                : __('Enable automatic SMB updates')) ?>
            <?= $this->Form->end() ?>
        <?php endif; ?>
    </div>
    <p>
        <?= h(__(
            'Link an existing personal DSM username once for all projects. Check it in DSM before saving. ' .
            'Include it in each project separately.',
        )) ?>
    </p>
    <details class="directory">
        <summary><?= h(__('Choose usernames from a DSM export')) ?></summary>
        <p>
            <?= h(__(
                'Select a UTF-8 CSV with usernames in the first column and a header row. The file stays in ' .
                'your browser.',
            )) ?>
        </p>
        <input type="file" id="dsm-export" accept=".csv,text/csv" aria-label="DSM CSV">
        <span role="status" data-loaded="<?= h(__('Usernames available')) ?>"
            data-invalid="<?= h(__('Check the CSV format and file size (maximum 5 MB).')) ?>"></span>
        <datalist id="dsm-users"></datalist>
    </details>
    <?php foreach ($rows as $userId => $row) :
        $user = $row['user'];
        $account = $row['account'];
        $url = ['action' => 'permissions', $id, $userId];
        $role = $row['role'];
        ?>
        <section class="participant" id="user-<?= h($userId) ?>">
            <div class="identity">
                <strong><?= h($user->name) ?></strong>
                <span><?= h($user->email) ?></span>
                <span>
                    <?= h($role ? trim($roles[$role->value] . ' ' . $row['discipline']) : __('No CDE role.')) ?>
                </span>
                <?php if ($account) : ?>
                    <span>
                        <?= h($fresh
                            ? $checks[$report['accounts'][$account->id]] : __('Verification pending')) ?>
                    </span>
                <?php endif; ?>
            </div>
            <?php if (!$project->active) : ?>
                <p><?= h($account->username ?? '—') ?></p>
            <?php else : ?>
                <?= $this->Form->create(null, ['url' => $url, 'class' => 'account-link', 'autocomplete' => 'off']) ?>
                <?= $this->Form->hidden('account_id', ['value' => $account->id ?? '']) ?>
                <label>
                    <?= h(__('Synology username')) ?>
                    <?php if ($account) : ?>
                        <strong><?= h($account->username) ?></strong>
                    <?php else : ?>
                        <?= $this->Form->text('username', [
                            'required' => true, 'maxlength' => 64, 'list' => 'dsm-users', 'id' => 'nas-' . $userId,
                        ]) ?>
                    <?php endif; ?>
                </label>
                <?php if (!$row['reason'] || $row['enabled']) : ?>
                    <label><?= $this->Form->checkbox('enabled', [
                        'checked' => $row['enabled'], 'id' => 'plan-' . $userId,
                    ]) ?><?= h(__('Include in this SMB plan')) ?></label>
                <?php endif; ?>
                <?= $this->Form->button($account ? __('Save changes') : __('Link account')) ?>
                <?= $this->Form->end() ?>
                <?php if ($row['grants']) : ?>
                    <div class="grants">
                        <?php foreach ($row['grants'] as $grant) : ?>
                            <div>
                                <code><?= h($grant['group']) ?></code>
                                <span><?= h(__('Read/write')) ?></span>
                                <div><?= h($grant['path']) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else : ?>
                    <p class="state"><?= h(__('No SMB access planned.')) ?>
                        <?= h($row['reason'] ?? ($account
                            ? __('Portal only') : __('No linked account.'))) ?>
                    </p>
                <?php endif; ?>
                <?php if ($account) : ?>
                    <details class="unlink">
                        <summary><?= h(__('Unlink account')) ?></summary>
                        <p>
                            <?= h(__(
                                'This removes the link and all SMB plans for this account across projects. The ' .
                                'DSM account stays unchanged.',
                            )) ?>
                        </p>
                        <?= $this->Form->create(null, ['url' => $url]) ?>
                        <?= $this->Form->hidden('account_id', ['value' => $account->id]) ?>
                        <?= $this->Form->hidden('unlink', ['value' => '1']) ?>
                        <?= $this->Form->button(__('Unlink from all projects')) ?>
                        <?= $this->Form->end() ?>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</section>
