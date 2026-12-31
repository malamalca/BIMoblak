<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Lib\Storage\StorageSettings;
use App\Lib\StorageException;
use Cake\ORM\Table;
use Cake\Utility\Security;

/**
 * Storage settings by company. Passwords are encrypted with a key that also depends on the connection.
 */
class CompanyStoragesTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        $this->setPrimaryKey('company_id');
        $this->belongsTo('Companies');
    }

    /**
     * A password copied to another company or redirected to another server cannot be decrypted.
     */
    private static function key(string $companyId, StorageSettings $settings): string
    {
        $connection = [$companyId, $settings->provider, $settings->url, $settings->account, $settings->tenant];

        return hash_hmac('sha256', 'storage' . json_encode($connection, JSON_THROW_ON_ERROR), Security::getSalt());
    }

    /**
     * Prepare one row. The migration of earlier settings uses the same format.
     *
     * @return array<string, string>
     */
    public static function row(string $companyId, StorageSettings $settings): array
    {
        return [
            'company_id' => $companyId, 'provider' => $settings->provider, 'url' => $settings->url,
            'account' => $settings->account, 'tenant' => $settings->tenant, 'root' => $settings->root,
            'credential' => base64_encode(Security::encrypt($settings->password, self::key($companyId, $settings))),
            'server_key' => $settings->serverKey(),
        ];
    }

    /**
     * Open one row. An unreadable password is empty, so that the form can ask for it again.
     *
     * @param array<string, string> $row
     */
    public static function open(string $companyId, array $row): StorageSettings
    {
        $settings = new StorageSettings(
            $row['provider'],
            $row['url'],
            $row['account'],
            '',
            $row['tenant'],
            $row['root'],
        );
        $credential = (string)base64_decode($row['credential'], true);

        return $settings->with((string)Security::decrypt($credential, self::key($companyId, $settings)));
    }

    /**
     * Read the settings of a company.
     */
    public function settings(string $companyId): ?StorageSettings
    {
        $row = $this->find()->where(['company_id' => $companyId])->disableHydration()->first();

        return $row ? self::open($companyId, $row) : null;
    }

    /**
     * Require saved settings before an operation.
     */
    public function required(string $companyId): StorageSettings
    {
        return $this->settings($companyId) ??
            throw new StorageException(__('Configure a storage folder for this company.'));
    }

    /**
     * Replace the settings of a company.
     */
    public function store(string $companyId, StorageSettings $settings): void
    {
        $row = $this->find()->where(['company_id' => $companyId])->first() ?? $this->newEmptyEntity();
        $row->patch(self::row($companyId, $settings));
        $this->saveOrFail($row);
    }

    /**
     * Read the folders of other companies on the same server.
     *
     * @return list<string>
     */
    public function otherRoots(string $companyId, StorageSettings $settings): array
    {
        return $this->find()->where(['server_key' => $settings->serverKey(), 'company_id !=' => $companyId])
            ->all()->extract('root')->toList();
    }
}
