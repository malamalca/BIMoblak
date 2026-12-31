<?php
declare(strict_types=1);

use function Cake\Core\env;

return [
    'Security' => ['salt' => env('SECURITY_SALT')],
    'Datasources' => ['default' => ['password' => env('BIMOBLAK_DB_PASSWORD')]],
    'App' => [
        'fullBaseUrl' => 'https://bimoblak.example.com',
        'fromEmail' => ['from' => 'noreply@example.com', 'name' => 'BIMoblak'],
        // Exact addresses of a reverse proxy that ends HTTPS, for example ['127.0.0.1'].
        'trustedProxies' => [],
    ],
    'Cde' => [
        // 'provider' => 'nextcloud', or 'sharepoint' together with 'tenant' => env('CDE_TENANT').
        'url' => env('CDE_URL'),
        'account' => env('CDE_ACCOUNT'),
        'password' => env('CDE_PASSWORD'),
        'roots' => [
            // 'company-uuid' => '/Projects',
        ],
        'syncKeys' => [
            // 'company-uuid' => env('CDE_SYNC_KEY_HASH'),
        ],
    ],
];
