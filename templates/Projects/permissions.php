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
$query = ['stage' => $stage];
?>
<section class="permissions">
    <div class="settings-heading">
        <h1><?= h(__('NAS permissions')) ?></h1>
        <?= $this->Html->link(__('Back to documents'), [
            'controller' => 'Documents', 'action' => 'index', $id, '?' => $query,
        ]) ?>
    </div>
    <div class="settings-path">
        <svg aria-hidden="true"><use href="#folder"/></svg>
        <code><?= h($path) ?></code>
    </div>
    <section class="settings-card sync-panel">
        <div>
            <h2><?= h(__('Automatic SMB updates')) ?></h2>
            <span class="plan-state<?= $space->smb_sync ? ' active' : '' ?>">
                <?= h($space->smb_sync ? __('Sync on') : __('Sync off')) ?>
            </span>
            <?php if ($space->smb_sync) : ?>
                <p><?= h(__(
                    'Automatic SMB updates enabled. Saved changes go to the NAS on its next scheduled run.',
                )) ?></p>
            <?php endif; ?>
            <?php if ($project->active && ($ready || $space->smb_sync)) : ?>
                <?= $this->Form->create(null, ['url' => ['action' => 'permissions', $id, '?' => $query]]) ?>
                <?= $this->Form->hidden('version', ['value' => $plan['version']]) ?>
                <?= $this->Form->hidden('sync', ['value' => $space->smb_sync ? '0' : '1']) ?>
                <?= $this->Form->button($space->smb_sync
                    ? __('Disable sync and withdraw managed access')
                    : __('Enable automatic SMB updates'), ['class' => $space->smb_sync ? 'disconnect' : '']) ?>
                <?= $this->Form->end() ?>
            <?php endif; ?>
        </div>
        <div>
            <h2><?= h(__('DSM report')) ?></h2>
            <p role="status"<?= $fresh && $report['mode'] === 'error' ? ' class="problem"' : '' ?>>
                <?= h(!$configured ? __('Configure the DSM task to verify accounts.')
                    : ($fresh ? $modes[$report['mode']] : __('Waiting for a current DSM report.'))) ?>
            </p>
            <?php if (isset($report['time'])) : ?>
                <small><?= h(date('d.m.Y H:i', $report['time'])) ?></small>
            <?php endif; ?>
        </div>
    </section>
    <details class="access-help">
        <summary><?= h(__('How access works')) ?></summary>
        <p><?= h(__(
            'Link an existing personal DSM username once for all projects. Check it in DSM before saving. ' .
            'Include it in each project separately.',
        )) ?></p>
        <p><?= h(__(
            'Only listed WIP folders get read/write access. Parent folders allow navigation only. No ' .
            'Shared, Published or Archive access is planned.',
        )) ?></p>
    </details>
    <div class="settings-heading">
        <h2><?= h(__('DSM accounts')) ?> (<?= count($rows) ?>)</h2>
        <?= $this->Html->link(__('Manage project members'), [
            'controller' => 'Projects', 'action' => 'view', $id, '?' => ['tab' => 'users'],
        ]) ?>
    </div>
    <?php if ($project->active) : ?>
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
    <?php endif; ?>
    <?php if (count($rows) > 4) : ?>
        <div class="account-search" hidden>
            <input type="search" aria-label="<?= h(__('Search by name, email or username')) ?>"
                placeholder="<?= h(__('Search by name, email or username')) ?>">
            <p hidden role="status"><?= h(__('No matching accounts.')) ?></p>
        </div>
    <?php endif; ?>
    <div class="account-grid account-head" aria-hidden="true">
        <span><?= h(__('User')) ?></span>
        <span><?= h(__('DSM account')) ?></span>
        <span><?= h(__('SMB plan')) ?></span>
    </div>
    <?php foreach ($rows as $userId => $row) :
        $user = $row['user'];
        $account = $row['account'];
        $url = ['action' => 'permissions', $id, $userId, '?' => $query];
        $role = $row['role'];
        $check = $account && $fresh ? $report['accounts'][$account->id] ?? '' : '';
        ?>
        <details class="participant" id="user-<?= h($userId) ?>">
            <summary class="account-grid">
                <span class="identity">
                    <strong><?= h($user->name) ?></strong>
                    <small><?= h($user->email) ?></small>
                    <small>
                        <?= h($role ? trim($roles[$role->value] . ' ' . $row['discipline']) : __('No CDE role.')) ?>
                    </small>
                </span>
                <span>
                    <?php if ($account) : ?>
                        <strong><?= h($account->username) ?></strong>
                        <small class="<?= !$check ? '' : ($check === 'verified' ? 'verified' : 'problem') ?>">
                            <?= h($checks[$check] ?? __('Verification pending')) ?>
                        </small>
                    <?php else : ?>
                        <small><?= h(__('No linked account.')) ?></small>
                    <?php endif; ?>
                </span>
                <span>
                    <?php if ($row['grants']) : ?>
                        <span class="plan-state active"><?= h(__('Read/write')) ?></span>
                        <small><?= h(__('Planned WIP folders')) ?> (<?= count($row['grants']) ?>)</small>
                    <?php else : ?>
                        <span class="plan-state"><?= h(__('Portal only')) ?></span>
                        <?php if ($row['reason']) : ?>
                            <small><?= h($row['reason']) ?></small>
                        <?php endif; ?>
                    <?php endif; ?>
                </span>
                <svg aria-hidden="true"><use href="#arrow"/></svg>
            </summary>
            <div class="account-settings">
                <?php if ($project->active && (!$account || !$row['reason'] || $row['enabled'])) : ?>
                    <?= $this->Form->create(null, [
                        'url' => $url, 'class' => 'account-link', 'autocomplete' => 'off',
                    ]) ?>
                    <?= $this->Form->hidden('account_id', ['value' => $account->id ?? '']) ?>
                    <?php if (!$account) : ?>
                        <label>
                            <?= h(__('Synology username')) ?>
                            <?= $this->Form->text('username', [
                                'required' => true, 'maxlength' => 64, 'list' => 'dsm-users', 'id' => 'nas-' . $userId,
                            ]) ?>
                        </label>
                    <?php endif; ?>
                    <?php if (!$row['reason'] || $row['enabled']) : ?>
                        <label><?= $this->Form->checkbox('enabled', [
                            'checked' => $row['enabled'], 'id' => 'plan-' . $userId,
                        ]) ?><?= h(__('Include in this SMB plan')) ?></label>
                    <?php endif; ?>
                    <?= $this->Form->button($account ? __('Save changes') : __('Link account')) ?>
                    <?= $this->Form->end() ?>
                <?php endif; ?>
                <?php if ($row['grants']) : ?>
                    <div class="grants">
                        <strong><?= h(__('SMB permission preview')) ?> · <?= h(__('Read/write')) ?></strong>
                        <?php foreach ($row['grants'] as $grant) : ?>
                            <div>
                                <span><?= h($grant['path']) ?></span>
                                <code><?= h($grant['group']) ?></code>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else : ?>
                    <p><?= h(__('No SMB access planned.')) ?></p>
                <?php endif; ?>
                <?php if ($account && $project->active) : ?>
                    <details class="unlink">
                        <summary><?= h(__('Unlink account')) ?></summary>
                        <p><?= h(__(
                            'This removes the link and all SMB plans for this account across projects. ' .
                            'The DSM account stays unchanged.',
                        )) ?></p>
                        <?= $this->Form->create(null, ['url' => $url]) ?>
                        <?= $this->Form->hidden('account_id', ['value' => $account->id]) ?>
                        <?= $this->Form->hidden('unlink', ['value' => '1']) ?>
                        <?= $this->Form->button(__('Unlink from all projects'), ['class' => 'disconnect']) ?>
                        <?= $this->Form->end() ?>
                    </details>
                <?php endif; ?>
            </div>
        </details>
    <?php endforeach; ?>
</section>
