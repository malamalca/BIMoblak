<?php
declare(strict_types=1);

use function Cake\Core\env;

return [
    'Security' => ['salt' => env('SECURITY_SALT')],
    'Datasources' => ['default' => ['password' => env('BIMOBLAK_DB_PASSWORD')]],
    'App' => [
        'fullBaseUrl' => 'https://bimoblak.example.com',
        // Exact addresses of a reverse proxy that ends HTTPS, for example ['127.0.0.1'].
        'trustedProxies' => [],
    ],
    'Email' => [
        'default' => ['transport' => 'default', 'from' => ['noreply@example.com' => 'BIMoblak']],
    ],
    // Public pages of bimoblak.com. Without them the root address opens the sign-in.
    'Site' => ['enabled' => false],
    'Cde' => [
        // Storage servers are set in the portal under Podjetja > Shramba.
        'syncKeys' => [
            // 'company-uuid' => env('CDE_SYNC_KEY_HASH'),
        ],
    ],
];
