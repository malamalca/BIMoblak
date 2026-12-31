<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Lib\Storage\StorageProvider;
use App\Lib\StorageException;
use App\Model\Entity\User;
use Cake\Database\Driver\Sqlite;
use Cake\Database\Exception\DatabaseException;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Table;
use PDOException;

class SynologyAccountsTable extends Table
{
    use LocatorAwareTrait;

    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_synology_accounts');
        $this->hasMany('SmbAssignments', ['className' => 'SmbAssignments', 'foreignKey' => 'account_id']);
    }

    /**
     * Only return links for the configured NAS and the current company's project participants.
     */
    public function forProject(string $companyId, string $projectId, array $userIds): array
    {
        if (!$userIds || !StorageProvider::supportsSmb($companyId)) {
            return [];
        }

        return $this->find()->where([
            'server_key' => StorageProvider::settings($companyId)->serverKey(),
            'company_id' => $companyId, 'user_id IN' => $userIds,
        ])->contain(['SmbAssignments' => fn($query) => $query->where(['project_id' => $projectId])])
            ->all()->indexBy('user_id')->toArray();
    }

    /**
     * A local DSM username is an identifier, never a path, domain login or service credential.
     */
    private function usernameKey(string $username, string $serverKey): string
    {
        $name = mb_strtolower($username);
        // Several companies can use one server, each with its own service account.
        $accounts = $this->fetchTable('CompanyStorages')->find()->where(['server_key' => $serverKey])
            ->all()->extract('account')->map(static fn(string $account): string => mb_strtolower($account))->toList();
        if (
            !preg_match('/^[\p{L}\p{N}_][\p{L}\p{M}\p{N}_.@ -]*$/uD', $username) ||
            strlen($username) > 64 || str_ends_with($username, '.') ||
            in_array($name, ['admin', 'guest', 'root', ...$accounts], true)
        ) {
            throw new StorageException(__('Enter a personal Synology username.'));
        }

        return hash('sha256', $name);
    }

    /**
     * Links are immutable. Unlinking also clears all project choices for that identity.
     * Each project opt-in is tied to the current membership (null for company administrators).
     */
    public function saveChoice(User $user, string $projectId, ?string $membershipId, array $data): void
    {
        // Distinct DSM servers may have unrelated users with identical names.
        $server = StorageProvider::settings($user->company_id)->serverKey();
        $conditions = ['company_id' => $user->company_id, 'user_id' => $user->id, 'server_key' => $server];
        try {
            $connection = $this->getConnection();
            $connection->transactional(function () use ($conditions, $projectId, $membershipId, $data): void {
                $query = $this->find()->where($conditions);
                if (!$this->getConnection()->getDriver() instanceof Sqlite) {
                    $query->epilog('FOR UPDATE');
                }
                $account = $query->first();
                if (($account->id ?? '') !== ($data['account_id'] ?? '')) {
                    throw new StorageException(__('Project settings changed. Reload and try again.'));
                }
                if (($data['unlink'] ?? '') === '1') {
                    if ($account) {
                        $this->deleteOrFail($account);
                    }

                    return;
                }
                if (!$account) {
                    $name = is_string($data['username'] ?? null) ? trim($data['username']) : '';
                    $usernameKey = $this->usernameKey($name, $conditions['server_key']);
                    $fields = $conditions + ['username' => $name, 'username_key' => $usernameKey];
                    $key = ['server_key' => $fields['server_key'], 'username_key' => $fields['username_key']];
                    if ($this->exists($key)) {
                        throw new StorageException(__('This Synology username is already linked.'));
                    }
                    $account = $this->saveOrFail($this->newEntity($fields));
                }
                $assignments = $this->getAssociation('SmbAssignments')->getTarget();
                $key = ['account_id' => $account->id, 'project_id' => $projectId];
                $assignments->deleteAll($key);
                if (($data['enabled'] ?? '') === '1') {
                    $assignments->saveOrFail($assignments->newEntity($key + ['membership_id' => $membershipId]));
                }
            });
        } catch (DatabaseException | PDOException $e) {
            throw new StorageException(__('Could not save this link. Reload and try again.'), 0, $e);
        }
    }
}
