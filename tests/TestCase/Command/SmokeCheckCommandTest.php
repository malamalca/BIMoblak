<?php
declare(strict_types=1);

namespace App\Test\TestCase\Command;

use App\Lib\Storage\StorageSettings;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\TestSuite\TestCase;

class SmokeCheckCommandTest extends TestCase
{
    use ConsoleIntegrationTestTrait;

    protected array $fixtures = ['app.Companies', 'app.Users', 'app.Projects'];

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        Configure::write('App.fullBaseUrl', 'https://portal.test');
        Configure::write('Cde', []);
        $settings = ['synology', 'https://nas.test', 'test-user', 'never-print-this', '', '/private-folder/_p{{year}}'];
        $this->fetchTable('CompanyStorages')->store(COMPANY_FIRST, new StorageSettings(...$settings));
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        $this->fetchTable('CompanyStorages')->deleteAll(['company_id' => COMPANY_FIRST]);
        parent::tearDown();
    }

    public function testWarningsAndNoWrites(): void
    {
        $db = ConnectionManager::get('test');
        $before = $db->execute('SELECT total_changes()')->fetch();
        $this->exec('smoke_check');
        $this->assertExitSuccess();
        $this->assertOutputContains('WARN');
        $this->assertOutputContains('0 FAIL');
        $this->assertOutputContains('Shramba podjetja ' . COMPANY_FIRST);
        $this->assertOutputNotContains('never-print-this');
        $this->assertOutputNotContains('private-folder');
        $this->assertSame($before, $db->execute('SELECT total_changes()')->fetch());
    }

    public function testPendingMigrationAndMissingColumn(): void
    {
        $db = ConnectionManager::get('test');
        $db->execute('SAVEPOINT smoke_test');
        try {
            $db->execute('DELETE FROM cake_migrations WHERE version = 20261231090000');
            $db->execute('ALTER TABLE cde_documents RENAME COLUMN source_type TO old_type');
            $this->exec('smoke_check');
            $this->assertExitError();
            $this->assertOutputContains('20261231090000');
            $this->assertOutputContains('source_type');
        } finally {
            $db->execute('ROLLBACK TO smoke_test');
            $db->execute('RELEASE smoke_test');
        }
    }

    public function testEarlierSettingsInTheConfigurationAreReported(): void
    {
        Configure::write('Cde.password', 'never-print-this');
        $this->exec('smoke_check');
        $this->assertExitSuccess();
        $this->assertOutputContains('Stare nastavitve Cde');
        $this->assertOutputNotContains('never-print-this');
    }

    public function testLinkedCompanyMissingRoot(): void
    {
        $this->fetchTable('CompanyStorages')->deleteAll(['company_id' => COMPANY_FIRST]);
        $db = ConnectionManager::get('test');
        $db->execute('SAVEPOINT smoke_test');
        try {
            $db->execute(
                "INSERT INTO cde_spaces (project_id, folder, stages, location_key)
                 SELECT id, 'folder', '{}', 'test' FROM projects LIMIT 1",
            );
            $this->exec('smoke_check');
            $this->assertExitError();
            $this->assertOutputContains('Shramba podjetja ' . COMPANY_FIRST);
        } finally {
            $db->execute('ROLLBACK TO smoke_test');
            $db->execute('RELEASE smoke_test');
        }
    }
}
