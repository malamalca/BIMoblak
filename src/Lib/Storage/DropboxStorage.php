<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\Location;
use App\Lib\StorageException;
use Cake\Core\Configure;
use Cake\Log\Log;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Dropbox files of one connected account, including its team space. Paths start at the root of the namespace.
 * Dropbox ignores case in paths and creates missing parent folders on its own.
 */
final class DropboxStorage implements StorageInterface
{
    use ThrottledRequestsTrait;

    public const string API = 'https://api.dropboxapi.com';

    public const string APP_KEY = '/^[a-z0-9]{8,64}$/iD';

    private const string CONTENT = 'https://content.dropboxapi.com';

    /**
     * Every part except the last must be a multiple of 4 MiB.
     */
    private const int PART = 8 * 1024 * 1024;

    private string $token = '';
    private int $expires = 0;

    /**
     * Use verified HTTPS, because requests carry the permanent token and the access token.
     */
    public function __construct(private StorageSettings $settings, ?HttpClientInterface $http = null)
    {
        $this->http = $http ?? Configure::read('Cde.http') ?? HttpClient::create();
        if (
            !preg_match(self::APP_KEY, $settings->account) || $settings->password === '' ||
            !ctype_digit($settings->tenant)
        ) {
            throw new StorageException(__('Connect the Dropbox account in the storage settings.'));
        }
    }

    /**
     * The namespace is the same for every app and token, so a new connection to the same files keeps the projects.
     */
    public static function server(StorageSettings $settings): string
    {
        return 'https://www.dropbox.com/' . $settings->tenant;
    }

    /**
     * @inheritDoc
     */
    public function rewrites(string $path): bool
    {
        return false;
    }

    /**
     * The sign-in happens with the first request. Only translate the connection errors that the operation did not handle.
     */
    public function run(callable $operation): mixed
    {
        try {
            return $operation($this);
        } catch (ExceptionInterface $e) {
            // Messages name the endpoint only. Tokens and paths travel in headers and bodies.
            Log::error(sprintf('Dropbox request failed: %s: %s', $e::class, $e->getMessage()));

            throw new StorageException(__('Dropbox is unavailable. Try again later.'), 0, $e);
        }
    }

    /**
     * Get a short-lived token. It stays in memory and is replaced before it expires in a long operation.
     */
    private function token(): string
    {
        if ($this->expires < time()) {
            $response = $this->send('POST', self::API . '/oauth2/token', ['body' => [
                'grant_type' => 'refresh_token', 'refresh_token' => $this->settings->password,
                'client_id' => $this->settings->account,
            ]]);
            $status = $response->getStatusCode();
            $data = $status >= 500 || $status === 429 || $status === 200 ? $response->toArray() : [];
            if (!is_string($data['access_token'] ?? null) || !is_int($data['expires_in'] ?? null)) {
                throw new StorageException(__('Dropbox sign-in failed. Connect the account again.'));
            }
            $this->token = $data['access_token'];
            $this->expires = time() + $data['expires_in'] - 300;
        }

        return $this->token;
    }

