<?php
declare(strict_types=1);

namespace App\Lib;

use App\Lib\Storage\StorageProvider;
use App\Lib\Storage\StorageSettings;
use Cake\Datasource\EntityInterface;
use Cake\ORM\TableRegistry;
use Cake\Utility\Text;

final readonly class Location
{
    public string $root;
    private string $yearPattern;

    public StorageSettings $settings;

    /**
     * Resolve the shared folder assigned to this company. New settings are checked before they are saved.
     */
    public function __construct(string $companyId, ?StorageSettings $settings = null)
    {
        $this->settings = $settings ?? StorageProvider::settings($companyId);
        $template = '{{year}}';
        $path = trim($this->settings->root, '/');
        $separator = strrpos($path, '/');
        if ($separator !== false && str_contains(substr($path, $separator + 1), '{{year}}')) {
            $template = substr($path, $separator + 1);
            $path = substr($path, 0, $separator);
        }
        if (
            !self::validPath($path) || str_contains($path, '{{year}}') ||
            substr_count($template, '{{year}}') !== 1 || !self::validName($template)
        ) {
            throw new StorageException(__('Configure a storage folder for this company.'));
        }
        // A shared or nested root would reveal another company's folders during discovery.
        $current = mb_strtolower($path) . '/';
        /** @var \App\Model\Table\CompanyStoragesTable $table */
        $table = TableRegistry::getTableLocator()->get('CompanyStorages');
        foreach ($table->otherRoots($companyId, $this->settings) as $other) {
            $parent = preg_replace('~/[^/]*{{year}}[^/]*$~i', '', trim($other, '/'));
            $parent = mb_strtolower($parent) . '/';
            if (str_starts_with($current, $parent) || str_starts_with($parent, $current)) {
                throw new StorageException('Podjetji ne smeta uporabljati skupnih ali gnezdenih korenskih map.');
            }
        }
        $this->root = '/' . $path;
        [$before, $after] = explode('{{year}}', $template);
        $this->yearPattern = '/^' . preg_quote($before, '/') . '[0-9]{4}' . preg_quote($after, '/') . '$/D';
    }

    /**
     * Plain years are recognized even when a company also uses a custom naming pattern.
     */
    public function isYearFolder(string $name): bool
    {
        return (bool)preg_match('/^[0-9]{4}$/D', $name) || (bool)preg_match($this->yearPattern, $name);
    }

    /**
     * Stored paths survive template changes. Only discovery depends on the current template.
     */
    public static function validProjectFolder(string $folder): bool
    {
        return substr_count($folder, '/') <= 1 && mb_strlen($folder) <= 255 && self::validPath($folder);
    }

    /**
     * Keep project numbers readable and reserve one NAS path component for the full name.
     */
    public static function projectSlug(string $number, string $title): string
    {
        $name = preg_replace('/[^\p{L}\p{M}\p{N}_-]+/u', '_', $number . '_' . $title);
        $ascii = Text::transliterate((string)$name, 'Any-Latin; Latin-ASCII');
        $slug = trim((string)preg_replace('/[^a-zA-Z0-9-]+/', '_', $ascii), '_');
        $slug = rtrim(substr($slug, 0, 255), '_');
        if (!preg_match('/[a-zA-Z0-9]/', $slug)) {
            throw new StorageException(__('Check the project number and title.'));
        }

        return $slug;
    }

    /**
     * Allow one visible path component and exclude NAS system entries.
     */
    public static function validName(string $name): bool
    {
        return $name !== '' && $name === trim($name) && !str_ends_with($name, '.') &&
            !str_starts_with($name, '.') && !str_starts_with($name, '#') &&
            !str_starts_with($name, '@') && !str_starts_with($name, '~') &&
            strlen($name) <= 255 && !preg_match('/[\x00-\x1f\x7f"<>:|?*\/\\\\]/', $name);
    }

    /**
     * Check each component of a relative path.
     */
    public static function validPath(string $path): bool
    {
        return array_all(explode('/', $path), self::validName(...));
    }

    /**
     * Identify the storage server of this company.
     */
    public function server(): string
    {
        return $this->settings->server();
    }

    /**
     * Prevent two projects from linking the same File Station directory.
     */
    public function key(string $folder): string
    {
        return self::locationKey($this->server() . $this->root . '/' . $folder);
    }

    /**
     * S3 keys and Google Drive IDs and paths are case-sensitive.
     */
    public static function locationKey(string $location): string
    {
        $exact = str_starts_with($location, 's3+https://') ||
            str_starts_with($location, 'https://drive.google.com/drive/folders/');

        return hash('sha256', $exact ? $location : mb_strtolower($location));
    }

    /**
     * Refuse to redirect an existing register to a new share after a configuration change.
     */
    public function project(EntityInterface $space): string
    {
        if (!self::validProjectFolder($space->folder) || $space->location_key !== $this->key($space->folder)) {
            throw new StorageException(__('Check the project folder configuration.'));
        }

        return $this->root . '/' . $space->folder;
    }
}
