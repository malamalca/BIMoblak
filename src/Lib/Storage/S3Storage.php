<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\Location;
use App\Lib\StorageException;
use Cake\Log\Log;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * S3-compatible buckets. Paths are relative to the bucket, never to the endpoint.
 */
final class S3Storage implements StorageInterface
{
    private S3Requests $api;

    /**
     * @inheritDoc
     */
    public function __construct(private StorageSettings $settings, ?HttpClientInterface $http = null)
    {
        $this->api = new S3Requests($settings, $http);
    }

    /**
     * Key rotation, signing region and addressing style do not change the location of the bucket.
     */
    public static function server(StorageSettings $settings): string
    {
        $bucket = explode('/', $settings->tenant)[1] ?? '';

        return 's3+' . strtolower($settings->url) . '/' . $bucket;
    }

    /**
     * @inheritDoc
     */
    public function rewrites(string $path): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function run(callable $operation): mixed
    {
        try {
            return $operation($this);
        } catch (ExceptionInterface $e) {
            // The message can name the file. Never log the request, its headers hold the signature.
            Log::error(sprintf('S3 request failed: %s: %s', $e::class, $e->getMessage()));

            throw new StorageException(__('S3 is unavailable. Try again later.'), 0, $e);
        }
    }

    /**
     * A folder exists if its marker or any key below it exists.
     */
    private function page(string $folder, int $limit = 1000, string $token = ''): S3Listing
    {
        $prefix = S3Requests::key($folder . '/');
        $query = ['list-type' => 2, 'prefix' => $prefix, 'delimiter' => '/', 'max-keys' => $limit];
        if ($token !== '') {
            $query['continuation-token'] = $token;
        }
        $response = $this->api->request('GET', '', [], $query);

        return new S3Listing($response->getContent(), $prefix);
    }

    /**
     * Read every page before returning entries. S3 permits a file and directory of the same name, CDE does not.
     *
     * @return iterable<\App\Lib\Storage\StorageItem>
     */
    public function listing(string $folder, bool $foldersOnly = false): iterable
    {
        $items = $tokens = [];
        $token = '';
        do {
            $page = $this->page($folder, 1000, $token);
            foreach ($page->items as $item) {
                if (isset($items[$item->name])) {
                    throw new StorageException(__('Unexpected storage entry.'));
                }
                $items[$item->name] = $item;
            }
            $token = $page->next;
            if (isset($tokens[$token])) {
                throw new StorageException(__('Incomplete S3 listing. Try again.'));
            }
            $tokens[$token] = true;
        } while ($token !== '');
        if (!$items) {
            throw new PathNotFoundException(__('S3 could not find the file or folder.'));
        }
        foreach ($items as $item) {
            if (Location::validName($item->name) && (!$foldersOnly || $item->isFolder)) {
                yield $item;
            }
        }
    }

    /**
     * @return array{int, int, string}
     */
    private function head(string $path): array
    {
        $headers = $this->api->request('HEAD', $path)->getHeaders();
        $size = $headers['content-length'][0] ?? '';
        $time = strtotime($headers['last-modified'][0] ?? '');
        $tag = $headers['etag'][0] ?? '';
        if (!ctype_digit($size) || $time === false || !preg_match('/^"[^"\x00-\x1f]+"$/D', $tag)) {
            throw new StorageException(__('Missing file size or modification time.'));
        }

        return [(int)$size, $time, $tag];
    }

    /**
     * @inheritDoc
     */
    public function metadata(string $path): array
    {
        [$size, $mtime] = $this->head($path);
        if (!$size) {
            throw new StorageException(__('Missing file size or modification time.'));
        }

        return [$size, $mtime];
    }

    /**
     * Check both namespaces before writing. A conditional PUT still guards competing file uploads.
     */
    private function requireFreeName(string $path, bool $replace = false): void
    {
        // A 1,024-byte file key cannot have a corresponding folder with a trailing slash.
        if (strlen(S3Requests::key($path)) < 1024 && $this->page($path, 1)->items) {
            throw new FileExistsException(__('A file already exists at the destination.'));
        }
        if (!$replace) {
            $this->requireNoFile($path);
        }
    }

