<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\Location;
use App\Lib\StorageException;
use Cake\ORM\TableRegistry;

/**
 * Open the storage server that a company selected in its settings.
 */
final class StorageProvider
{
    /**
     * @var array<string, class-string<\App\Lib\Storage\StorageInterface>>
     */
    private const array PROVIDERS = [
        'connector' => ConnectorStorage::class,
        'synology' => SynologyStorage::class,
        'nextcloud' => NextcloudStorage::class,
        'sharepoint' => SharePointStorage::class,
        'dropbox' => DropboxStorage::class,
        'googledrive' => GoogleDriveStorage::class,
        's3' => S3Storage::class,
    ];

    /**
     * Accept only a known provider from a form.
     */
    public static function exists(string $provider): bool
    {
        return isset(self::PROVIDERS[$provider]);
    }

    /**
     * @return class-string<\App\Lib\Storage\StorageInterface>
     */
    private static function resolve(StorageSettings $settings): string
    {
        return self::PROVIDERS[$settings->provider] ?? throw new StorageException(__('Unknown storage provider.'));
    }

    /**
     * Read the saved settings of a company.
     */
    public static function settings(string $companyId): StorageSettings
    {
        /** @var \App\Model\Table\CompanyStoragesTable $table */
        $table = TableRegistry::getTableLocator()->get('CompanyStorages');

        return $table->required($companyId);
    }

    /**
     * Check the settings without connecting to the server.
     */
    public static function create(StorageSettings $settings): StorageInterface
    {
        return new (self::resolve($settings))($settings);
    }

    /**
     * Run one operation on the server of a company in its own session.
     *
     * @param callable(\App\Lib\Storage\StorageInterface): mixed $operation
     */
    public static function run(string $companyId, callable $operation): mixed
    {
        return self::create(self::settings($companyId))->run($operation);
    }

    /**
     * Sign in and read the company folder before new settings replace the saved ones.
     */
    public static function check(string $companyId, StorageSettings $settings): void
    {
        $fs = self::create($settings);
        $root = (new Location($companyId, $settings))->root;
        try {
            $fs->run(static function (StorageInterface $fs) use ($root): void {
                foreach ($fs->listing($root, true) as $item) {
                    break;
                }
            });
        } catch (PathNotFoundException $e) {
            throw new StorageException(__('The company folder {0} does not exist.', $root), 0, $e);
        }
    }

    /**
     * Identify the server without connecting to it. This also works without a password.
     */
    public static function server(StorageSettings $settings): string
    {
        return self::resolve($settings)::server($settings);
    }

    /**
     * Only the scheduled DSM task can turn project roles into folder permissions.
     */
    public static function supportsSmb(string $companyId): bool
    {
        try {
            return self::settings($companyId)->provider === 'synology';
        } catch (StorageException) {
            return false;
        }
    }
}
