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
 * Show the public home page to visitors at the root address. Signed-in users keep their list of projects there.
 */
class PublicHomeMiddleware implements MiddlewareInterface
{
    /**
     * @inheritDoc
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (
            $request instanceof ServerRequest && $request->is(['get', 'head']) && $request->getPath() === '/' &&
            !$request->getAttribute('identity') && Configure::read('Site.enabled')
        ) {
            $request = $request->withParam('controller', 'Site')->withParam('action', 'home');
        }

        return $handler->handle($request);
    }
}
