<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\Location;
use App\Lib\StorageException;
use Cake\Core\Configure;
use Cake\Log\Log;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Google Drive v3. Resolve one path component at a time, never following shortcuts.
 * Drive permits duplicate names. A path must identify exactly one entry before we can use it.
 */
final class GoogleDriveStorage implements StorageInterface
{
    use ThrottledRequestsTrait;

    public const string ID = '/^[A-Za-z0-9_-]{1,240}$/D';

    private const string API = 'https://www.googleapis.com';
    private const string FILES = '/drive/v3/files';
    private const string FOLDER = 'application/vnd.google-apps.folder';
    private const string FIELDS = 'id,name,mimeType,size,modifiedTime,headRevisionId,md5Checksum';
    private const int PART = 8 * 1024 * 1024;

    private GoogleDriveSignIn $signIn;
    private string $token = '';
    private int $expires = 0;
    private string $root;
    private bool $shared;

    /**
     * @var array<string, string> Folder IDs within one operation.
     */
    private array $folders = [];

    /**
     * @inheritDoc
     */
    public function __construct(private StorageSettings $settings, ?HttpClientInterface $http = null)
    {
        $this->http = $http ?? Configure::read('Cde.http') ?? HttpClient::create();
        $this->signIn = new GoogleDriveSignIn($this->http);
        [$type, $id] = array_pad(explode('/', $settings->tenant, 2), 2, '');
        if (
            !in_array($type, ['my', 'shared'], true) || !preg_match(self::ID, $id) || $id === 'root' ||
            $settings->account !== Configure::read('GoogleDrive.clientId') || $settings->password === ''
        ) {
            throw new StorageException(__('Google Drive sign-in failed. Connect the account again.'));
        }
        $this->root = $id;
        $this->shared = $type === 'shared';
    }

