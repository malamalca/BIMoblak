<?php
declare(strict_types=1);

namespace App\Test\TestCase\Command;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Mailer\Mailer;
use Cake\Mailer\TransportFactory;
use Cake\TestSuite\EmailTrait;
use Cake\TestSuite\TestCase;
use Cake\TestSuite\TestEmailTransport;
use Cake\Utility\Hash;

class SendTestEmailCommandTest extends TestCase
{
    use ConsoleIntegrationTestTrait;
    use EmailTrait;

    private array $profile;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->profile = Mailer::getConfig('default');
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        Mailer::drop('default');
        Mailer::setConfig('default', $this->profile);
        parent::tearDown();
    }

    public function testLocalSenderReplacesBaseProfile(): void
    {
        $config = require CONFIG . 'app.php';
        $sender = ['info@example.test' => 'BIMoblak'];
        $email = Hash::merge($config['Email'], ['default' => ['from' => $sender]]);
        Mailer::drop('default');
        Mailer::setConfig('default', $email['default']);
        $this->exec('send test email user@example.test');
        $this->assertExitSuccess();
        $this->assertOutputContains('user@example.test');
        $this->assertMailCount(1);
        $this->assertMailSentTo('user@example.test');
        $this->assertSame($sender, TestEmailTransport::getMessages()[0]->getFrom());
        $this->assertSame(['info@example.test'], array_keys(TestEmailTransport::getMessages()[0]->getReturnPath()));
        $this->assertMailSubjectContains('Testno sporočilo');
        $this->assertMailContainsText('preizkus pošiljanja');
    }

    public function testInvalidRecipient(): void
    {
        $this->exec('send test email invalid');
        $this->assertExitError();
        $this->assertErrorContains('e-naslov prejemnika');
        $this->assertNoMailSent();
    }

    public function testUnconfiguredSender(): void
    {
        Mailer::drop('default');
        Mailer::setConfig('default', ['transport' => 'default', 'from' => 'noreply@example.invalid']);
        $this->exec('send test email user@example.test');
        $this->assertExitError();
        $this->assertErrorContains('Email.default.from');
        $this->assertNoMailSent();
    }

    public function testMultipleSenders(): void
    {
        Mailer::drop('default');
        Mailer::setConfig('default', [
            'transport' => 'default', 'from' => ['first@example.test' => 'One', 'second@example.test' => 'Two'],
        ]);
        $this->exec('send test email user@example.test');
        $this->assertExitError();
        $this->assertErrorContains('Email.default.from vsebuje več naslovov');
        $this->assertNoMailSent();
    }

    public function testMissingTransport(): void
    {
        $config = TransportFactory::getConfig('default');
        TransportFactory::drop('default');
        try {
            $this->exec('send test email user@example.test');
            $this->assertExitError();
            $this->assertErrorContains('EmailTransport.default');
            $this->assertNoMailSent();
        } finally {
            TransportFactory::setConfig('default', $config);
        }
    }
}
