<?php
declare(strict_types=1);

namespace App\Command;

use App\Lib\NotificationMail;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use RuntimeException;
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
        try {
            $mailer = NotificationMail::create();
        } catch (RuntimeException $e) {
            $io->error($e->getMessage());

            return self::CODE_ERROR;
        }
        try {
            $mailer->setTo($to)
                ->setSubject('BIMoblak · Testno sporočilo')
                ->deliver('To je preizkus pošiljanja e-pošte iz BIMoblaka. Na sporočilo ni treba odgovoriti.');
        } catch (Throwable $e) {
            // Transport errors can include credentials or server responses.
            $io->error('Pošiljanje ni uspelo (' . $e::class . '). Preverite EmailTransport.default in strežnik.');

            return self::CODE_ERROR;
        }
        $io->success('Testno sporočilo je oddano za ' . $to . '. Preverite prejem v nabiralniku.');

        return self::CODE_SUCCESS;
    }
}
