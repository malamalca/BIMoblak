<?php
declare(strict_types=1);

namespace App;

use App\Event\CdeMcpEvents;
use App\Middleware\McpBodyLimitMiddleware;
use App\Middleware\McpCorsMiddleware;
use App\Middleware\SecurityHeadersMiddleware;
use App\Middleware\TrustedProxyMiddleware;
use Authentication\AuthenticationService;
use Authentication\AuthenticationServiceInterface;
use Authentication\AuthenticationServiceProviderInterface;
use Authentication\Middleware\AuthenticationMiddleware;
use Authorization\AuthorizationService;
use Authorization\AuthorizationServiceInterface;
use Authorization\AuthorizationServiceProviderInterface;
use Authorization\Middleware\AuthorizationMiddleware;
use Authorization\Policy\OrmResolver;
use Cake\Core\Configure;
use Cake\Error\Middleware\ErrorHandlerMiddleware;
use Cake\Event\EventManagerInterface;
use Cake\Http\BaseApplication;
use Cake\Http\Middleware\BodyParserMiddleware;
use Cake\Http\Middleware\CsrfProtectionMiddleware;
use Cake\Http\MiddlewareQueue;
use Cake\Routing\Middleware\AssetMiddleware;
use Cake\Routing\Middleware\RoutingMiddleware;
use Cake\Routing\Router;
use Psr\Http\Message\ServerRequestInterface;

class Application extends BaseApplication implements
    AuthenticationServiceProviderInterface,
    AuthorizationServiceProviderInterface
{
    /**
     * @inheritDoc
     */
    public function events(EventManagerInterface $eventManager): EventManagerInterface
    {
        $eventManager->on(new CdeMcpEvents());

        return parent::events($eventManager);
    }

    /**
     * @inheritDoc
     */
    public function middleware(MiddlewareQueue $middlewareQueue): MiddlewareQueue
    {
        $csrf = new CsrfProtectionMiddleware([
            'httponly' => true, 'cookieName' => 'bimoblak_csrf',
            'secure' => str_starts_with((string)Configure::read('App.fullBaseUrl'), 'https://'),
        ]);
        $csrf->skipCheckCallback(static function ($request): bool {
            if ($request->getParam('controller') === 'OAuth' && !$request->getParam('plugin')) {
                return in_array($request->getParam('action'), ['register', 'token', 'revoke'], true);
            }

            return $request->getParam('action') === 'exchange' && in_array(
                [$request->getParam('plugin'), $request->getParam('controller')],
                [[null, 'Sync'], [null, 'Mcp'], [null, 'Bimcomposites'], [null, 'Bimquants']],
                true,
            );
        });

        return $middlewareQueue
            ->add(new TrustedProxyMiddleware())
            ->add(new SecurityHeadersMiddleware())
            ->add(new ErrorHandlerMiddleware(Configure::read('Error'), $this))
            ->add(new AssetMiddleware())
            ->add(new McpCorsMiddleware())
            ->add(new McpBodyLimitMiddleware())
            ->add(new RoutingMiddleware($this))
            ->add(new BodyParserMiddleware())
            ->add($csrf)
            ->add(new AuthenticationMiddleware($this))
            ->add(new AuthorizationMiddleware($this, [
                'identityDecorator' => fn($auth, $user) => $user->setAuthorization($auth),
            ]));
    }

    /**
     * @inheritDoc
     */
    public function getAuthenticationService(ServerRequestInterface $request): AuthenticationServiceInterface
    {
        $service = new AuthenticationService([
            'unauthenticatedRedirect' => Router::url(['controller' => 'Users', 'action' => 'login']),
            'queryParam' => 'redirect',
        ]);
        $service->loadAuthenticator('Account');

        return $service;
    }

    /**
     * @inheritDoc
     */
    public function getAuthorizationService(ServerRequestInterface $request): AuthorizationServiceInterface
    {
        return new AuthorizationService(new OrmResolver());
    }
}
