<?php
declare(strict_types=1);

namespace App\Command;

use App\Lib\RateLimit;
use Authentication\PasswordHasher\DefaultPasswordHasher;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Console\ConsoleOutput;
use Cake\Log\Log;
use Cake\Validation\Validation;
use InvalidArgumentException;

class CdePasswordCommand extends Command
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'cde password';
    }

    /**
     * @inheritDoc
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Po prijavi skrbnika prikaže shranjeno geslo za Synology ali Nextcloud v terminalu.')
            ->addArgument('company_id', ['required' => true, 'help' => 'UUID podjetja iz razdelka Podjetja']);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $id = strtolower((string)$args->getArgument('company_id'));
        if (!Validation::uuid($id)) {
            $io->error('Vnesite veljaven UUID podjetja.');

            return self::CODE_ERROR;
        }
        if (!$this->hasTerminal() || $io->level() < ConsoleIo::NORMAL) {
            $io->error('Ukaz zaženite v zasebnem interaktivnem terminalu brez preusmeritve izpisa.');

            return self::CODE_ERROR;
        }
        $io->out('Geslo shrambe bo vidno v terminalu. Za preklic pritisnite Enter brez e-naslova.');
        $email = mb_strtolower($io->ask('E-naslov skrbnika BIMoblaka'));
        if ($email === '') {
            return self::CODE_ERROR;
        }
        $password = $this->readPassword($io);
        if ($password === '') {
            $io->error('Skriti vnos gesla ni uspel ali je bil preklican.');

            return self::CODE_ERROR;
        }
        $limit = new RateLimit('cde_password', 8, 600);
        if (!$limit->hit($email)) {
            $io->error('Preveč poskusov. Poskusite znova čez deset minut.');

            return self::CODE_ERROR;
        }
        /** @var \App\Model\Entity\User|null $user */
        $user = $this->fetchTable('Users')->find('active')->where(['Users.email' => $email])->first();
        if (!$user || !$user->manages($id) || !(new DefaultPasswordHasher())->check($password, $user->password)) {
            $io->error('Prijava ni uspela ali nimate pravic za to podjetje.');

            return self::CODE_ERROR;
        }
        unset($password);
        $limit->clear($email);

        /** @var \App\Model\Table\CompanyStoragesTable $storages */
        $storages = $this->fetchTable('CompanyStorages');
        try {
            $settings = $storages->settings($id);
        } catch (InvalidArgumentException) {
            $io->error('Zapis gesla je poškodovan. V nastavitvah shrambe vnesite novo geslo.');

            return self::CODE_ERROR;
        }
        if (!$settings) {
            $io->error('Podjetje nima nastavljene shrambe.');

            return self::CODE_ERROR;
        }
        if (!in_array($settings->provider, ['synology', 'nextcloud'], true)) {
            $io->error('Ta shramba ne uporablja gesla. Povezavo obnovite v nastavitvah shrambe.');

            return self::CODE_ERROR;
        }
        if ($settings->password === '') {
            $io->error('Gesla ni mogoče prebrati. Preverite Security.salt ali nastavite novo geslo.');

            return self::CODE_ERROR;
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $settings->password)) {
            $io->error('Geslo vsebuje krmilne znake in ga ni mogoče varno prikazati v terminalu.');

            return self::CODE_ERROR;
        }
        Log::notice("CDE password viewed by user {$user->id} for company {$id}.");
        $io->out($settings->provider === 'nextcloud' ? 'Geslo aplikacije Nextcloud' : 'Geslo za Synology');
        $io->setOutputAs(ConsoleOutput::RAW);
        $io->out($settings->password);

        return self::CODE_SUCCESS;
    }

    /**
     * Never print a password into a pipe, redirected file or background job.
     */
    protected function hasTerminal(): bool
    {
        return PHP_SAPI === 'cli' && stream_isatty(STDIN) && stream_isatty(STDOUT);
    }

    /**
     * Avoid readline history, command arguments and visible fallback prompts.
     */
    protected function readPassword(ConsoleIo $io): string
    {
        $io->out('Geslo skrbnika BIMoblaka > ', 0);
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                return $this->windowsPassword();
            }
            if (!function_exists('exec') || !exec('stty -g', $output, $status) || $status !== 0) {
                return '';
            }
            $mode = $output[0];
            exec('stty -echo', $output, $status);
            if ($status !== 0) {
                return '';
            }
            try {
                return rtrim((string)fgets(STDIN), "\r\n");
            } finally {
                exec('stty ' . escapeshellarg($mode));
            }
        } finally {
            $io->out('');
        }
    }

    /**
     * Read console keys without echo. Only the private child pipe receives the UTF-8 bytes.
     */
    private function windowsPassword(): string
    {
        if (!function_exists('proc_open')) {
            return '';
        }
        $script = <<<'PS'
        $ErrorActionPreference = 'Stop'
        $value = ''
        while ($true) {
            $key = [Console]::ReadKey($true)
            if ($key.Key -eq 'Enter') { break }
            if ($key.Key -eq 'Escape') { exit 1 }
            if ($key.Key -eq 'Backspace') {
                if ($value.Length) { $value = $value.Substring(0, $value.Length - 1) }
            } elseif (![char]::IsControl($key.KeyChar)) { $value += $key.KeyChar }
        }
        $bytes = [Text.Encoding]::UTF8.GetBytes($value)
        $pipe = [Console]::OpenStandardOutput()
        $pipe.WriteByte(0)
        $pipe.Write($bytes, 0, $bytes.Length)
        PS;
        $exe = getenv('SystemRoot') . '\System32\WindowsPowerShell\v1.0\powershell.exe';
        $process = proc_open([$exe, '-NoProfile', '-Command', $script], [0 => STDIN, 1 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return '';
        }
        $value = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        // PowerShell can emit startup warnings on stdout before the NUL delimiter.
        return proc_close($process) === 0 ? (explode("\0", (string)$value, 2)[1] ?? '') : '';
    }
}
