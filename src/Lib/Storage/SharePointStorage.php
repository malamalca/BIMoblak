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
 * SharePoint document libraries over Microsoft Graph. The first part of a path is the name of a library in the site,
 * the rest are folders in it. The application signs in as itself, without a user.
 */
final class SharePointStorage implements StorageInterface
{
    private const string GRAPH = 'https://graph.microsoft.com/v1.0';

    private const string LOGIN = 'https://login.microsoftonline.com/';

    /**
     * Every fragment except the last must be a multiple of 320 KiB. Microsoft recommends 10 MiB.
     */
    private const int FRAGMENT = 32 * 327680;

    private HttpClientInterface $http;
    private string $token = '';
    private int $expires = 0;

    /**
     * Library IDs by name.
     *
     * @var array<string, string>|null
     */
    private ?array $libraries = null;

    /**
     * Use verified HTTPS, because requests carry the application secret and the access token.
     */
    public function __construct(?HttpClientInterface $http = null)
    {
        $this->http = $http ?? Configure::read('Cde.http') ?? HttpClient::create();
        if (!ServerConfig::valid() || !preg_match('/^[a-z0-9.-]+$/iD', (string)Configure::read('Cde.tenant'))) {
            throw new StorageException(__('Check the SharePoint site URL, tenant, application ID and secret.'));
        }
    }

    /**
     * Paths are the same for every application, so the site alone identifies the server.
     */
    public static function server(): string
    {
        return ServerConfig::url();
    }

    /**
     * The sign-in happens with the first request. Only translate the connection errors that the operation did not handle.
     */
    public function run(callable $operation): mixed
    {
        try {
            return $operation($this);
        } catch (ExceptionInterface $e) {
            // Messages name the Graph address only. See preauthorized() for the addresses that work as a password.
            Log::error(sprintf('SharePoint request failed: %s: %s', $e::class, $e->getMessage()));

            throw new StorageException(__('SharePoint is unavailable. Try again later.'), 0, $e);
        }
    }

    /**
     * Send one request. Microsoft limits the request rate, so wait once or twice if the server asks for a short pause.
     */
    private function send(string $method, string $url, array $options): ResponseInterface
    {
        for ($attempt = 0;; $attempt++) {
            $response = $this->http->request($method, $url, $options + [
                'max_redirects' => 0, 'timeout' => 45, 'buffer' => false,
            ]);
            $pause = $response->getHeaders(false)['retry-after'][0] ?? '';
            if (
                $attempt >= 2 || !in_array($response->getStatusCode(), [429, 503], true) ||
                !preg_match('/^(?:[0-9]|10)$/D', $pause)
            ) {
                return $response;
            }
            $response->cancel();
            sleep((int)$pause);
        }
    }

    /**
     * Get a token for the application. It stays in memory and is replaced before it expires in a long operation.
     */
    private function token(): string
    {
        if ($this->expires < time()) {
            $url = self::LOGIN . Configure::read('Cde.tenant') . '/oauth2/v2.0/token';
            $response = $this->send('POST', $url, ['body' => [
                'grant_type' => 'client_credentials', 'scope' => 'https://graph.microsoft.com/.default',
                'client_id' => (string)Configure::read('Cde.account'),
                'client_secret' => (string)Configure::read('Cde.password'),
            ]]);
            $status = $response->getStatusCode();
            $data = $status >= 500 || $status === 200 ? $response->toArray() : [];
            if (!is_string($data['access_token'] ?? null) || !is_int($data['expires_in'] ?? null)) {
                throw new StorageException(
                    __('SharePoint sign-in failed. Check the tenant, application ID and secret.'),
                );
            }
            $this->token = $data['access_token'];
            $this->expires = time() + $data['expires_in'] - 300;
        }

        return $this->token;
    }

