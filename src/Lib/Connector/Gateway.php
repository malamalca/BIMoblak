<?php
declare(strict_types=1);

namespace App\Lib\Connector;

use Amp\ByteStream\BufferedReader;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\Socket;
use Amp\TimeoutCancellation;
use Amp\Websocket\Server\Rfc6455Acceptor;
use Amp\Websocket\Server\Websocket;
use Amp\Websocket\Server\WebsocketClientHandler;
use Amp\Websocket\WebsocketClient;
use Psr\Log\NullLogger;
use Throwable;
use function Amp\async;
use function Amp\Socket\listen;

/**
 * Only the WebSocket and ticketed transfer paths are proxied by Apache.
 * The loopback RPC port never accepts a company ID or a caller-provided reply address.
 */
final class Gateway implements WebsocketClientHandler
{
    /**
     * @var array<string, \Amp\Websocket\WebsocketClient>
     */
    private array $clients = [];

    /**
     * @var array<string, \App\Lib\Connector\Operation>
     */
    private array $pending = [];

    /**
     * Run both loopback listeners in the same event loop.
     */
    public function serve(int $httpPort, int $rpcPort): void
    {
        $rpc = listen('127.0.0.1:' . $rpcPort);
        $logger = new NullLogger();
        $server = SocketHttpServer::createForDirectAccess($logger, enableCompression: false);
        $server->expose('127.0.0.1:' . $httpPort);
        $ws = new Websocket($server, $logger, new Rfc6455Acceptor(), $this);
        $handler = new ClosureRequestHandler(fn(Request $request) => $this->http($request, $ws));
        $server->start($handler, new DefaultErrorHandler());
        while ($socket = $rpc->accept()) {
            async($this->dispatch(...), $socket);
        }
    }

    /**
     * Authenticate the device before upgrading or require a pending transfer ticket.
     */
    private function http(Request $request, Websocket $ws): Response
    {
        $path = $request->getUri()->getPath();
        $key = $request->getHeader('x-connector-key') ?? '';
        if ($path === '/connector/ws' && DeviceKey::valid($key)) {
            return $ws->handleRequest($request);
        }
        if ($path === '/connector/transfer' && isset($this->pending[$key])) {
            try {
                return $this->pending[$key]->transfer($request);
            } catch (Throwable) {
                return new Response(400);
            }
        }

        return new Response(403);
    }

    /**
     * Only the issuing connection may complete a request. Fail pending work on disconnect.
     */
    public function handleClient(WebsocketClient $client, Request $request, Response $response): void
    {
        $device = DeviceKey::route((string)$request->getHeader('x-connector-key'));
        if (isset($this->clients[$device])) {
            $client->close(1008, 'Already connected');

            return;
        }
        $this->clients[$device] = $client;
        try {
            while ($message = $client->receive()) {
                $data = json_decode($message->buffer(), true, 16, JSON_THROW_ON_ERROR);
                $operation = $this->pending[$data['id'] ?? ''] ?? null;
                if ($operation && $operation->client === $client && !$operation->reply->isComplete()) {
                    $operation->reply->complete($data);
                }
            }
        } catch (Throwable) {
            $client->close(1002, 'Invalid response');
        } finally {
            unset($this->clients[$device]);
            foreach ($this->pending as $operation) {
                if ($operation->client === $client && !$operation->reply->isComplete()) {
                    $operation->reply->complete(['error' => 'offline']);
                }
            }
        }
    }

    /**
     * Send a single command and wait for its correlated response.
     */
    private function dispatch(Socket $socket): void
    {
        $id = bin2hex(random_bytes(32));
        try {
            $reader = new BufferedReader($socket);
            $line = $reader->readUntil("\n", new TimeoutCancellation(5), 65536);
            $command = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
            $client = $this->clients[$command['device'] ?? ''] ?? null;
            if (!$client) {
                $socket->write("{\"error\":\"offline\"}\n");

                return;
            }
            unset($command['device']);
            $command['id'] = $id;
            $operation = new Operation($client, $socket, $reader, $command['op'], $command['size'] ?? 0);
            $this->pending[$id] = $operation;
            $client->sendText(json_encode($command, JSON_THROW_ON_ERROR));
            $timeout = in_array($command['op'], ['upload', 'download'], true) ? 3600 : 60;
            $operation->respond($operation->reply->getFuture()->await(new TimeoutCancellation($timeout)));
        } catch (Throwable) {
            // Close on an interrupted transfer or timeout. Never retry a write with an unknown outcome.
        } finally {
            unset($this->pending[$id]);
            $socket->close();
        }
    }
}
