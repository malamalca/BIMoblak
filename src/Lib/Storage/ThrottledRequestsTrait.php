<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Requests to a cloud service that limits the request rate.
 */
trait ThrottledRequestsTrait
{
    private HttpClientInterface $http;

    /**
     * Send one request. Wait once or twice if the server asks for a short pause.
     */
    private function send(string $method, string $url, array $options): ResponseInterface
    {
        for ($attempt = 0;; $attempt++) {
            $response = $this->http->request($method, $url, $options + [
                'max_redirects' => 0, 'timeout' => 45, 'buffer' => false,
            ]);
            $pause = $response->getHeaders(false)['retry-after'][0] ?? '';
            if (
                $attempt >= 2 || !in_array($response->getStatusCode(), [429, 503], true) ||
                !preg_match('/^(?:[0-9]|10)$/D', $pause)
            ) {
                return $response;
            }
            $response->cancel();
            sleep((int)$pause);
        }
    }
}
