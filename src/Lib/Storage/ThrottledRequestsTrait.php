<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use Cake\Core\Configure;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Requests to a service that limits the request rate or stops for maintenance.
 */
trait ThrottledRequestsTrait
{
    private HttpClientInterface $http;

    /**
     * Send one request. Wait once or twice for a short interruption. A longer one is a connection error and not
     * a refused file, so that a scan can stop. Status 500 can concern a single file and returns to the caller.
     */
    private function send(string $method, string $url, array $options): ResponseInterface
    {
        $body = $options['body'] ?? null;
        $start = is_resource($body) ? ftell($body) : false;
        for ($attempt = 0;; $attempt++) {
            $response = $this->http->request($method, $url, $options + [
                'max_redirects' => 0, 'timeout' => 45, 'buffer' => false,
            ]);
            $status = $response->getStatusCode();
            if (!in_array($status, [429, 502, 503, 504], true)) {
                return $response;
            }
            $pause = $response->getHeaders(false)['retry-after'][0] ?? null;
            $response->cancel();
            // Without an instruction from the server, an interrupted write may have succeeded. Never repeat it.
            $retry = $pause !== null ? preg_match('/^(?:[0-9]|10)$/D', $pause)
                : $status === 429 || in_array($method, ['GET', 'HEAD', 'PROPFIND'], true);
            if ($attempt >= 2 || !$retry || (is_resource($body) && ($start === false || fseek($body, $start)))) {
                // The address can work as a password or name a file, so report only the server.
                throw new TransportException(sprintf('HTTP %d: %s', $status, parse_url($url, PHP_URL_HOST)));
            }
            $pause !== null ? sleep((int)$pause) : $this->backOff($attempt);
        }
    }

    /**
     * Wait about one second and then about two. The random part keeps parallel requests apart.
     */
    private function backOff(int $attempt): void
    {
        $seconds = (float)Configure::read('Cde.retryDelay', 1);
        usleep((int)($seconds * (2 ** $attempt * 1000000 + random_int(0, 500000))));
    }
}
