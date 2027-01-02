<?php
declare(strict_types=1);

use Cake\Cache\Cache;
use Cake\Cache\Engine\ArrayEngine;
use Cake\Core\Configure;
use Cake\Log\Log;
use Cake\Mailer\Mailer;
use Cake\TestSuite\ConnectionHelper;
use Migrations\TestSuite\Migrator;

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/config/bootstrap.php';

// Keep the test profile independent of the installation's sender and transport name.
Mailer::drop('default');
Mailer::setConfig('default', ['transport' => 'default', 'from' => ['portal@example.test' => 'Test portal']]);

// Keep expected test failures out of the application log and attempt counters out of the application cache.
foreach (['error', 'debug'] as $name) {
    $config = ['file' => 'test-' . $name] + (array)Log::getConfig($name);
    Log::drop($name);
    Log::setConfig($name, $config);
}
foreach (['limits', 'cde_index', 'cde_thumbnails'] as $name) {
    Cache::drop($name);
    Cache::setConfig($name, ['className' => ArrayEngine::class]);
}

$_SERVER['PHP_SELF'] = '/';
Configure::write('App.fullBaseUrl', 'http://localhost');
// Repeat throttled requests without waiting.
Configure::write('Cde.retryDelay', 0);
session_id('cli');
ConnectionHelper::addTestAliases();
define('USER_ADMIN', '048acacf-d87c-4088-a3a7-4bab30f6a040');
define('USER_COMMON', '048acacf-d87c-4088-a3a7-4bab30f6a041');
define('COMPANY_FIRST', '8155426d-2302-4fa5-97de-e33cefb9d704');

(new Migrator())->run(['connection' => 'test']);
