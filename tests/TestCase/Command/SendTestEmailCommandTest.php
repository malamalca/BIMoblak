<?php
declare(strict_types=1);

namespace App\Test\TestCase\Command;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\Mailer\TransportFactory;
use Cake\TestSuite\EmailTrait;
use Cake\TestSuite\TestCase;

class SendTestEmailCommandTest extends TestCase
{
    use ConsoleIntegrationTestTrait;
    use EmailTrait;

    public function testDelivery(): void
    {
        Configure::write('App.fromEmail', ['from' => 'portal@example.test', 'name' => 'BIMoblak']);
        $this->exec('send test email user@example.test');
        $this->assertExitSuccess();
        $this->assertOutputContains('user@example.test');
        $this->assertMailCount(1);
        $this->assertMailSentTo('user@example.test');
        $this->assertMailSentFrom('portal@example.test');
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
        Configure::write('App.fromEmail.from', 'noreply@example.invalid');
        $this->exec('send test email user@example.test');
        $this->assertExitError();
        $this->assertErrorContains('App.fromEmail');
        $this->assertNoMailSent();
    }

    public function testMissingTransport(): void
    {
        Configure::write('App.fromEmail.from', 'portal@example.test');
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