    /**
     * Avoid even attempting to overwrite a known file on services that ignore If-None-Match.
     */
    private function requireNoFile(string $path): void
    {
        try {
            $this->head($path);
        } catch (PathNotFoundException) {
            return;
        }
        throw new FileExistsException(__('A file already exists at the destination.'));
    }

    /**
     * @inheritDoc
     */
    public function createFolder(string $parent, string $name): void
    {
        if (!Location::validName($name) || !$this->page($parent, 1)->items) {
            throw new PathNotFoundException(__('S3 could not find the file or folder.'));
        }
        $path = $parent . '/' . $name;
        $this->requireFreeName($path);
        $this->api->request('PUT', $path . '/', ['If-None-Match' => '*']);
    }

    /**
     * Work back to the nearest existing parent. Never recreate the company's root after losing access.
     */
    public function createFolders(array $paths): void
    {
        $root = preg_replace('~/[^/]*{{year}}[^/]*$~', '', '/' . trim($this->settings->root, '/'));
        $known = [];
        foreach ($paths as $path) {
            $missing = [];
            while (!isset($known[$path]) && !$this->page($path, 1)->items) {
                if ($path === $root || dirname($path) === '/') {
                    throw new PathNotFoundException(__('S3 could not find the file or folder.'));
                }
                $missing[] = $path;
                $path = dirname($path);
            }
            $known[$path] = true;
            foreach (array_reverse($missing) as $child) {
                $this->requireNoFile($child);
                try {
                    $this->api->request('PUT', $child . '/', ['If-None-Match' => '*']);
                } catch (FileExistsException $e) {
                    if (!$this->page($child, 1)->items) {
                        throw $e;
                    }
                }
                $known[$child] = true;
            }
        }
    }

    /**
     * Probe the newly created disposable marker in cde check_storage. Some services silently ignore conditions.
     */
    public function checkConditions(string $folder): void
    {
        if (!preg_match('~/_CDE_CHECK_[a-f0-9]{16}$~D', $folder)) {
            throw new StorageException(__('Invalid revision path.'));
        }
        try {
            $this->api->request('PUT', $folder . '/', ['If-None-Match' => '*']);
            throw new StorageException(__('S3 ignores the If-None-Match condition for uploads.'));
        } catch (FileExistsException) {
            // This is the required response for an existing key.
        }
        try {
            $this->api->request('DELETE', $folder . '/', ['If-Match' => '"' . bin2hex(random_bytes(16)) . '"']);
        } catch (StorageException $e) {
            if ($e->getCode() === 412) {
                return;
            }
            throw $e;
        }
        throw new StorageException(__('S3 ignores the If-Match condition for deletion.'));
    }

