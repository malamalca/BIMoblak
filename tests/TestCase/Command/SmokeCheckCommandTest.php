<?php
declare(strict_types=1);

namespace App\Test\TestCase\Command;

use App\Command\SmokeCheckCommand;
use App\Lib\Storage\StorageSettings;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Console\TestSuite\StubConsoleOutput;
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
        $this->exec('smoke_check --scope app');
        $this->assertExitSuccess();
        $this->assertOutputNotContains('systemd');
        $this->assertOutputContains('WARN');
        $this->assertOutputContains('0 FAIL');
        $this->assertOutputContains('Shramba podjetja ' . COMPANY_FIRST);
        $this->assertOutputNotContains('never-print-this');
        $this->assertOutputNotContains('private-folder');
        $this->assertSame($before, $db->execute('SELECT total_changes()')->fetch());
    }

    /**
     * Simulate the output of one systemctl show call on installations without systemd as well.
     */
    private function checkUnits(array $changes, int $exit): string
    {
        $command = $this->createPartialMock(SmokeCheckCommand::class, ['readSystemd']);
        $command->expects($this->once())->method('readSystemd')->willReturnCallback(function ($units) use ($changes) {
            $this->assertCount(10, $units);
            $blocks = [];
            foreach ($units as $unit) {
                $this->assertFileExists(CONFIG . 'systemd' . DS . $unit);
                $values = ['Id' => $unit, 'LoadState' => 'loaded', 'Result' => 'success'];
                if (str_ends_with($unit, '.timer')) {
                    $values += [
                        'UnitFileState' => 'enabled', 'ActiveState' => 'active', 'SubState' => 'waiting',
                        'Unit' => str_replace('.timer', '.service', $unit),
                    ];
                } else {
                    $values += [
                        'Type' => 'oneshot', 'ActiveState' => 'inactive', 'SubState' => 'dead',
                        'ExecMainStartTimestampMonotonic' => '120000',
                    ];
                }
                $lines = [];
                foreach (($changes[$unit] ?? []) + $values as $key => $value) {
                    $lines[] = "$key=$value";
                }
                $blocks[] = implode("\n", $lines);
            }

            return implode("\n\n", $blocks);
        });
        $out = new StubConsoleOutput();
        $args = new Arguments([], ['unit-prefix' => 'bimoblak', 'scope' => 'systemd'], []);
        $status = $command->execute($args, new ConsoleIo($out));
        $output = implode("\n", $out->messages());
        $this->assertSame($exit, $status, $output);
        $this->assertStringNotContainsString('Povezava z bazo', $output);

        return $output;
    }

    public function testSuccessfulAndRunningJobs(): void
    {
        $output = $this->checkUnits([
            'bimoblak-cde-scan.timer' => ['SubState' => 'running'],
            'bimoblak-cde-scan.service' => ['ActiveState' => 'activating', 'SubState' => 'start'],
        ], 0);
        $this->assertStringContainsString('bimoblak-cde-scan.service (v teku)', $output);
        $this->assertStringContainsString('bimoblak-cleanup.service (zadnji zagon uspešen)', $output);
        $this->assertStringContainsString('10 OK, 0 WARN, 0 FAIL', $output);
    }

    public function testStoppedTimerFailedServiceAndMissingUnit(): void
    {
        $output = $this->checkUnits([
            'bimoblak-cde-scan.timer' => ['ActiveState' => 'inactive'],
            'bimoblak-cde-notify.service' => ['ActiveState' => 'failed', 'Result' => 'exit-code'],
            'bimoblak-cde-verify.service' => ['LoadState' => 'not-found'],
            'bimoblak-cleanup.timer' => ['Unit' => 'other.service'],
        ], 1);
        $this->assertStringContainsString('bimoblak-cde-scan.timer Časovnik ne teče', $output);
        $this->assertStringContainsString('journalctl -u bimoblak-cde-notify.service', $output);
        $this->assertStringContainsString('6 OK, 0 WARN, 4 FAIL', $output);
    }

    public function testOptionalJobsAndFirstStart(): void
    {
        $output = $this->checkUnits([
            'bimoblak-cde-notify.timer' => ['UnitFileState' => 'disabled', 'ActiveState' => 'inactive'],
            'bimoblak-cleanup.service' => ['ExecMainStartTimestampMonotonic' => '0'],
        ], 0);
        $this->assertStringContainsString('8 OK, 2 WARN, 0 FAIL', $output);
    }

    public function testDefaultScopeIncludesApplicationAndSystemd(): void
    {
        $command = $this->createPartialMock(SmokeCheckCommand::class, ['readSystemd']);
        $command->expects($this->once())->method('readSystemd')->willReturn(null);
        $out = new StubConsoleOutput();
        $code = $command->run([], new ConsoleIo($out));
        $this->assertSame(0, $code);
        $output = implode("\n", $out->messages());
        $this->assertStringContainsString('Povezava z bazo', $output);
        $this->assertStringContainsString('Opravila niso preverjena', $output);
    }

    public function testPendingMigrationAndMissingColumn(): void
    {
        $db = ConnectionManager::get('test');
        $db->execute('SAVEPOINT smoke_test');
        try {
            $db->execute('DELETE FROM cake_migrations WHERE version = 20261231090000');
            $db->execute('ALTER TABLE cde_documents RENAME COLUMN source_type TO old_type');
            $this->exec('smoke_check --scope app');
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
        $this->exec('smoke_check --scope app');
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
            $this->exec('smoke_check --scope app');
            $this->assertExitError();
            $this->assertOutputContains('Shramba podjetja ' . COMPANY_FIRST);
        } finally {
            $db->execute('ROLLBACK TO smoke_test');
            $db->execute('RELEASE smoke_test');
        }
    }
}
