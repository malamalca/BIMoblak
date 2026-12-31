<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\Location;
use App\Lib\StorageException;
use Cake\Core\Configure;
use Cake\Log\Log;
use Dom\Element;
use Dom\XMLDocument;
use DOMException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Nextcloud files over WebDAV. Paths start in the files of the service account, including folders shared with it.
 */
final class NextcloudStorage implements StorageInterface
{
    private const string PROPERTIES = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop>' .
        '<d:resourcetype/><d:getcontentlength/><d:getlastmodified/></d:prop></d:propfind>';

    private HttpClientInterface $http;

    /**
     * Use verified HTTPS, because every request carries the app password.
     */
    public function __construct(private StorageSettings $settings, ?HttpClientInterface $http = null)
    {
        $this->http = $http ?? Configure::read('Cde.http') ?? HttpClient::create();
        if (!$settings->valid()) {
            throw new StorageException(__('Check the Nextcloud HTTPS URL, account and app password.'));
        }
    }

    /**
     * The account is part of the location, because the same path means another folder for another account.
     */
    public static function server(StorageSettings $settings): string
    {
        return $settings->url . '/remote.php/dav/files/' . rawurlencode($settings->account);
    }

    /**
     * @inheritDoc
     */
    public function rewrites(string $path): bool
    {
        return false;
    }

    /**
     * WebDAV has no session. Only translate the connection errors that the operation did not handle.
     */
    public function run(callable $operation): mixed
    {
        try {
            return $operation($this);
        } catch (ExceptionInterface $e) {
            // The message can name the file. Never log the request, it holds the app password.
            Log::error(sprintf('Nextcloud request failed: %s: %s', $e::class, $e->getMessage()));

            throw new StorageException(__('Nextcloud is unavailable. Try again later.'), 0, $e);
        }
    }

    /**
     * Encode every path component, so a file name can never change the address.
     */
    private function url(string $path): string
    {
        return self::server($this->settings) . implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }

    /**
     * Send one request and translate the refusals that callers recognize.
     */
    private function request(string $method, string $path, array $options = []): ResponseInterface
    {
        $response = $this->http->request($method, $this->url($path), $options + [
            'auth_basic' => [$this->settings->account, $this->settings->password],
            'max_redirects' => 0,
            'timeout' => 45,
            'buffer' => false,
        ]);
        $status = $response->getStatusCode();
        if ($status < 300) {
            return $response;
        }
        if ($status >= 500 && $status !== 507) {
            // Throws an HTTP client exception, so that an outage or maintenance is not taken for a refused file.
            $response->getHeaders();
        }
        if ($status === 404 || $status === 409) {
            // A conflict means that the parent folder is missing.
            throw new PathNotFoundException(__('Nextcloud could not find the path ({0}).', $status), $status);
        }
        if ($status === 412 || ($status === 405 && $method === 'MKCOL')) {
            throw new FileExistsException(__('A file already exists at the destination.'), $status);
        }
        throw new StorageException(match ($status) {
            401, 403 => __('Nextcloud refused access. Check the service account and folder permissions.'),
            423 => __('The file is locked in Nextcloud. Try again later.'),
            507 => __('Nextcloud has no free space for this file.'),
            default => __('Nextcloud failed ({0}).', $status),
        }, $status);
    }

    /**
     * Read the requested entry first and then its direct children, including hidden ones.
     *
     * @return non-empty-list<\App\Lib\Storage\StorageItem>
     */
    private function entries(string $path, bool $children): array
    {
        $response = $this->request('PROPFIND', $path, [
            'headers' => ['Depth' => $children ? '1' : '0', 'Content-Type' => 'application/xml; charset=utf-8'],
            'body' => self::PROPERTIES,
        ]);
        try {
            $document = XMLDocument::createFromString($response->getContent(), LIBXML_NONET | LIBXML_NOERROR);
        } catch (DOMException $e) {
            throw new StorageException(__('Incomplete Nextcloud listing. Try again.'), 0, $e);
        }
        $items = [];
        $prefix = null;
        foreach ($document->getElementsByTagNameNS('DAV:', 'response') as $entry) {
            $href = (string)$entry->getElementsByTagNameNS('DAV:', 'href')->item(0)?->textContent;
            $location = rtrim(rawurldecode((string)preg_replace('~^https?://[^/]+~i', '', $href)), '/');
            if ($prefix === null) {
                // Nextcloud can write the account name differently. Compare only the path in its files.
                $valid = str_ends_with($location, $path);
                $prefix = $location . '/';
                $items[$path] = $this->item($entry, basename($path), $path);
            } else {
                $name = substr($location, strlen($prefix));
                $child = $path . '/' . $name;
                $valid = str_starts_with($location, $prefix) && $name !== '' && !str_contains($name, '/') &&
                    !isset($items[$child]);
                $items[$child] = $this->item($entry, $name, $child);
            }
            if (!$valid) {
                throw new StorageException(__('Unexpected Nextcloud entry.'));
            }
        }
        if (!$items || ($children && !$items[$path]->isFolder)) {
            throw new StorageException(__('Incomplete Nextcloud listing. Try again.'));
        }

        return array_values($items);
    }