    /**
     * Only delete a zero-byte folder marker. Hidden or otherwise unusable entries count as content.
     */
    public function removeEmptyFolder(string $path): void
    {
        $page = $this->page($path, 2);
        if ($page->next === '' && array_column($page->items, 'name') === ['']) {
            try {
                [$size, , $tag] = $this->head($path . '/');
                if (!$size) {
                    $this->api->request('DELETE', $path . '/', ['If-Match' => $tag]);
                }
            } catch (PathNotFoundException) {
                return;
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function uploadStream(
        string $folder,
        string $name,
        $stream,
        bool $parents = false,
        bool $replace = false,
    ): void {
        $this->put($folder, $name, $stream, $parents, $replace);
    }

    /**
     * Reuse the hash signed for PUT when checking the destination of a move.
     *
     * @param resource $stream
     */
    private function put(string $folder, string $name, $stream, bool $parents, bool $replace): string
    {
        $size = fstat($stream)['size'] ?? 0;
        if ($size <= 0 || !Location::validName($name) || !rewind($stream)) {
            throw new StorageException(__('Could not open the uploaded file.'));
        }
        if ($parents) {
            $this->createFolders([$folder]);
        } elseif (!$this->page($folder, 1)->items) {
            throw new PathNotFoundException(__('S3 could not find the file or folder.'));
        }
        $path = $folder . '/' . $name;
        $this->requireFreeName($path, $replace);
        $checksum = FileTransfer::checksum($stream, $size);
        $this->api->request('PUT', $path, [
            'Content-Length' => (string)$size,
            'X-Amz-Content-Sha256' => $checksum,
            ...($replace ? [] : ['If-None-Match' => '*']),
        ], [], $stream);

        return $checksum;
    }

    /**
     * @inheritDoc
     */
    public function download(string $path, int $size, ?int $mtime)
    {
        if ($mtime === null) {
            return $this->api->download($path, $size, []);
        }
        $tag = $this->checkedTag($path, $size, $mtime);
        $copy = $this->api->download($path, $size, ['If-Match' => $tag]);
        if ($this->head($path) !== [$size, $mtime, $tag]) {
            fclose($copy);
            throw new StorageException(__('The working file changed. Refresh and try again.'));
        }

        return $copy;
    }

    /**
     * Use the ETag for conditional reads and deletes, even for replacements within the same second.
     */
    private function checkedTag(string $path, int $size, int $mtime): string
    {
        [$bytes, $time, $tag] = $this->head($path);
        if (!$bytes || [$bytes, $time] !== [$size, $mtime]) {
            throw new StorageException(__('The working file changed. Refresh and try again.'));
        }

        return $tag;
    }

    /**
     * S3 has no move. Delete the source only after the copy is confirmed.
     */
    public function moveFile(string $source, string $destination, int $size, int $mtime): void
    {
        $tag = $this->checkedTag($source, $size, $mtime);
        // Some services ignore If-None-Match for a copy. Only the portal writes to protected storage, so nobody else
        // can take the name there. These moves also hold a database lock, which must not wait for a transfer.
        if (!str_contains($destination . '/', '/_CDE_STORAGE/') || !$this->copy($source, $destination, $size, $tag)) {
            $this->transfer($source, $destination, $size, $tag);
        }
        if ($this->head($source) !== [$size, $mtime, $tag]) {
            throw new StorageException(__('Move not confirmed. Refresh WIP and Trash.'));
        }
        // Keep the source folder visible when moving the last object out of a prefix without a marker.
        $parent = dirname($source);
        if (($this->page($parent, 1)->items[0]->name ?? null) !== '') {
            try {
                $this->api->request('PUT', $parent . '/', ['If-None-Match' => '*']);
            } catch (FileExistsException) {
                // A concurrent move already preserved the marker.
            }
        }
        $this->api->request('DELETE', $source, ['If-Match' => $tag]);
    }

    /**
     * Copy the checked version on the server.
     *
     * @return bool False if the service does not offer this operation.
     */
    private function copy(string $source, string $destination, int $size, string $tag): bool
    {
        $target = $destination . '/' . basename($source);
        $this->createFolders([$destination]);
        $this->requireFreeName($target);
        try {
            if (!$this->api->copy($source, $target, $tag)) {
                return false;
            }
        } catch (FileExistsException) {
            // The same status means a taken name or a changed source.
            $this->requireNoFile($target);

            throw new StorageException(__('The working file changed. Refresh and try again.'), 412);
        }
        if ($this->head($target)[0] !== $size) {
            throw new StorageException(__('Move not confirmed. Refresh WIP and Trash.'));
        }

        return true;
    }

    /**
     * Use a conditional upload where other users can write too, and verify the bytes of the copy.
     */
    private function transfer(string $source, string $destination, int $size, string $tag): void
    {
        $name = basename($source);
        $stream = $this->api->download($source, $size, ['If-Match' => $tag]);
        try {
            $checksum = $this->put($destination, $name, $stream, true, false);
        } finally {
            fclose($stream);
        }
        $copy = $this->download($destination . '/' . $name, $size, null);
        try {
            if (FileTransfer::checksum($copy, $size) !== $checksum) {
                throw new StorageException(__('Move not confirmed. Refresh WIP and Trash.'));
            }
        } finally {
            fclose($copy);
        }
    }

    /**
     * @inheritDoc
     */
    public function discardStaged(string $path): void
    {
        $folder = dirname($path);
        if (!preg_match(self::STAGING, $folder) || !Location::validName(basename($path))) {
            throw new StorageException(__('Invalid revision path.'));
        }
        try {
            [, , $tag] = $this->head($path);
            $this->api->request('DELETE', $path, ['If-Match' => $tag]);
        } catch (PathNotFoundException) {
            // A successful move already removed the file.
        }
        $this->removeEmptyFolder($folder);
    }
}
