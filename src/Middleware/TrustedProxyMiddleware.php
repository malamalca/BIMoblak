<?php
declare(strict_types=1);

namespace App\Middleware;

use Cake\Core\Configure;
use Cake\Http\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Accept the client address and HTTPS state from `App.trustedProxies` only. Any other sender could forge the headers.
 */
class TrustedProxyMiddleware implements MiddlewareInterface
{
    /**
     * @inheritDoc
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $proxies = array_values(array_filter((array)Configure::read('App.trustedProxies')));
        if ($proxies && $request instanceof ServerRequest) {
            $request->setTrustedProxies($proxies);
            if ($request->trustProxy && $request->scheme() === 'https') {
                $request = $request->withEnv('HTTPS', 'on');
            }
        }

        return $handler->handle($request);
    }
}
