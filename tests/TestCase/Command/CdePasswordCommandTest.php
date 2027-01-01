<?php
declare(strict_types=1);

namespace App\Test\TestCase\Command;

use App\Command\CdePasswordCommand;
use App\Lib\Storage\StorageSettings;
use Authentication\PasswordHasher\DefaultPasswordHasher;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Console\TestSuite\StubConsoleInput;
use Cake\Console\TestSuite\StubConsoleOutput;
use Cake\TestSuite\TestCase;

class CdePasswordCommandTest extends TestCase
{
    use ConsoleIntegrationTestTrait;

    protected array $fixtures = ['app.Companies', 'app.Users'];

    private const string OTHER = '4dd53305-9715-4be4-b169-20defe113d2a';
    private const string PASSWORD = 'TestAdmin123';
    private const string SECRET = ' ČŽ<info>test</info>! ';

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        $hash = (new DefaultPasswordHasher())->hash(self::PASSWORD);
        $this->fetchTable('Users')->updateAll(['password' => $hash], ['id IN' => [USER_ADMIN, USER_COMMON]]);
        $this->store('synology');
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        $this->fetchTable('CompanyStorages')->deleteAll(['company_id IN' => [COMPANY_FIRST, self::OTHER]]);
        parent::tearDown();
    }

    private function store(string $provider, string $company = COMPANY_FIRST): void
    {
        $this->fetchTable('CompanyStorages')->store(
            $company,
            new StorageSettings($provider, 'https://storage.test', 'test-user', self::SECRET, 'tenant', '/test'),
        );
    }

    public function testCommandRequiresInteractiveTerminalAndUuid(): void
    {
        $this->exec('cde password --quiet ' . COMPANY_FIRST);
        $this->assertExitError();
        $this->assertErrorContains('interaktivnem terminalu');
        $this->assertOutputNotContains(self::SECRET);
        $this->exec('cde password invalid');
        $this->assertExitError();
        $this->assertErrorContains('UUID');
    }

    public function testCompanyAdministratorCanViewOnlyTheirStoragePassword(): void
    {
        $this->check(true);
        $this->store('nextcloud');
        $this->check(true);
        $this->check(false, password: 'wrong');
        $this->check(false, email: 'user@arhim.si');
        $this->store('synology', self::OTHER);
        $this->check(false, company: self::OTHER);
        $this->fetchTable('Users')->updateAll(['active' => false], ['id' => USER_ADMIN]);
        $this->check(false);
    }

    public function testSystemAdministratorAndUnavailablePasswords(): void
    {
        $this->fetchTable('Users')->updateAll(['company_id' => null, 'role' => 'system'], ['id' => USER_ADMIN]);
        $this->check(false, company: self::OTHER);
        $this->check(true);
        $this->fetchTable('CompanyStorages')->updateAll(['account' => 'changed'], ['company_id' => COMPANY_FIRST]);
        $this->check(false);
        $this->store('sharepoint');
        $this->check(false);
        $this->store('dropbox');
        $this->check(false);
    }

    private function check(
        bool $success,
        string $company = COMPANY_FIRST,
        string $email = 'admin@example.test',
        string $password = self::PASSWORD,
    ): void {
        $command = $this->createPartialMock(CdePasswordCommand::class, ['hasTerminal', 'readPassword']);
        $command->expects($this->once())->method('hasTerminal')->willReturn(true);
        $command->expects($this->once())->method('readPassword')->willReturn($password);
        $out = new StubConsoleOutput();
        $err = new StubConsoleOutput();
        $io = new ConsoleIo($out, $err, new StubConsoleInput([$email]));
        $status = $command->execute(new Arguments([$company], [], ['company_id']), $io);
        $this->assertSame($success ? 0 : 1, $status, implode(' ', $err->messages()));
        $this->assertSame($success, in_array(self::SECRET, $out->messages(), true));
        $messages = implode(' ', [...$out->messages(), ...$err->messages()]);
        $this->assertStringNotContainsString(self::PASSWORD, $messages);
        if (!$success) {
            $this->assertStringNotContainsString(self::SECRET, $messages);
        }
    }
}
