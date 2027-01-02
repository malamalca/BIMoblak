<?php
declare(strict_types=1);

namespace App\Command;

use App\Lib\Connector\Gateway;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Core\Configure;

class ConnectorServerCommand extends Command
{
    /**
     * @inheritDoc
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Zažene strežnik WebSocket in prenos datotek za BIMoblak Connector.');
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $http = (int)Configure::read('Connector.httpPort');
        $rpc = (int)Configure::read('Connector.rpcPort');
        $io->out("BIMoblak Connector 127.0.0.1 HTTP $http, RPC $rpc");
        (new Gateway())->serve($http, $rpc);

        return self::CODE_SUCCESS;
    }
}
