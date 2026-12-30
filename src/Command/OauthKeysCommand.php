<?php
declare(strict_types=1);

namespace App\Command;

use App\Lib\OAuth\KeyGenerator;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;

class OauthKeysCommand extends Command
{
    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $path = CONFIG . 'oauth_local.php';
        if (file_exists($path)) {
            $io->error('Ključi OAuth že obstajajo.');

            return self::CODE_ERROR;
        }
        $options = ['Mcp' => ['oauth' => KeyGenerator::generate()]];
        $mask = umask(0077);
        try {
            $file = fopen($path, 'xb');
            if (!$file) {
                return self::CODE_ERROR;
            }
            $data = "<?php\nreturn " . var_export($options, true) . ";\n";
            $written = fwrite($file, $data);
            fclose($file);
            if ($written !== strlen($data)) {
                unlink($path);

                return self::CODE_ERROR;
            }
        } finally {
            umask($mask);
        }
        $io->out('Ključi OAuth so shranjeni v config/oauth_local.php.');

        return self::CODE_SUCCESS;
    }
}