    /**
     * The same shared drive has the same root for all of its members.
     */
    public static function server(StorageSettings $settings): string
    {
        return 'https://drive.google.com/drive/folders/' . (explode('/', $settings->tenant, 2)[1] ?? '');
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
            // Messages can name an entry by its ID. Tokens and upload addresses never reach them.
            Log::error(sprintf('Google Drive request failed: %s: %s', $e::class, $e->getMessage()));

            throw new StorageException(__('Google Drive is unavailable. Try again later.'));
        } finally {
            $this->folders = [];
        }
    }

    /**
     * Send credentials only to Google's API. An outage must interrupt a scan.
     */
    private function request(string $method, string $url, array $options = [], int $attempt = 0): ResponseInterface
    {
        if ($this->expires <= time()) {
            [$this->token, $this->expires] = $this->signIn->refresh($this->settings);
        }
        $response = $this->send($method, $url, $options + ['auth_bearer' => $this->token]);
        $status = $response->getStatusCode();
        if (in_array($status, [200, 201], true) || ($method === 'PUT' && $status === 308)) {
            return $response;
        }
        if ($status >= 500) {
            $response->getHeaders();
        }
        if ($status === 404 && $method !== 'PUT') {
            throw new PathNotFoundException(__('Google Drive could not find the path.'), $status);
        }
        $reason = json_decode($response->getContent(false), true)['error']['errors'][0]['reason'] ?? '';
        if (in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded'], true)) {
            // Google also reports its rate limits as a refusal. Such a request was not carried out.
            if ($attempt < 2) {
                $this->backOff($attempt);

                return $this->request($method, $url, $options, $attempt + 1);
            }
            throw new TransportException(__('Google Drive is unavailable. Try again later.'));
        }
        throw new StorageException(match (true) {
            $reason === 'storageQuotaExceeded' => __('Google Drive has no free space for this file.'),
            $status === 401, $status === 403 => __('Google Drive refused access. Check the drive and permissions.'),
            default => __('Google Drive failed ({0}).', $status),
        }, $status);
    }

    /**
     * Read every page before yielding anything. Include hidden files and native documents for conflict and trash checks.
     *
     * @return array<string|int, array>
     */
    private function children(string $parent, ?string $name = null): array
    {
        $q = "'$parent' in parents and trashed = false";
        if ($name !== null) {
            $q .= " and name = '" . addcslashes($name, "\\'") . "'";
        }
        $query = [
            'q' => $q, 'pageSize' => 1000, 'supportsAllDrives' => 'true',
            'fields' => 'nextPageToken,incompleteSearch,files(' . self::FIELDS . ')',
        ];
        if ($this->shared) {
            $query += ['corpora' => 'drive', 'driveId' => $this->root, 'includeItemsFromAllDrives' => 'true'];
        }
        $entries = $seen = [];
        do {
            $page = $this->request('GET', self::API . self::FILES, compact('query'))->toArray();
            $next = $page['nextPageToken'] ?? null;
            if (
                !is_array($page['files'] ?? null) || !array_is_list($page['files']) ||
                ($page['incompleteSearch'] ?? false) !== false ||
                ($next !== null && (!is_string($next) || $next === '' || isset($seen[$next])))
            ) {
                throw new StorageException(__('Incomplete Google Drive listing. Try again.'));
            }
            foreach ($page['files'] as $entry) {
                $key = $entry['name'] ?? null;
                if (
                    !is_string($key) || $key === '' || !is_string($entry['id'] ?? null) ||
                    !preg_match(self::ID, $entry['id']) || !is_string($entry['mimeType'] ?? null) || !$entry['mimeType']
                ) {
                    throw new StorageException(__('Unexpected Google Drive entry.'));
                }
                if ($name !== null && $name !== $key) {
                    continue;
                }
                if (isset($entries[$key])) {
                    throw new StorageException(__('Duplicate name in Google Drive. Rename one of the entries.'));
                }
                $entries[$key] = $entry;
            }
            if ($next !== null) {
                $query['pageToken'] = $next;
                $seen[$next] = true;
            }
        } while ($next !== null);

        return $entries;
    }

    /**
     * Resolve parent IDs and optionally create missing descendants. The top-level folder must already exist.
     */
    private function folder(string $path, bool $create = false): string
    {
        if ($path === '' || $path === '/' || $path === DIRECTORY_SEPARATOR) {
            return $this->root;
        }
        if (!str_starts_with($path, '/') || dirname($path) === $path) {
            throw new StorageException(__('Unexpected storage entry.'));
        }
        if (isset($this->folders[$path])) {
            return $this->folders[$path];
        }
        $parent = $this->folder(dirname($path), $create);
        $name = basename($path);
        $entry = $this->children($parent, $name)[$name] ?? null;
        if (!$entry && $create && $parent !== $this->root) {
            return $this->folders[$path] = $this->makeFolder($parent, $name);
        }
        if (!$entry) {
            throw new PathNotFoundException(__('Google Drive could not find the path.'));
        }
        if ($entry['mimeType'] !== self::FOLDER) {
            throw new FileExistsException(__('A file already exists at the destination.'));
        }

        return $this->folders[$path] = $entry['id'];
    }

    /**
     * Look up a file afresh, including both sides of a download.
     */
    private function entry(string $path): array
    {
        $name = basename($path);

        return $this->children($this->folder(dirname($path)), $name)[$name]
            ?? throw new PathNotFoundException(__('Google Drive could not find the path.'));
    }

    /**
     * Exclude Google-native documents and shortcuts, including shortcuts to files outside the company folder.
     */
    private function binary(array $entry): bool
    {
        return !str_starts_with($entry['mimeType'], 'application/vnd.google-apps.');
    }

    /**
     * @return array{int|null, int|null}
     */
    private function version(array $entry): array
    {
        $size = $entry['size'] ?? null;
        $time = strtotime((string)($entry['modifiedTime'] ?? ''));

        return [is_string($size) && ctype_digit($size) ? (int)$size : null, $time === false ? null : $time];
    }

    /**
     * Identify the stored content. The version field of Drive also counts internal changes, so it cannot be used here.
     *
     * @return array{string, string|null, string|null}
     */
    private function content(array $entry): array
    {
        return [$entry['id'], $entry['headRevisionId'] ?? null, $entry['md5Checksum'] ?? null];
    }

    /**
     * @inheritDoc
     */
    public function listing(string $folder, bool $foldersOnly = false): iterable
    {
        foreach ($this->children($this->folder($folder)) as $entry) {
            $name = $entry['name'];
            if (!Location::validName($name)) {
                continue;
            }
            $path = rtrim($folder, '/') . '/' . $name;
            if ($entry['mimeType'] === self::FOLDER) {
                yield new StorageItem($name, $path, true);
            } elseif (!$foldersOnly && $this->binary($entry)) {
                yield new StorageItem($name, $path, false, ...$this->version($entry));
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function metadata(string $path): array
    {
        $entry = $this->entry($path);
        [$size, $mtime] = $this->version($entry);
        if (!$this->binary($entry) || !$size || $mtime === null) {
            throw new StorageException(__('Missing file size or modification time.'));
        }

        return [$size, $mtime];
    }

    /**
     * Refuse a stale selection or an edit during a transfer.
     */
    private function checked(string $path, int $size, ?int $mtime): array
    {
        $entry = $this->entry($path);
        if (!$this->binary($entry) || ($mtime !== null && $this->version($entry) !== [$size, $mtime])) {
            throw new StorageException(__('The working file changed. Refresh and try again.'));
        }

        return $entry;
    }

    /**
     * @inheritDoc
     */
    public function download(string $path, int $size, ?int $mtime)
    {
        $file = $this->checked($path, $size, $mtime);
        $response = $this->request('GET', self::API . self::FILES . '/' . $file['id'], [
            'query' => ['alt' => 'media', 'supportsAllDrives' => 'true'],
        ]);
        $stream = FileTransfer::receive($this->http, $response, $size);
        if ($mtime !== null) {
            $after = $this->checked($path, $size, $mtime);
            if ($this->content($file) !== $this->content($after)) {
                throw new StorageException(__('The working file changed. Refresh and try again.'));
            }
        }

        return $stream;
    }

    /**
     * @inheritDoc
     */
    public function createFolder(string $parent, string $name): void
    {
        $id = $this->folder($parent);
        if ($this->children($id, $name)) {
            throw new FileExistsException(__('A file already exists at the destination.'));
        }
        $this->folders[rtrim($parent, '/') . '/' . $name] = $this->makeFolder($id, $name);
    }

    /**
     * Check the resulting ID too, because another writer may have created the same name.
     */
    private function makeFolder(string $parent, string $name): string
    {
        $created = $this->request('POST', self::API . self::FILES, [
            'query' => ['supportsAllDrives' => 'true', 'fields' => 'id'],
            'json' => ['name' => $name, 'mimeType' => self::FOLDER, 'parents' => [$parent]],
        ])->toArray();
        $folder = $this->children($parent, $name)[$name] ?? null;
        if (!$folder || $folder['mimeType'] !== self::FOLDER || $folder['id'] !== ($created['id'] ?? null)) {
            throw new StorageException(__('Unexpected Google Drive entry.'));
        }

        return $folder['id'];
    }

    /**
     * @inheritDoc
     */
    public function createFolders(array $paths): void
    {
        foreach ($paths as $path) {
            $this->folder($path, true);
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
        $parent = $this->folder($folder, $parents);
        $existing = $this->children($parent, $name)[$name] ?? null;
        if ($existing && (!$replace || !$this->binary($existing))) {
            throw new FileExistsException(__('A file already exists at the destination.'));
        }
        $url = self::API . '/upload' . self::FILES . ($existing ? '/' . $existing['id'] : '');
        $start = $this->request($existing ? 'PATCH' : 'POST', $url, [
            'query' => ['uploadType' => 'resumable', 'supportsAllDrives' => 'true', 'fields' => 'id,name,size'],
            'headers' => [
                'X-Upload-Content-Length' => (string)$size, 'X-Upload-Content-Type' => 'application/octet-stream',
            ],
            'json' => $existing ? (object)[] : ['name' => $name, 'parents' => [$parent]],
        ]);
        $session = $start->getHeaders(false)['location'][0] ?? '';
        if (!str_starts_with($session, self::API . '/upload/drive/v3/files')) {
            throw new StorageException(__('Unexpected Google Drive entry.'));
        }
        try {
            $file = $this->parts($session, $stream, $size);
        } catch (ExceptionInterface) {
            // HTTP client errors can contain the private upload session URL.
            throw new TransportException(__('Google Drive is unavailable. Try again later.'));
        }
        if (
            ($file['name'] ?? null) !== $name || ($file['size'] ?? null) !== (string)$size ||
            ($existing && $existing['id'] !== ($file['id'] ?? null)) ||
            $this->entry($folder . '/' . $name)['id'] !== ($file['id'] ?? null)
        ) {
            throw new StorageException(__('Google Drive did not confirm the upload. Refresh and check the file.'));
        }
    }

    /**
     * Continue at the byte acknowledged by Google, even after a partially accepted chunk.
     *
     * @param resource $stream
     */
    private function parts(string $session, $stream, int $size): array
    {
        $start = 0;
        while (true) {
            $end = min($size, $start + self::PART);
            $bytes = stream_get_contents($stream, $end - $start);
            if ($bytes === false || strlen($bytes) !== $end - $start) {
                throw new StorageException(__('Could not open the uploaded file.'));
            }
            $response = $this->request('PUT', $session, [
                'headers' => [
                    'Content-Type' => 'application/octet-stream',
                    'Content-Range' => sprintf('bytes %d-%d/%d', $start, $end - 1, $size),
                ],
                'body' => $bytes,
            ]);
            if ($response->getStatusCode() !== 308 && $end === $size) {
                return $response->toArray();
            }
            $range = $response->getHeaders(false)['range'][0] ?? '';
            if ($response->getStatusCode() !== 308 || !preg_match('/^bytes=0-(\d+)$/D', $range, $matches)) {
                break;
            }
            $next = (int)$matches[1] + 1;
            if (
                $next <= $start || $next > $end || $next >= $size ||
                ($next < $end && fseek($stream, $next - $end, SEEK_CUR))
            ) {
                break;
            }
            $start = $next;
        }

        throw new StorageException(__('Google Drive did not confirm the upload. Refresh and check the file.'));
    }

    /**
     * Move by ID, never by copying over a name in the destination.
     */
    public function moveFile(string $source, string $destination, int $size, int $mtime): void
    {
        $name = basename($source);
        $sourceFile = $this->checked($source, $size, $mtime);
        $parent = $this->folder(dirname($source));
        $target = $this->folder($destination, true);
        if ($this->children($target, $name)) {
            throw new FileExistsException(__('A file already exists at the destination.'));
        }
        $file = $this->checked($source, $size, $mtime);
        if ($this->content($file) !== $this->content($sourceFile)) {
            throw new StorageException(__('The working file changed. Refresh and try again.'));
        }
        $moved = $this->request('PATCH', self::API . self::FILES . '/' . $file['id'], [
            'query' => [
                'addParents' => $target, 'removeParents' => $parent,
                'supportsAllDrives' => 'true', 'fields' => 'id,name,size,parents',
            ],
            'json' => (object)[],
        ])->toArray();
        if (
            ($moved['id'] ?? null) !== $file['id'] || ($moved['parents'] ?? null) !== [$target] ||
            ($moved['name'] ?? null) !== $name || ($moved['size'] ?? null) !== (string)$size ||
            $this->entry($destination . '/' . $name)['id'] !== $file['id']
        ) {
            throw new StorageException(__('Move not confirmed. Refresh WIP and Trash.'));
        }
    }

    /**
     * Never permanently delete an item, even in staging.
     */
    private function trash(string $id): void
    {
        $result = $this->request('PATCH', self::API . self::FILES . '/' . $id, [
            'query' => ['supportsAllDrives' => 'true', 'fields' => 'trashed'],
            'json' => ['trashed' => true],
        ])->toArray();
        if (($result['trashed'] ?? null) !== true) {
            throw new StorageException(__('Unexpected Google Drive entry.'));
        }
    }

    /**
     * @inheritDoc
     */
    public function removeEmptyFolder(string $path): void
    {
        if ($path === '' || $path === '/' || $path === DIRECTORY_SEPARATOR) {
            return;
        }
        try {
            $entry = $this->entry($path);
            if ($entry['mimeType'] === self::FOLDER && !$this->children($entry['id'])) {
                $this->trash($entry['id']);
                unset($this->folders[$path]);
            }
        } catch (PathNotFoundException) {
            return;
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
        $entries = $this->children($this->folder($folder));
        $file = $entries[basename($path)] ?? null;
        if (count($entries) === 1 && $file && $this->binary($file)) {
            $this->trash($file['id']);
        }
        $this->removeEmptyFolder($folder);
    }
}
