<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Mcp\CdeTool;
use Cake\Http\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Refuse an oversized MCP request before its JSON is decoded. A base64 upload stays in memory several times.
 */
class McpBodyLimitMiddleware implements MiddlewareInterface
{
    /**
     * Room for the other arguments of the call.
     */
    private const OVERHEAD = 1048576;

    /**
     * @inheritDoc
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $limit = 4 * (int)ceil(CdeTool::uploadLimit() / 3) + self::OVERHEAD;
        if ($request->getUri()->getPath() !== '/mcp' || (int)$request->getHeaderLine('Content-Length') <= $limit) {
            return $handler->handle($request);
        }

        return (new Response())->withStatus(413)->withType('json')->withHeader('Cache-Control', 'no-store')
            ->withStringBody('{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Request too large"}}');
    }
}
