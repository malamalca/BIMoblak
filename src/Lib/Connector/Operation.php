<?php
declare(strict_types=1);

namespace App\Lib\Connector;

use Amp\ByteStream\BufferedReader;
use Amp\ByteStream\ReadableIterableStream;
use Amp\DeferredFuture;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Socket\Socket;
use Amp\TimeoutCancellation;
use Amp\Websocket\WebsocketClient;
use Generator;
use RuntimeException;

/**
 * One outstanding command. Its random ID doubles as a single-use HTTP transfer ticket.
 */
final class Operation
{
    public readonly DeferredFuture $reply;
    private bool $started = false;
    private bool $finished = false;

    /**
     * Bind a single portal connection to the device that received this command.
     */
    public function __construct(
        public readonly WebsocketClient $client,
        private readonly Socket $socket,
        private readonly BufferedReader $reader,
        private readonly string $op,
        private readonly int $size,
    ) {
        $this->reply = new DeferredFuture();
    }

    /**
     * Consume the ticket once, and only in the expected transfer direction.
     */
    public function transfer(Request $request): Response
    {
        $method = match ($this->op) {
            'upload' => 'GET',
            'download' => 'PUT',
            default => '',
        };
        if ($this->started || $this->size <= 0 || $method !== $request->getMethod()) {
            return new Response(403);
        }
        $this->started = true;
        $this->socket->write("{\"ready\":true}\n");
        if ($method === 'GET') {
            return new Response(200, [
                'content-length' => (string)$this->size,
                'content-type' => 'application/octet-stream',
                'cache-control' => 'no-store',
            ], new ReadableIterableStream($this->chunks()));
        }

        $remaining = $this->size;
        $body = $request->getBody();
        $body->increaseSizeLimit($remaining);
        while (($chunk = $body->read(new TimeoutCancellation(60))) !== null) {
            $remaining -= strlen($chunk);
            if ($remaining < 0) {
                throw new RuntimeException();
            }
            $this->socket->write($chunk);
        }
        if ($remaining !== 0) {
            throw new RuntimeException();
        }
        $this->finished = true;

        return new Response(204);
    }

    /**
     * Read the declared byte count with backpressure from the HTTP consumer.
     */
    private function chunks(): Generator
    {
        $remaining = $this->size;
        while ($remaining > 0) {
            $chunk = $this->reader->readLength(min(65536, $remaining), new TimeoutCancellation(60));
            $remaining -= strlen($chunk);
            $this->finished = $remaining === 0;
            yield $chunk;
        }
    }

    /**
     * Complete the portal request only after the agent confirms success.
     */
    public function respond(array $result): void
    {
        if (in_array($this->op, ['upload', 'download'], true) && !$this->finished) {
            // Never append a JSON error to a partial binary response.
            if ($this->started) {
                return;
            }
            $result = ['error' => $result['error'] ?? 'failed'];
        }
        unset($result['ready'], $result['id']);
        $this->socket->write(json_encode($result, JSON_THROW_ON_ERROR) . "\n");
    }
}