    /**
     * Use only properties that the server reports as found. An entry without a type must not look like a file.
     */
    private function item(Element $entry, string $name, string $path): StorageItem
    {
        $values = [];
        foreach ($entry->getElementsByTagNameNS('DAV:', 'propstat') as $group) {
            $status = (string)$group->getElementsByTagNameNS('DAV:', 'status')->item(0)?->textContent;
            if (!preg_match('~^HTTP/\S+ 200\b~', $status)) {
                continue;
            }
            foreach (['resourcetype', 'getcontentlength', 'getlastmodified'] as $property) {
                $values[$property] ??= $group->getElementsByTagNameNS('DAV:', $property)->item(0);
            }
        }
        $type = $values['resourcetype'] ?? throw new StorageException(__('Unexpected Nextcloud entry.'));
        $size = (string)($values['getcontentlength'] ?? null)?->textContent;
        $time = strtotime((string)($values['getlastmodified'] ?? null)?->textContent);

        return new StorageItem(
            $name,
            $path,
            $type->getElementsByTagNameNS('DAV:', 'collection')->length > 0,
            ctype_digit($size) ? (int)$size : null,
            $time === false ? null : $time,
        );
    }

    /**
     * WebDAV returns a folder in one response. A cut or foreign response fails as a whole.
     *
     * @return iterable<\App\Lib\Storage\StorageItem>
     */
    public function listing(string $folder, bool $foldersOnly = false): iterable
    {
        foreach (array_slice($this->entries($folder, true), 1) as $item) {
            if (Location::validName($item->name) && (!$foldersOnly || $item->isFolder)) {
                yield $item;
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function metadata(string $path): array
    {
        [$item] = $this->entries($path, false);
        if ($item->isFolder || !$item->size || $item->mtime === null) {
            throw new StorageException(__('Missing file size or modification time.'));
        }

        return [$item->size, $item->mtime];
    }

    /**
     * Refuse a stale selection or an edit during a transfer.
     */
    private function checkFile(string $path, int $size, int $mtime): void
    {
        if ($this->metadata($path) !== [$size, $mtime]) {
            throw new StorageException(__('The working file changed. Refresh and try again.'));
        }
    }

    /**
     * @inheritDoc
     */
    public function createFolder(string $parent, string $name): void
    {
        $this->request('MKCOL', $parent . '/' . $name);
    }

    /**
     * Never create a missing top folder. A revoked share or a wrong root would otherwise start a second, empty tree.
     */
    public function createFolders(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                $this->request('MKCOL', $path);
            } catch (FileExistsException $e) {
                if (!$this->entries($path, false)[0]->isFolder) {
                    throw $e;
                }
            } catch (PathNotFoundException $e) {
                if (substr_count($path, '/') < 3) {
                    throw $e;
                }
                $this->createFolders([dirname($path)]);
                $this->request('MKCOL', $path);
            }
        }
    }

    /**
     * WebDAV deletes a folder with everything in it. Check the unfiltered content right before the request.
     * A file that arrives in between ends in the trash of the service account.
     */
    public function removeEmptyFolder(string $path): void
    {
        try {
            if (count($this->entries($path, true)) === 1) {
                $this->request('DELETE', $path);
            }
        } catch (PathNotFoundException) {
            return;
        }
    }

    /**
     * Send the length, because Nextcloud can recognize an interrupted upload only by comparing it.
     *
     * @param resource $stream
     */
    public function uploadStream(
        string $folder,
        string $name,
        $stream,
        bool $parents = false,
        bool $replace = false,
    ): void {
        $size = (fstat($stream)['size'] ?? 0) - (int)ftell($stream);
        if ($size <= 0) {
            throw new StorageException(__('Could not open the uploaded file.'));
        }
        if ($parents) {
            $this->createFolders([$folder]);
        }
        $this->request('PUT', $folder . '/' . $name, [
            'headers' => [
                'Content-Length' => (string)$size, 'Content-Type' => 'application/octet-stream',
                // An existing name must be an error. Without this header WebDAV replaces the file.
                ...($replace ? [] : ['If-None-Match' => '*']),
            ],
            'body' => $stream,
        ]);
    }

    /**
     * @inheritDoc
     */
    public function download(string $path, int $size, ?int $mtime)
    {
        if ($mtime !== null) {
            $this->checkFile($path, $size, $mtime);
        }
        $stream = FileTransfer::receive($this->http, $this->request('GET', $path), $size);
        if ($mtime !== null) {
            $this->checkFile($path, $size, $mtime);
        }

        return $stream;
    }

    /**
     * Create the destination folder only when the server reports that it is missing.
     */
    public function moveFile(string $source, string $destination, int $size, int $mtime): void
    {
        $this->checkFile($source, $size, $mtime);
        $target = $destination . '/' . basename($source);
        $options = ['headers' => ['Destination' => $this->url($target), 'Overwrite' => 'F']];
        try {
            $this->request('MOVE', $source, $options);
        } catch (PathNotFoundException $e) {
            if ($e->getCode() !== 409) {
                throw $e;
            }
            $this->createFolders([$destination]);
            $this->request('MOVE', $source, $options);
        }
        if ($this->metadata($target)[0] !== $size) {
            throw new StorageException(__('Move not confirmed. Refresh WIP and Trash.'));
        }
    }

    /**
     * @inheritDoc
     */
    public function discardStaged(string $path): void
    {
        $folder = dirname($path);
        if (!preg_match(self::STAGING, $folder)) {
            throw new StorageException(__('Invalid revision path.'));
        }
        if (array_column(array_slice($this->entries($folder, true), 1), 'path') === [$path]) {
            $this->request('DELETE', $path);
        }
        $this->removeEmptyFolder($folder);
    }
}