    /**
     * Call one endpoint. File content travels in the body and moves the argument to a header.
     */
    private function call(string $endpoint, array $argument, ?string $content = null): ResponseInterface
    {
        // Other than ASCII characters are escaped, as a header requires. Names never hold a control character.
        $json = json_encode($argument, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        // Paths start in the connected namespace. Dropbox refuses the request if the account left that team.
        $root = ['.tag' => 'root', 'root' => $this->settings->tenant];
        $headers = ['Dropbox-API-Path-Root' => json_encode($root, JSON_THROW_ON_ERROR)];
        $headers += $content === null ? ['Content-Type' => 'application/json']
            : ['Content-Type' => 'application/octet-stream', 'Dropbox-API-Arg' => $json];
        $response = $this->send('POST', ($content === null ? self::API : self::CONTENT) . '/2/files/' . $endpoint, [
            'auth_bearer' => $this->token(), 'headers' => $headers, 'body' => $content ?? $json,
        ]);
        $status = $response->getStatusCode();
        if ($status === 200) {
            return $response;
        }
        if ($status === 429 || $status >= 500) {
            // Throws an HTTP client exception, so that an outage is not taken for a refused file.
            $response->getHeaders();
        }
        $this->refuse($status, $status === 409 ? $response->getContent(false) : '');
    }

    /**
     * Translate the refusals that callers recognize. Dropbox nests the reasons, such as path/conflict/file.
     */
    private function refuse(int $status, string $body): never
    {
        $reasons = [];
        $data = json_decode($body, true);
        if (is_array($data) && is_array($data['error'] ?? null)) {
            array_walk_recursive($data['error'], static function (mixed $value, int|string $key) use (&$reasons): void {
                if ($key === '.tag' && is_string($value) && preg_match('/^\w{1,64}$/D', $value)) {
                    $reasons[] = $value;
                }
            });
        }
        // An expired upload session is not a missing path.
        $path = in_array($reasons[0] ?? '', ['path', 'path_lookup', 'from_lookup'], true);
        if ($path && in_array('not_found', $reasons, true)) {
            throw new PathNotFoundException(__('Dropbox could not find the path ({0}).', $status), $status);
        }
        if (in_array('conflict', $reasons, true)) {
            throw new FileExistsException(__('A file already exists at the destination.'), $status);
        }
        throw new StorageException(match (true) {
            in_array('insufficient_space', $reasons, true) => __('Dropbox has no free space for this file.'),
            in_array('no_write_permission', $reasons, true), in_array($status, [401, 403], true) =>
                __('Dropbox refused access. Check the app permissions and connect the account again.'),
            $status === 422 => __('The Dropbox team space changed. Connect the account again.'),
            in_array('too_many_write_operations', $reasons, true) => __('Dropbox is unavailable. Try again later.'),
            default => __('Dropbox failed ({0}).', implode('/', [$status, ...$reasons])),
        }, $status);
    }

    /**
     * Read one entry. The root of the namespace has no metadata.
     */
    private function entry(string $path): array
    {
        return $this->call('get_metadata', ['path' => $path])->toArray();
    }

    /**
     * Require an existing folder.
     */
    private function requireFolder(string $path): void
    {
        if ($path !== '' && $path !== '/' && ($this->entry($path)['.tag'] ?? null) !== 'folder') {
            throw new FileExistsException(__('A file already exists at the destination.'));
        }
    }

    /**
     * Check a name before the transfer. The upload itself refuses a name that was taken in between.
     */
    private function checkFree(string $path): void
    {
        try {
            $this->entry($path);
        } catch (PathNotFoundException) {
            return;
        }

        throw new FileExistsException(__('A file already exists at the destination.'));
    }

    /**
     * Read the direct children, including hidden ones. Later pages can correct earlier ones, so read all of them first.
     *
     * @return array<string, array>
     */
    private function children(string $folder): array
    {
        $children = $seen = [];
        $data = $this->call('list_folder', ['path' => $folder === '/' ? '' : $folder, 'limit' => 2000])->toArray();
        while (true) {
            $cursor = $data['cursor'] ?? null;
            $more = $data['has_more'] ?? null;
            if (!is_array($data['entries'] ?? null) || !is_bool($more) || !is_string($cursor)) {
                throw new StorageException(__('Incomplete Dropbox listing. Try again.'));
            }
            foreach ($data['entries'] as $entry) {
                $name = $entry['name'] ?? null;
                if (!is_string($name) || $name === '' || str_contains($name, '/')) {
                    throw new StorageException(__('Unexpected Dropbox entry.'));
                }
                $key = mb_strtolower($name);
                unset($children[$key]);
                if (($entry['.tag'] ?? null) !== 'deleted') {
                    $children[$key] = $entry;
                }
            }
            if (!$more) {
                return $children;
            }
            if (isset($seen[$cursor])) {
                throw new StorageException(__('Incomplete Dropbox listing. Try again.'));
            }
            $seen[$cursor] = true;
            $data = $this->call('list_folder/continue', ['cursor' => $cursor])->toArray();
        }
    }

    /**
     * @return array{int|null, int|null}
     */
    private function version(array $entry): array
    {
        $size = $entry['size'] ?? null;
        $time = strtotime((string)($entry['server_modified'] ?? ''));

        return [is_int($size) ? $size : null, $time === false ? null : $time];
    }

    /**
     * Online documents have no file to download. Leave them out.
     *
     * @return iterable<\App\Lib\Storage\StorageItem>
     */
    public function listing(string $folder, bool $foldersOnly = false): iterable
    {
        foreach ($this->children($folder) as $entry) {
            $name = $entry['name'];
            if (($entry['is_downloadable'] ?? true) === false || !Location::validName($name)) {
                continue;
            }
            $tag = $entry['.tag'] ?? null;
            if ($tag !== 'folder' && $tag !== 'file') {
                throw new StorageException(__('Unexpected Dropbox entry.'));
            }
            $path = rtrim($folder, '/') . '/' . $name;
            if ($tag === 'folder') {
                yield new StorageItem($name, $path, true);
            } elseif (!$foldersOnly) {
                yield new StorageItem($name, $path, false, ...$this->version($entry));
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function metadata(string $path): array
    {
        return $this->file($this->entry($path));
    }

    /**
     * Read the version of a nonempty file.
     *
     * @return array{int, int}
     */
    private function file(array $entry): array
    {
        [$size, $mtime] = $this->version($entry);
        if (($entry['.tag'] ?? null) !== 'file' || !$size || $mtime === null) {
            throw new StorageException(__('Missing file size or modification time.'));
        }

        return [$size, $mtime];
    }

    /**
     * Refuse a stale selection or an edit during a transfer.
     *
     * @return string Revision of the checked file.
     */
    private function checkFile(string $path, int $size, int $mtime): string
    {
        $entry = $this->entry($path);
        if ($this->file($entry) !== [$size, $mtime]) {
            throw new StorageException(__('The working file changed. Refresh and try again.'));
        }

        return (string)($entry['rev'] ?? '');
    }

    /**
     * Dropbox would create a missing parent, so check it first.
     */
    public function createFolder(string $parent, string $name): void
    {
        $this->requireFolder($parent);
        $this->call('create_folder_v2', ['path' => rtrim($parent, '/') . '/' . $name, 'autorename' => false]);
    }

    /**
     * The top folder must already exist, so a removed share cannot start a second, empty tree.
     */
    public function createFolders(array $paths): void
    {
        foreach ($paths as $path) {
            if (substr_count($path, '/') < 2) {
                $this->requireFolder($path);
                continue;
            }
            try {
                $this->createFolder(dirname($path), basename($path));
            } catch (FileExistsException) {
                $this->requireFolder($path);
            } catch (PathNotFoundException) {
                $this->createFolders([dirname($path)]);
                $this->createFolder(dirname($path), basename($path));
            }
        }
    }

    /**
     * Dropbox deletes a folder with everything in it. Check the unfiltered content right before the request.
     * A file that arrives in between ends in the deleted files of the account.
     */
    public function removeEmptyFolder(string $path): void
    {
        try {
            if (($this->entry($path)['.tag'] ?? null) === 'folder' && !$this->children($path)) {
                $this->call('delete_v2', ['path' => $path]);
            }
        } catch (PathNotFoundException) {
            return;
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
        $size = (fstat($stream)['size'] ?? 0) - (int)ftell($stream);
        if ($size <= 0) {
            throw new StorageException(__('Could not open the uploaded file.'));
        }
        if ($parents) {
            $this->createFolders([$folder]);
        } else {
            $this->requireFolder($folder);
        }
        $path = $folder . '/' . $name;
        if (!$replace) {
            $this->checkFree($path);
        }
        // Without the strict check, a file with the same content would count as uploaded.
        $commit = [
            'path' => $path, 'mode' => $replace ? 'overwrite' : 'add', 'autorename' => false,
            'strict_conflict' => !$replace,
        ];
        $file = $size <= self::PART
            ? $this->call('upload', $commit, $this->part($stream, $size))->toArray()
            : $this->uploadParts($stream, $size, $commit);
        if (($file['name'] ?? null) !== $name || ($file['size'] ?? null) !== $size) {
            throw new StorageException(__('Dropbox did not confirm the upload. Refresh and check the file.'));
        }
    }

    /**
     * Send the parts in order. The file appears only after the last request. Dropbox discards an unfinished upload.
     *
     * @param resource $stream
     */
    private function uploadParts($stream, int $size, array $commit): array
    {
        $first = $this->call('upload_session/start', ['close' => false], $this->part($stream, self::PART))->toArray();
        $session = $first['session_id'] ?? null;
        if (!is_string($session) || $session === '') {
            throw new StorageException(__('Unexpected Dropbox entry.'));
        }
        for ($offset = self::PART; $offset < $size; $offset += $length) {
            $length = min(self::PART, $size - $offset);
            $this->call('upload_session/append_v2', [
                'cursor' => ['session_id' => $session, 'offset' => $offset], 'close' => $offset + $length === $size,
            ], $this->part($stream, $length));
        }

        return $this->call('upload_session/finish', [
            'cursor' => ['session_id' => $session, 'offset' => $size], 'commit' => $commit,
        ], '')->toArray();
    }

    /**
     * @param resource $stream
     */
    private function part($stream, int $length): string
    {
        $bytes = stream_get_contents($stream, $length);
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new StorageException(__('Could not open the uploaded file.'));
        }

        return $bytes;
    }

    /**
     * @inheritDoc
     */
    public function download(string $path, int $size, ?int $mtime)
    {
        if ($mtime !== null) {
            $this->checkFile($path, $size, $mtime);
        }
        $stream = FileTransfer::receive($this->http, $this->call('download', ['path' => $path], ''), $size);
        if ($mtime !== null) {
            $this->checkFile($path, $size, $mtime);
        }

        return $stream;
    }

    /**
     * @inheritDoc
     */
    public function moveFile(string $source, string $destination, int $size, int $mtime): void
    {
        $this->checkFile($source, $size, $mtime);
        $name = basename($source);
        try {
            $this->requireFolder($destination);
        } catch (PathNotFoundException) {
            $this->createFolders([$destination]);
        }
        $moved = $this->call('move_v2', [
            'from_path' => $source, 'to_path' => $destination . '/' . $name, 'autorename' => false,
        ])->toArray()['metadata'] ?? null;
        if (($moved['name'] ?? null) !== $name || ($moved['size'] ?? null) !== $size) {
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
        $entries = array_values($this->children($folder));
        if (count($entries) === 1 && $entries[0]['name'] === basename($path) && $entries[0]['.tag'] === 'file') {
            // Another version that arrived in between has another revision and stays.
            $this->call('delete_v2', ['path' => $path, 'parent_rev' => (string)($entries[0]['rev'] ?? '')]);
        }
        $this->removeEmptyFolder($folder);
    }
}
