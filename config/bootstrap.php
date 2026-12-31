<?php
declare(strict_types=1);

use Cake\I18n\PluralRules;

require __DIR__ . DIRECTORY_SEPARATOR . 'paths.php';

require CORE_PATH . 'config' . DS . 'bootstrap.php';

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Core\Configure\Engine\PhpConfig;
use Cake\Datasource\ConnectionManager;
use Cake\Error\ErrorTrap;
use Cake\Error\ExceptionTrap;

use Cake\Log\Log;
use Cake\Mailer\Mailer;
use Cake\Mailer\TransportFactory;
use Cake\Routing\Router;
use Cake\Utility\Security;

use function Cake\Core\env;

require CAKE . 'functions.php';

try {
    Configure::config('default', new PhpConfig());
    Configure::load('app', 'default', false);
} catch (Exception $e) {
    exit($e->getMessage() . "\n");
}

if (file_exists(CONFIG . 'app_local.php')) {
    Configure::load('app_local', 'default');
}

if (is_file(CONFIG . 'oauth_local.php')) {
    Configure::load('oauth_local', 'default');
}

// PHP marks the session cookie as secure only when it sees HTTPS itself, not behind a proxy.
if (str_starts_with((string)Configure::read('App.fullBaseUrl'), 'https://')) {
    Configure::write('Session.ini', ['session.cookie_secure' => 1] + (array)Configure::read('Session.ini'));
}

if (Configure::read('debug')) {
    Configure::write('Cache._cake_model_.duration', '+1 minute');
    Configure::write('Cache._cake_translations_.duration', '+1 minute');
} elseif (Configure::read('Datasources.default.cacheMetadata') === null) {
    // Run `bin/cake schema_cache clear` after every migration.
    Configure::write('Datasources.default.cacheMetadata', true);
}

Configure::write('Cde', (array)Configure::read('Cde') + [
    // The storage server for project files: synology, nextcloud or sharepoint.
    'provider' => 'synology',
    'url' => env('CDE_URL'),
    'account' => env('CDE_ACCOUNT'),
    'password' => env('CDE_PASSWORD'),
    // Microsoft Entra tenant ID or domain, only for SharePoint.
    'tenant' => env('CDE_TENANT'),
    'roots' => [],
    'stableSeconds' => 60,
    'maxUploadBytes' => 256 * 1024 * 1024,
    // Verified copies in tmp/cde_files avoid repeated downloads from the NAS. Zero turns the cache off.
    'cacheBytes' => 2 * 1024 * 1024 * 1024,
    // A thumbnail of a working file may be this old before the NAS is asked again.
    'metadataSeconds' => 30,
    // Downloads of one public link from one address in ten minutes.
    'publicLinkLimit' => 60,
    'extensions' => ['pdf', 'ifc', 'ifczip', 'dwg', 'dxf', 'bcf', 'bcfzip', 'xlsx', 'docx', 'png', 'jpg', 'md', 'markdown'],
]);

date_default_timezone_set(Configure::read('App.defaultTimezone'));

mb_internal_encoding(Configure::read('App.encoding'));

ini_set('intl.default_locale', Configure::read('App.defaultLocale'));

(new ErrorTrap(Configure::read('Error')))->register();
(new ExceptionTrap(Configure::read('Error')))->register();

if (PHP_SAPI === 'cli') {
    // Set the fullBaseUrl to allow URLs to be generated in commands.
    // This is useful when sending email from commands.
    // Configure::write('App.fullBaseUrl', php_uname('n'));

    // Set logs to different files so they don't have permission conflicts.
    if (Configure::check('Log.debug')) {
        Configure::write('Log.debug.file', 'cli-debug');
    }
    if (Configure::check('Log.error')) {
        Configure::write('Log.error.file', 'cli-error');
    }
}

$fullBaseUrl = Configure::read('App.fullBaseUrl');
if ($fullBaseUrl) {
    Router::fullBaseUrl($fullBaseUrl);
}
unset($fullBaseUrl);

Cache::setConfig(Configure::consume('Cache'));
ConnectionManager::setConfig(Configure::consume('Datasources'));
TransportFactory::setConfig(Configure::consume('EmailTransport'));
Mailer::setConfig(Configure::consume('Email'));
Log::setConfig(Configure::consume('Log'));
Security::setSalt(Configure::consume('Security.salt'));

PluralRules::setRule('sl', function (int $n): int {
    if ($n % 100 === 1) {
        return 0;
    }
    if ($n % 100 === 2) {
        return 1;
    }
    if ($n % 100 === 3 || $n % 100 === 4) {
        return 2;
    }

    return 3;
});
