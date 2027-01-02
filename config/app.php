<?php
use Authorization\Exception\ForbiddenException as AuthorizationForbiddenException;
use Cake\Cache\Engine\FileEngine;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Cake\Database\Driver\Mysql;
use Cake\Controller\Exception\MissingActionException;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\MethodNotAllowedException;
use Cake\Http\Exception\MissingControllerException;
use Cake\Http\Exception\NotFoundException;
use Cake\Log\Engine\FileLog;
use Cake\Mailer\Transport\MailTransport;
use Cake\Routing\Exception\MissingRouteException;
use function Cake\Core\env;
return [
    // Public pages with the price list. Turn them off on a self-hosted installation.
    'Site' => [
        'enabled' => filter_var(env('PUBLIC_SITE', true), FILTER_VALIDATE_BOOLEAN),
        // Address for hosting orders. The order button stays hidden without it.
        'email' => env('SITE_EMAIL', ''),
        // Name and address of the operator on the privacy page.
        'operator' => env('SITE_OPERATOR', ''),
        'source' => 'https://github.com/malamalca/BIMoblak',
    ],
    'Bimquants' => ['url' => env('BIMQUANTS_URL', '')],
    'Bimcomposites' => ['url' => env('BIMCOMPOSITES_URL', '')],
    'Connector' => [
        'httpPort' => (int)env('CONNECTOR_HTTP_PORT', 18081),
        'rpcPort' => (int)env('CONNECTOR_RPC_PORT', 18082),
    ],
    'GoogleDrive' => [
        'clientId' => env('GOOGLE_DRIVE_CLIENT_ID', ''),
        'clientSecret' => env('GOOGLE_DRIVE_CLIENT_SECRET', ''),
    ],
    'debug' => filter_var(env('DEBUG', false), FILTER_VALIDATE_BOOLEAN),
    'App' => [
        'namespace' => 'App',
        'encoding' => env('APP_ENCODING', 'UTF-8'),
        'defaultLocale' => env('APP_DEFAULT_LOCALE', 'sl_SI'),
        'defaultTimezone' => env('APP_DEFAULT_TIMEZONE', 'Europe/Ljubljana'),
        'base' => false,
        'dir' => 'src',
        'webroot' => 'webroot',
        'wwwRoot' => WWW_ROOT,
        'fullBaseUrl' => env('APP_FULL_BASE_URL', false),
        'imageBaseUrl' => 'img/',
        'cssBaseUrl' => 'css/',
        'jsBaseUrl' => 'js/',
        // Exact addresses of reverse proxies in front of the application, separated by commas.
        'trustedProxies' => array_filter(array_map('trim', explode(',', (string)env('TRUSTED_PROXIES', '')))),
        'paths' => [
            'plugins' => [ROOT . DS . 'plugins' . DS],
            'templates' => [ROOT . DS . 'templates' . DS],
            'locales' => [RESOURCES . 'locales' . DS],
        ],
    ],
    'Security' => [
        'salt' => env('SECURITY_SALT'),
    ],
    'Asset' => [
    ],
    'Cache' => [
        'limits' => ['className' => FileEngine::class, 'path' => CACHE . 'limits' . DS, 'duration' => '+1 hour', 'mask' => 0600],
        'cde_index' => ['className' => FileEngine::class, 'path' => CACHE . 'cde_index' . DS, 'duration' => '+1 day', 'mask' => 0600],
        'cde_thumbnails' => ['className' => FileEngine::class, 'path' => CACHE . 'cde_thumbnails' . DS, 'duration' => '+1 day', 'mask' => 0600],
        'default' => [
            'className' => FileEngine::class,
            'path' => CACHE,
            'url' => env('CACHE_DEFAULT_URL', null),
        ],
        '_cake_translations_' => [
            'className' => FileEngine::class,
            'prefix' => 'bimoblak_cake_translations_',
            'path' => CACHE . 'persistent' . DS,
            'serialize' => true,
            'duration' => '+1 years',
            'url' => env('CACHE_CAKECORE_URL', null),
        ],
        '_cake_model_' => [
            'className' => FileEngine::class,
            'prefix' => 'bimoblak_cake_model_',
            'path' => CACHE . 'models' . DS,
            'serialize' => true,
            'duration' => '+1 years',
            'url' => env('CACHE_CAKEMODEL_URL', null),
        ],
    ],
    'Error' => [
        'errorLevel' => E_ALL,
        // Expected answers to a missing page or a refused request. They are not application errors.
        'skipLog' => [NotFoundException::class, MissingRouteException::class, MissingControllerException::class, MissingActionException::class, RecordNotFoundException::class, ForbiddenException::class, AuthorizationForbiddenException::class, MethodNotAllowedException::class],
        'log' => true,
        'trace' => true,
        'ignoredDeprecationPaths' => [],
        'traceFormat' => null,
    ],
    'Debugger' => [
        'editor' => 'phpstorm',
    ],
    'EmailTransport' => [
        'default' => [
            'className' => MailTransport::class,
            'host' => 'localhost',
            'port' => 25,
            'timeout' => 30,
            'client' => null,
            'tls' => false,
            'url' => env('EMAIL_TRANSPORT_DEFAULT_URL', null),
        ],
    ],
    'Email' => [
        'default' => [
            'transport' => 'default',
            // A scalar is replaced by the local address map instead of merging two senders.
            'from' => env('MAIL_FROM', 'noreply@example.invalid'),
        ],
    ],
    // An upload arrives as base64 inside JSON and needs about four times its size in memory.
    'Mcp' => ['enabled' => true, 'allowedOrigins' => [], 'maxUploadBytes' => 20 * 1024 * 1024],
    'Migrations' => ['default_collation' => 'utf8mb4_unicode_ci'],
    'Datasources' => [
        'default' => [
            'className' => Connection::class,
            'driver' => Mysql::class,
            'host' => env('BIMOBLAK_DB_HOST', '127.0.0.1'),
            'username' => env('BIMOBLAK_DB_USER', 'bimoblak'),
            'password' => env('BIMOBLAK_DB_PASSWORD'),
            'database' => 'bimoblak',
            'encoding' => 'utf8mb4',
            'init' => ['SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci'],
            'url' => env('BIMOBLAK_DATABASE_URL'),
            // Null turns the cache on in production, see config/bootstrap.php.
            'cacheMetadata' => null,
        ],
        'test' => [
            'className' => Connection::class,
            'driver' => Sqlite::class,
            'database' => ':memory:',
            'cacheMetadata' => false,
        ],
    ],
    'Log' => [
        'debug' => [
            'className' => FileLog::class,
            'path' => LOGS,
            'file' => 'debug',
            'url' => env('LOG_DEBUG_URL', null),
            'scopes' => null,
            'levels' => ['notice', 'info', 'debug'],
        ],
        'error' => [
            'className' => FileLog::class,
            'path' => LOGS,
            'file' => 'error',
            'url' => env('LOG_ERROR_URL', null),
            'scopes' => null,
            'levels' => ['warning', 'error', 'critical', 'alert', 'emergency'],
        ],
        'queries' => [
            'className' => FileLog::class,
            'path' => LOGS,
            'file' => 'queries',
            'url' => env('LOG_QUERIES_URL', null),
            'scopes' => ['cake.database.queries'],
        ],
    ],
    'Session' => [
        'defaults' => 'php',
        'cookie' => 'BIMOBLAK',
        'ini' => ['session.cookie_httponly' => 1, 'session.cookie_samesite' => 'Lax'],
    ],
    'TestSuite' => [
        'errorLevel' => null,
        'fixtureStrategy' => null,
    ],
];
