<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\StorageException;
use Cake\Core\Configure;

/**
 * Select the storage server from `Cde.provider`. All companies use the same provider.
 */
final class StorageProvider
{
    /**
     * @var array<string, class-string<\App\Lib\Storage\StorageInterface>>
     */
    private const array PROVIDERS = [
        'synology' => SynologyStorage::class,
        'nextcloud' => NextcloudStorage::class,
        'sharepoint' => SharePointStorage::class,
    ];

    /**
     * @return class-string<\App\Lib\Storage\StorageInterface>
     */
    private static function resolve(): string
    {
        $name = Configure::read('Cde.provider', 'synology');

        return self::PROVIDERS[is_string($name) ? $name : ''] ??
            throw new StorageException(__('Unknown storage provider. Check Cde.provider.'));
    }

    /**
     * Check the settings of the selected provider without connecting to the server.
     */
    public static function create(): StorageInterface
    {
        return new (self::resolve())();
    }

    /**
     * Run one operation in its own session.
     *
     * @param callable(\App\Lib\Storage\StorageInterface): mixed $operation
     */
    public static function run(callable $operation): mixed
    {
        return self::create()->run($operation);
    }

    /**
     * Identify the configured server. This also works without a service account.
     */
    public static function server(): string
    {
        return self::resolve()::server();
    }

    /**
     * Only the scheduled DSM task can turn project roles into folder permissions.
     */
    public static function supportsSmb(): bool
    {
        return Configure::read('Cde.provider', 'synology') === 'synology';
    }

    /**
     * SharePoint writes library properties into Office files, so the stored copy differs from the uploaded one.
     */
    public static function rewritesOffice(string $path): bool
    {
        return Configure::read('Cde.provider') === 'sharepoint' &&
            preg_match('/\.(?:doc|xls|ppt)[xm]$/iD', $path) === 1;
    }
}
