<?php
declare(strict_types=1);

namespace App\Test\TestCase\Command;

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
        Configure::write('Cde', [
            'url' => 'https://nas.test', 'account' => 'test-user', 'password' => 'never-print-this',
            'roots' => [COMPANY_FIRST => '/private-folder/_p{{year}}'],
        ]);
    }

    public function testWarningsAndNoWrites(): void
    {
        $db = ConnectionManager::get('test');
        $before = $db->execute('SELECT total_changes()')->fetch();
        $this->exec('smoke_check');
        $this->assertExitSuccess();
        $this->assertOutputContains('WARN');
        $this->assertOutputContains('0 FAIL');
        $this->assertOutputContains('Cde.roots.' . COMPANY_FIRST);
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

    public function testUnlinkedCompanyWarnsAboutWrongUuid(): void
    {
        Configure::write('Cde.roots', ['33333333-aaaa-4444-8111-aaaaaaaaaaaa' => '/Folder']);
        $this->exec('smoke_check');
        $this->assertExitSuccess();
        $this->assertOutputContains('Ni aktivnega podjetja s tem UUID');
        $this->assertOutputContains('Cde.roots.' . COMPANY_FIRST);
    }

    public function testLinkedCompanyMissingRoot(): void
    {
        Configure::write('Cde.roots', []);
        $db = ConnectionManager::get('test');
        $db->execute('SAVEPOINT smoke_test');
        try {
            $db->execute(
                "INSERT INTO cde_spaces (project_id, folder, stages, location_key)
                 SELECT id, 'folder', '{}', 'test' FROM projects LIMIT 1",
            );
            $this->exec('smoke_check');
            $this->assertExitError();
            $this->assertOutputContains('Cde.roots.' . COMPANY_FIRST);
        } finally {
            $db->execute('ROLLBACK TO smoke_test');
            $db->execute('RELEASE smoke_test');
        }
    }
}
