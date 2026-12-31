<?php
declare(strict_types=1);

use Cake\Routing\Route\DashedRoute;
use Cake\Routing\RouteBuilder;

return static function (RouteBuilder $routes): void {
    $routes->setRouteClass(DashedRoute::class);
    $routes->scope('/', function (RouteBuilder $routes): void {
        $routes->connect('/', ['controller' => 'Projects', 'action' => 'index']);
        foreach (['funkcije' => 'features', 'cenik' => 'pricing', 'namestitev' => 'install', 'zasebnost' => 'privacy'] as $path => $action) {
            $routes->connect('/' . $path, ['controller' => 'Site', 'action' => $action]);
        }
        $routes->connect('/login', ['controller' => 'Users', 'action' => 'login']);
        $routes->connect('/mcp', ['controller' => 'Mcp', 'action' => 'exchange']);
        $routes->connect('/.well-known/oauth-authorization-server', ['controller' => 'WellKnown', 'action' => 'authorizationServer']);
        foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'] as $path) {
            $routes->connect($path, ['controller' => 'WellKnown', 'action' => 'protectedResource']);
        }
        $routes->connect('/oauth/authorize', ['controller' => 'OAuthConsent', 'action' => 'consent']);
        foreach (['register', 'token', 'revoke'] as $action) {
            $routes->connect('/oauth/' . $action, ['controller' => 'OAuth', 'action' => $action]);
        }
        // Route earlier document URLs directly so bookmarked links and signed POSTs still work.
        $moved = [
            'Files' => ['upload', 'recycle', 'download', 'snapshot'],
            'Revisions' => ['submit', 'submitWorking', 'transfer', 'release', 'withdraw', 'acknowledge', 'check'],
            'Reviews' => ['review', 'bcf', 'decide', 'discuss'],
            'Previews' => ['preview', 'previewRevision', 'capture'],
            'Links' => ['publicLink'],
            'Notifications' => ['seen'],
        ];
        foreach ($moved as $controller => $actions) {
            foreach ($actions as $action) {
                $target = compact('controller', 'action');
                $path = '/' . \Cake\Utility\Inflector::dasherize($action) . '/*';
                $routes->connect('/' . strtolower($controller) . $path, $target);
                $routes->connect('/documents' . $path, $target);
                $routes->connect('/cde/documents' . $path, $target);
            }
        }
        foreach (['setup', 'permissions'] as $action) {
            $target = ['controller' => 'Projects', 'action' => $action];
            $routes->connect('/projects/' . $action . '/*', $target);
            foreach (['/documents/', '/cde/documents/'] as $old) {
                $routes->connect($old . $action . '/*', $target)->setMethods(['GET']);
            }
        }
        foreach (['Documents', 'Links', 'Sync'] as $controller) {
            $routes->connect('/' . strtolower($controller) . '/{action}/*', ['controller' => $controller]);
            // Preserve bookmarks, existing public links and installed NAS agents.
            $routes->connect('/cde/' . strtolower($controller) . '/{action}/*', ['controller' => $controller]);
        }
        $routes->redirect('/cde', '/documents');
        $routes->fallbacks();
    });
};
