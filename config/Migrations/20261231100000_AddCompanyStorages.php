<?php
declare(strict_types=1);

use App\Lib\Storage\StorageSettings;
use App\Model\Table\CompanyStoragesTable;
use Cake\Core\Configure;
use Migrations\BaseMigration;
use function Cake\Core\env;

class AddCompanyStorages extends BaseMigration
{
    /**
     * Every company gets its own storage server.
     */
    public function up(): void
    {
        $this->table('company_storages', ['id' => false, 'primary_key' => ['company_id']])
            ->addColumn('company_id', 'uuid')
            ->addColumn('provider', 'string', ['limit' => 24])
            ->addColumn('url', 'string', ['limit' => 500])
            ->addColumn('account', 'string', ['limit' => 255])
            ->addColumn('tenant', 'string', ['limit' => 255])
            ->addColumn('root', 'string', ['limit' => 500])
            ->addColumn('credential', 'text')
            ->addColumn('server_key', 'string', ['limit' => 64])
            ->addIndex(['server_key'])
            ->create();
        $this->import();
    }

    /**
     * The earlier settings stay in the configuration file, so nothing is copied back.
     */
    public function down(): void
    {
        $this->table('company_storages')->drop()->save();
    }

    /**
     * Copy the shared settings from the configuration, so that linked projects keep working.
     */
    private function import(): void
    {
        $value = static fn(string $name): string => (string)(
            Configure::read('Cde.' . $name) ?? env('CDE_' . strtoupper($name)) ?? ''
        );
        $companies = array_column($this->fetchAll('SELECT id FROM companies'), 'id');
        foreach ((array)Configure::read('Cde.roots') as $id => $root) {
            if (!in_array($id, $companies, true) || $value('url') === '') {
                continue;
            }
            if (is_array($root)) {
                // The earlier format kept the template for year folders in its own key.
                $root = rtrim((string)($root['path'] ?? ''), '/') .
                    (isset($root['template']) ? '/' . $root['template'] : '');
            }
            $provider = $value('provider') ?: 'synology';
            $settings = new StorageSettings(
                $provider,
                $value('url'),
                $value('account'),
                $value('password'),
                $provider === 'sharepoint' ? $value('tenant') : '',
                (string)$root,
            );
            $this->table('company_storages')->insert([CompanyStoragesTable::row($id, $settings)])->saveData();
        }
    }
}
