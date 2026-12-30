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
 * Restrict framing, scripts and content sniffing on every response. An action may set a stricter header itself.
 */
class SecurityHeadersMiddleware implements MiddlewareInterface
{
    /**
     * @inheritDoc
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Cake adds this nonce to the scripts it generates for links that submit a form.
        $nonce = base64_encode(random_bytes(18));
        $response = $handler->handle($request->withAttribute('cspScriptNonce', $nonce));
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
        ];
        // The debug error page of Cake depends on its own inline scripts.
        if (!Configure::read('debug') || $response->getStatusCode() < 400) {
            $headers['Content-Security-Policy'] = $this->policy($request, $nonce);
        }
        if ($request instanceof ServerRequest && $request->is('https')) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }
        foreach ($headers as $name => $value) {
            if (!$response->hasHeader($name)) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response;
    }

    /**
     * WebAssembly loads IFC models, blob URLs carry generated images and workers.
     */
    private function policy(ServerRequestInterface $request, string $nonce): string
    {
        $policy = [
            "default-src 'self'",
            "script-src 'self' 'wasm-unsafe-eval' 'nonce-" . $nonce . "'",
            "worker-src 'self' blob:",
            "img-src 'self' data: blob:",
            "connect-src 'self' blob:",
            "object-src 'none'",
            "base-uri 'none'",
            "frame-ancestors 'none'",
        ];
        // Browsers apply form-action to redirects too. The consent form returns to the address of the OAuth client.
        if ($request->getUri()->getPath() !== '/oauth/authorize') {
            $policy[] = "form-action 'self'";
        }

        return implode('; ', $policy);
    }
}
