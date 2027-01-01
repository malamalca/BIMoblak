<?php
declare(strict_types=1);

namespace App\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Core\Configure;
use Cake\Mailer\Mailer;
use Throwable;

class SendTestEmailCommand extends Command
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'send test email';
    }

    /**
     * @inheritDoc
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Pošlje eno testno sporočilo z nastavitvami za obvestila BIMoblaka.')
            ->addArgument('email', ['required' => true, 'help' => 'E-naslov prejemnika']);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $to = trim((string)$args->getArgument('email'));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $io->error('Vnesite veljaven e-naslov prejemnika.');

            return self::CODE_ERROR;
        }
        $from = (string)Configure::read('App.fromEmail.from');
        if (!filter_var($from, FILTER_VALIDATE_EMAIL) || str_ends_with(strtolower($from), '.invalid')) {
            $io->error('Nastavite veljaven naslov pošiljatelja v App.fromEmail.from (MAIL_FROM).');

            return self::CODE_ERROR;
        }
        try {
            (new Mailer('default'))->setEmailFormat('text')
                ->setFrom([$from => Configure::read('App.fromEmail.name')])
                ->setTo($to)
                ->setSubject('BIMoblak · Testno sporočilo')
                ->deliver('To je preizkus pošiljanja e-pošte iz BIMoblaka. Na sporočilo ni treba odgovoriti.');
        } catch (Throwable $e) {
            // Transport errors can include credentials or server responses.
            $io->error('Pošiljanje ni uspelo (' . $e::class . '). Preverite EmailTransport.default in App.fromEmail.');

            return self::CODE_ERROR;
        }
        $io->success('Testno sporočilo je oddano za ' . $to . '. Preverite prejem v nabiralniku.');

        return self::CODE_SUCCESS;
    }
}
