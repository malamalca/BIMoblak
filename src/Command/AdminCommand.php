<?php
declare(strict_types=1);

namespace App\Command;

use App\Lib\PasswordPolicy;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;

class AdminCommand extends Command
{
    /**
     * @inheritDoc
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser->setDescription('Ustvari prvega sistemskega skrbnika BIMoblak.')
            ->addArgument('email', ['required' => true])
            ->addArgument('name', ['required' => true]);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $users = $this->fetchTable('Users');
        if ($users->exists(['role' => 'system'])) {
            $io->error('Sistemski skrbnik že obstaja.');

            return self::CODE_ERROR;
        }

        do {
            $password = strtoupper(bin2hex(random_bytes(16)));
        } while (!PasswordPolicy::accepts($password));
        $user = $users->newEntity([
            'email' => mb_strtolower(trim($args->getArgument('email'))),
            'name' => trim($args->getArgument('name')), 'password' => $password,
        ]);
        $user->role = 'system';
        if (!$users->save($user)) {
            $io->error('Preverite e-naslov in ime.');

            return self::CODE_ERROR;
        }
        $io->out('Začetno geslo je ' . $password);
        $io->out('Po prijavi spremenite geslo v svojem računu.');

        return self::CODE_SUCCESS;
    }
}