    /**
     * Call Microsoft Graph and translate the refusals that callers recognize.
     */
    private function graph(string $method, string $url, array $options = []): ResponseInterface
    {
        $response = $this->send($method, self::GRAPH . $url, $options + ['auth_bearer' => $this->token()]);
        $status = $response->getStatusCode();
        if ($status < 400) {
            return $response;
        }
        if ($status === 429 || ($status >= 500 && $status !== 507)) {
            // Throws an HTTP client exception, so that an outage is not taken for a refused file.
            $response->getHeaders();
        }
        $error = json_decode($response->getContent(false), true)['error']['code'] ?? null;
        if ($status === 404) {
            throw new PathNotFoundException(__('SharePoint could not find the path ({0}).', $status), $status);
        }
        if ($status === 409 && $error === 'nameAlreadyExists') {
            throw new FileExistsException(__('A file already exists at the destination.'), $status);
        }
        throw new StorageException(match ($status) {
            401, 403 => __('SharePoint refused access. Check the permissions of the application for this site.'),
            412 => __('The working file changed. Refresh and try again.'),
            423 => __('The file is locked in SharePoint. Try again later.'),
            507 => __('SharePoint has no free space for this file.'),
            default => __('SharePoint failed ({0}).', $status),
        }, $status);
    }

    /**
     * Transfer content through a temporary address that works without a sign-in. Anyone who has the address can use it.
     * Never send the token there and never let the address into a message or a log.
     *
     * @template T
     * @param callable(string): T $transfer
     * @return T
     */
    private function preauthorized(mixed $url, callable $transfer): mixed
    {
        if (!is_string($url) || !str_starts_with($url, 'https://')) {
            throw new StorageException(__('Unexpected SharePoint entry.'));
        }
        try {
            return $transfer($url);
        } catch (ExceptionInterface $e) {
            throw new TransportException('SharePoint file transfer failed: ' . $e::class);
        }
    }

    /**
     * Find the library by its name. A renamed library must not look like a folder without files.
     *
     * @return array{string, string} Address of the drive and the encoded path in it.
     */
    private function resolve(string $path): array
    {
        if ($this->libraries === null) {
            $parts = (array)parse_url(self::server());
            $site = '/sites/' . $parts['host'];
            if (trim($parts['path'] ?? '', '/') !== '') {
                $site .= ':/' . $this->encode(rawurldecode(trim($parts['path'], '/')));
            }
            try {
                $id = $this->id($this->graph('GET', $site)->toArray());
                $libraries = [];
                foreach ($this->pages('/sites/' . $id . '/drives') as $drive) {
                    $libraries[(string)($drive['name'] ?? '')] = $this->id($drive);
                }
            } catch (PathNotFoundException) {
                throw new StorageException(__('SharePoint could not find the site. Check Cde.url.'));
            }
            $this->libraries = $libraries;
        }
        [$name, $rest] = explode('/', ltrim($path, '/') . '/', 2);
        if (!isset($this->libraries[$name])) {
            throw new StorageException(__('SharePoint could not find the library {0}.', $name));
        }

        return ['/drives/' . $this->libraries[$name], $this->encode(rtrim($rest, '/'))];
    }

    /**
     * Encode every path component, so a file name can never change the address.
     */
    private function encode(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }

    /**
     * Address an entry by its path. The library itself has no path.
     */
    private function url(string $path, string $collection = ''): string
    {
        [$drive, $rest] = $this->resolve($path);
        if ($rest === '') {
            return $drive . '/root' . ($collection === '' ? '' : '/' . $collection);
        }

        return $drive . '/root:/' . $rest . ($collection === '' ? '' : ':/' . $collection);
    }

    /**
     * IDs become part of an address. Accept only the characters that Microsoft uses in them.
     */
    private function id(array $data): string
    {
        $id = $data['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-z0-9!.,_-]+$/iD', $id)) {
            throw new StorageException(__('Unexpected SharePoint entry.'));
        }

        return $id;
    }

    /**
     * Read a complete collection. A missing page fails as a whole, so it cannot look like deleted files.
     *
     * @return iterable<array>
     */
    private function pages(string $url): iterable
    {
        $seen = [];
        while ($url !== '') {
            $seen[$url] = true;
            $data = $this->graph('GET', $url)->toArray();
            $next = $data['@odata.nextLink'] ?? self::GRAPH;
            if (!is_array($data['value'] ?? null) || !is_string($next) || !str_starts_with($next, self::GRAPH)) {
                throw new StorageException(__('Incomplete SharePoint listing. Try again.'));
            }
            foreach ($data['value'] as $item) {
                yield is_array($item) ? $item : throw new StorageException(__('Unexpected SharePoint entry.'));
            }
            $url = substr($next, strlen(self::GRAPH));
            if (isset($seen[$url])) {
                throw new StorageException(__('Incomplete SharePoint listing. Try again.'));
            }
        }
    }

    /**
     * Read one entry together with its ID and version.
     */
    private function entry(string $path): array
    {
        $data = $this->graph('GET', $this->url($path))->toArray();
        $this->id($data);

        return $data;
    }

    /**
     * Read the ID of an existing folder.
     */
    private function folder(string $path): string
    {
        $entry = $this->entry($path);
        if (!isset($entry['folder'])) {
            throw new FileExistsException(__('A file already exists at the destination.'));
        }

        return $this->id($entry);
    }

    /**
     * Check a name before a write, because Graph reports a taken name only after the whole transfer.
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
     * Read the direct children, including hidden ones and entries that are neither files nor folders.
     *
     * @return iterable<string, array>
     */
    private function children(string $folder): iterable
    {
        $names = [];
        $fields = '?$top=200&$select=id,name,size,file,folder,package,remoteItem,lastModifiedDateTime';
        foreach ($this->pages($this->url($folder, 'children') . $fields) as $data) {
            $name = $data['name'] ?? null;
            if (!is_string($name) || $name === '' || str_contains($name, '/') || isset($names[$name])) {
                throw new StorageException(__('Unexpected SharePoint entry.'));
            }
            $names[$name] = true;
            yield $name => $data;
        }
    }

    /**
     * @return array{int|null, int|null}
     */
    private function version(array $data): array
    {
        $size = $data['size'] ?? null;
        $time = strtotime((string)($data['lastModifiedDateTime'] ?? ''));

        return [is_int($size) ? $size : null, $time === false ? null : $time];
    }

    /**
     * Notebooks and shortcuts to other sites are not project files. Leave them out.
     *
     * @return iterable<\App\Lib\Storage\StorageItem>
     */
    public function listing(string $folder, bool $foldersOnly = false): iterable
    {
        foreach ($this->children($folder) as $name => $data) {
            if (isset($data['package']) || isset($data['remoteItem']) || !Location::validName($name)) {
                continue;
            }
            $isFolder = isset($data['folder']);
            if (!$isFolder && !isset($data['file'])) {
                throw new StorageException(__('Unexpected SharePoint entry.'));
            }
            if (!$foldersOnly || $isFolder) {
                [$size, $mtime] = $this->version($data);
                yield new StorageItem($name, $folder . '/' . $name, $isFolder, $isFolder ? null : $size, $mtime);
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
        if (!isset($entry['file']) || !$size || $mtime === null) {
            throw new StorageException(__('Missing file size or modification time.'));
        }

        return [$size, $mtime];
    }

    /**
     * Refuse a stale selection or an edit during a transfer.
     */
    private function checkFile(string $path, int $size, int $mtime): array
    {
        $entry = $this->entry($path);
        if ($this->file($entry) !== [$size, $mtime]) {
            throw new StorageException(__('The working file changed. Refresh and try again.'));
        }

        return $entry;
    }

    /**
     * @inheritDoc
     */
    public function createFolder(string $parent, string $name): void
    {
        $this->graph('POST', $this->url($parent, 'children'), ['json' => [
            // An empty object, not an empty list.
            'name' => $name, 'folder' => (object)[], '@microsoft.graph.conflictBehavior' => 'fail',
        ]]);
    }

    /**
     * A library must already exist. The portal never creates one.
     */
    public function createFolders(array $paths): void
    {
        foreach ($paths as $path) {
            if (substr_count($path, '/') < 2) {
                $this->folder($path);
                continue;
            }
            try {
                $this->createFolder(dirname($path), basename($path));
            } catch (FileExistsException) {
                $this->folder($path);
            } catch (PathNotFoundException) {
                $this->createFolders([dirname($path)]);
                $this->createFolder(dirname($path), basename($path));
            }
        }
    }

    /**
     * Graph deletes a folder with everything in it. Check the unfiltered content right before the request.
     * A file that arrives in between ends in the recycle bin of the site.
     */
    public function removeEmptyFolder(string $path): void
    {
        try {
            $entry = $this->entry($path);
            if (!isset($entry['folder'])) {
                return;
            }
            foreach ($this->children($path) as $child) {
                return;
            }
            $this->delete($path, $entry);
        } catch (PathNotFoundException) {
            return;
        }
    }

    /**
     * Delete by ID, so that another entry with the same name can never take the place of the checked one.
     */
    private function delete(string $path, array $entry): void
    {
        $this->graph('DELETE', $this->resolve($path)[0] . '/items/' . $this->id($entry));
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
        }
        $parent = $this->folder($folder);
        if (!$replace) {
            $this->checkFree($folder . '/' . $name);
        }
        $url = $this->resolve($folder)[0] . '/items/' . $parent . ':/' . rawurlencode($name) . ':/createUploadSession';
        $session = $this->graph('POST', $url, ['json' => [
            'item' => ['@microsoft.graph.conflictBehavior' => $replace ? 'replace' : 'fail'],
        ]])->toArray();
        $this->preauthorized($session['uploadUrl'] ?? null, function (string $url) use ($stream, $size): void {
            try {
                $this->fragments($url, $stream, $size);
            } catch (StorageException | ExceptionInterface $e) {
                try {
                    // Without this the unfinished upload takes space until it expires.
                    $this->send('DELETE', $url, []);
                } catch (ExceptionInterface) {
                    // The first failure matters more.
                }

                throw $e;
            }
        });
    }

    /**
     * Send the parts in order. The file appears in the library only after the last one.
     *
     * @param resource $stream
     */
    private function fragments(string $url, $stream, int $size): void
    {
        for ($start = 0; $start < $size; $start += self::FRAGMENT) {
            $length = min(self::FRAGMENT, $size - $start);
            $bytes = stream_get_contents($stream, $length);
            if ($bytes === false || strlen($bytes) !== $length) {
                throw new StorageException(__('Could not open the uploaded file.'));
            }
            $end = $start + $length;
            $response = $this->send('PUT', $url, [
                'headers' => ['Content-Range' => sprintf('bytes %d-%d/%d', $start, $end - 1, $size)],
                'body' => $bytes,
            ]);
            $status = $response->getStatusCode();
            if ($status === 409) {
                throw new FileExistsException(__('A file already exists at the destination.'), $status);
            }
            if ($status >= 500 || $status === 429) {
                $response->getHeaders();
            }
            if (!in_array($status, $end < $size ? [202] : [200, 201], true)) {
                throw new StorageException(__('SharePoint failed ({0}).', $status), $status);
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function download(string $path, int $size, ?int $mtime)
    {
        $entry = $mtime === null ? $this->entry($path) : $this->checkFile($path, $size, $mtime);
        $content = $this->resolve($path)[0] . '/items/' . $this->id($entry) . '/content';
        $address = $this->graph('GET', $content)->getHeaders(false)['location'][0] ?? null;
        $stream = $this->preauthorized($address, function (string $url) use ($size) {
            $response = $this->send('GET', $url, []);
            $status = $response->getStatusCode();
            if ($status !== 200) {
                // Throws for an outage. Any other answer is not the file.
                $response->getHeaders($status >= 500 || $status === 429);

                throw new StorageException(__('SharePoint failed ({0}).', $status), $status);
            }

            return FileTransfer::receive($this->http, $response, $size);
        });
        if ($mtime !== null) {
            $this->checkFile($path, $size, $mtime);
        }

        return $stream;
    }

    /**
     * Move the checked version only. Graph can move files within one library.
     */
    public function moveFile(string $source, string $destination, int $size, int $mtime): void
    {
        $entry = $this->checkFile($source, $size, $mtime);
        $name = basename($source);
        try {
            $folder = $this->folder($destination);
        } catch (PathNotFoundException) {
            $this->createFolders([$destination]);
            $folder = $this->folder($destination);
        }
        [$drive] = $this->resolve($source);
        if ($drive !== $this->resolve($destination)[0]) {
            throw new StorageException(__('SharePoint cannot move files between libraries.'));
        }
        $this->checkFree($destination . '/' . $name);
        $moved = $this->graph('PATCH', $drive . '/items/' . $this->id($entry), [
            'headers' => is_string($entry['eTag'] ?? null) ? ['If-Match' => $entry['eTag']] : [],
            'json' => ['parentReference' => ['id' => $folder], 'name' => $name],
        ])->toArray();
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
        $entries = iterator_to_array($this->children($folder));
        if (array_keys($entries) === [basename($path)] && isset($entries[basename($path)]['file'])) {
            $this->delete($path, $entries[basename($path)]);
        }
        $this->removeEmptyFolder($folder);
    }
}
