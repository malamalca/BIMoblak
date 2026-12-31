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
 * Synology File Station. Use one short-lived session per operation. Keep credentials and session IDs out of URLs.
 */
final class SynologyStorage implements StorageInterface
{
    private HttpClientInterface $http;
    private string $url;
    private string $sid = '';

    /**
     * Use verified HTTPS, including for the initial login.
     */
    public function __construct(private StorageSettings $settings, ?HttpClientInterface $http = null)
    {
        $this->http = $http ?? Configure::read('Cde.http') ?? HttpClient::create();
        $this->url = self::server($settings);
        if (!$settings->valid()) {
            throw new StorageException(__('Check the File Station HTTPS URL and service account.'));
        }
    }

    /**
     * File Station paths are the same for every account, so the address alone identifies the server.
     */
    public static function server(StorageSettings $settings): string
    {
        return $settings->url;
    }

    /**
     * @inheritDoc
     */
    public function rewrites(string $path): bool
    {
        return false;
    }

    /**
     * Sign in once for a complete operation and release the session even on failure.
     */
    public function run(callable $operation): mixed
    {
        try {
            $this->login();

            return $operation($this);
        } catch (ExceptionInterface $e) {
            // The message names the endpoint only. Never log the request, it holds the password and the session ID.
            Log::error(sprintf('File Station request failed: %s: %s', $e::class, $e->getMessage()));

            throw new StorageException(__('File Station is unavailable. Try again later.'), 0, $e);
        } finally {
            if ($this->sid !== '') {
                try {
                    $this->call('SYNO.API.Auth', 'logout', ['session' => 'FileStation']);
                } catch (ExceptionInterface | StorageException) {
                    // A logout failure must not report a completed upload as failed.
                }
                $this->sid = '';
            }
        }
    }

    /**
     * Discard a rejected SID before requesting a fresh session.
     */
    private function login(): void
    {
        $this->sid = '';
        $data = $this->call('SYNO.API.Auth', 'login', [
            'account' => $this->settings->account,
            'passwd' => $this->settings->password,
            'format' => 'sid',
            'session' => 'FileStation',
        ]);
        $this->sid = (string)($data['sid'] ?? '');
        if ($this->sid === '') {
            throw new StorageException(__('File Station login failed.'));
        }
    }

    /**
     * Authenticate uploads before DSM parses the multipart body. Never put the SID in a URL.
     */
    private function request(string $api, string $method, array $params): ResponseInterface
    {
        $auth = $api === 'SYNO.API.Auth';
        $version = $auth || $api === 'SYNO.FileStation.CopyMove' ? 3 : 2;
        $body = ['api' => $api, 'version' => $version, 'method' => $method];
        $headers = [];
        if ($api === 'SYNO.FileStation.Upload') {
            // Some DSM versions check for a session before reading multipart fields (119).
            $headers['Cookie'] = 'id=' . rawurlencode($this->sid);
        } elseif ($this->sid !== '') {
            $body['_sid'] = $this->sid;
        }

        return $this->http->request('POST', $this->url . '/webapi/' . ($auth ? 'auth.cgi' : 'entry.cgi'), [
            'headers' => $headers,
            'body' => $body + $params,
            'max_redirects' => 0,
            'timeout' => 45,
            'buffer' => false,
        ]);
    }

    /**
     * Downloads return a stream on success and a JSON error on session loss.
     * Retry only an explicit SID rejection, never the surrounding workflow or a transport failure.
     *
     * @return ($api is 'SYNO.FileStation.Download' ? \Symfony\Contracts\HttpClient\ResponseInterface : array)
     */
    private function call(string $api, string $method, array $params, bool $retry = true): array|ResponseInterface
    {
        $upload = $params['file'] ?? null;
        $offset = $upload ? ftell($upload) : null;
        $result = $this->request($api, $method, $params);
        if ($api === 'SYNO.FileStation.Download' && isset($result->getHeaders()['content-disposition'])) {
            return $result;
        }
        $response = $result->toArray();
        if (($response['success'] ?? false) !== true) {
            $code = (int)($response['error']['code'] ?? 0);
            if ($code === 119) {
                if ($retry && $api !== 'SYNO.API.Auth' && $this->sid !== '') {
                    if ($upload && ($offset === false || !is_resource($upload) || fseek($upload, $offset) !== 0)) {
                        throw new StorageException(__('Could not open the uploaded file.'));
                    }
                    $this->login();

                    return $this->call($api, $method, $params, false);
                }
                $message = __('File Station could not find the session (119). Try again.');

                throw new StorageException($message, $code);
            }
            if ($api === 'SYNO.FileStation.List' && $code === 408) {
                throw new PathNotFoundException(__('File Station could not find the path (408).'), $code);
            }
            if (
                ($api === 'SYNO.FileStation.CopyMove' && in_array($code, [414, 1003], true)) ||
                ($api === 'SYNO.FileStation.Upload' && in_array($code, [414, 1805], true))
            ) {
                // Each API reports an existing name differently. Callers recognize only the common exception.
                throw new FileExistsException(__('A file already exists at the destination.'), 414);
            }
            throw new StorageException(__('File Station failed ({0}).', $code));
        }

        if ($api === 'SYNO.FileStation.Download') {
            throw new StorageException(__('File Station could not return the file.'));
        }

        return $response['data'] ?? [];
    }

    /**
     * Refuse partial listings so an interrupted crawl cannot look like mass deletion.
     *
     * @return iterable<\App\Lib\Storage\StorageItem>
     */
    public function listing(string $folder, bool $foldersOnly = false): iterable
    {
        $seen = [];
        $offset = 0;
        $total = null;
        do {
            $data = $this->call('SYNO.FileStation.List', 'list', [
                'folder_path' => json_encode($folder, JSON_THROW_ON_ERROR),
                'additional' => '["size","time"]',
                'offset' => $offset,
                'limit' => 500,
            ]);
            $total ??= $data['total'] ?? null;
            if (
                !is_int($total) || $total < 0 || ($data['total'] ?? null) !== $total ||
                ($data['offset'] ?? null) !== $offset || !is_array($data['files'] ?? null) ||
                (!$data['files'] && $offset < $total) || count($data['files']) + $offset > $total
            ) {
                throw new StorageException(__('Incomplete File Station listing. Retry the scan.'));
            }
            foreach ($data['files'] as $item) {
                $name = $item['name'] ?? null;
                if (
                    !is_string($name) || !is_bool($item['isdir'] ?? null) || isset($seen[$name]) ||
                    ($item['path'] ?? null) !== $folder . '/' . $name
                ) {
                    throw new StorageException(__('Unexpected File Station entry.'));
                }
                $seen[$name] = true;
                $offset++;
                if (Location::validName($name) && (!$foldersOnly || $item['isdir'])) {
                    $size = $item['additional']['size'] ?? null;
                    $mtime = $item['additional']['time']['mtime'] ?? null;
                    yield new StorageItem(
                        $name,
                        $item['path'],
                        $item['isdir'],
                        is_int($size) ? $size : null,
                        is_int($mtime) ? $mtime : null,
                    );
                }
            }
        } while ($offset < $total);
    }

    /**
     * @inheritDoc
     */
    public function createFolder(string $parent, string $name): void
    {
        $this->call('SYNO.FileStation.CreateFolder', 'create', [
            'folder_path' => json_encode([$parent], JSON_THROW_ON_ERROR),
            'name' => json_encode([$name], JSON_THROW_ON_ERROR),
            'force_parent' => 'false',
        ]);
    }

    /**
     * Send several folders in one request. DSM creates them in the given order.
     */
    public function createFolders(array $paths): void
    {
        foreach (array_chunk($paths, 30) as $batch) {
            $parents = $names = [];
            foreach ($batch as $path) {
                $parents[] = dirname($path);
                $names[] = basename($path);
            }
            $this->call('SYNO.FileStation.CreateFolder', 'create', [
                'folder_path' => json_encode($parents, JSON_THROW_ON_ERROR),
                'name' => json_encode($names, JSON_THROW_ON_ERROR),
                'force_parent' => 'true',
            ]);
        }
    }

    /**
     * Use the unfiltered listing including hidden and temporary files. File Station must also
     * reject deletion if a file appears between the listing and the delete request.
     */
    public function removeEmptyFolder(string $path): void
    {
        try {
            $listing = $this->call('SYNO.FileStation.List', 'list', [
                'folder_path' => json_encode($path, JSON_THROW_ON_ERROR),
                'offset' => 0, 'limit' => 1,
            ]);
        } catch (PathNotFoundException) {
            return;
        }
        if (($listing['total'] ?? null) !== 0 || ($listing['files'] ?? null) !== []) {
            return;
        }
        $this->call('SYNO.FileStation.Delete', 'delete', [
            'path' => json_encode([$path], JSON_THROW_ON_ERROR),
            'recursive' => 'false',
        ]);
    }

    /**
     * Move one current file without replacement. Omit overwrite so DSM reports collisions
     * instead of silently skipping the file. Never fall back to a separate delete.
     */
    public function moveFile(string $source, string $destination, int $size, int $mtime): void
    {
        $this->checkFile($source, $size, $mtime);
        try {
            foreach ($this->listing($destination) as $entry) {
                if ($entry->name === basename($source)) {
                    throw new FileExistsException(__('A file already exists at the destination.'), 414);
                }
            }
        } catch (PathNotFoundException) {
            $this->createFolders([$destination]);
        }
        $task = $this->call('SYNO.FileStation.CopyMove', 'start', [
            'path' => json_encode([$source], JSON_THROW_ON_ERROR),
            'dest_folder_path' => json_encode($destination, JSON_THROW_ON_ERROR),
            'remove_src' => 'true',
        ]);
        if (!empty($task['taskid']) && is_string($task['taskid'])) {
            $deadline = microtime(true) + 10;
            do {
                $status = $this->call('SYNO.FileStation.CopyMove', 'status', [
                    'taskid' => json_encode($task['taskid'], JSON_THROW_ON_ERROR),
                ]);
                if (($status['finished'] ?? false) === true) {
                    [$movedSize] = $this->metadata($destination . '/' . basename($source));
                    if ($movedSize === $size) {
                        return;
                    }
                    break;
                }
                usleep(200000);
            } while (microtime(true) < $deadline);
        }
        throw new StorageException(__('Move not confirmed. Refresh WIP and Trash.'));
    }

    /**
     * Remove an uploaded file that no revision refers to. Never accept a path outside the staging area.
     */
    public function discardStaged(string $path): void
    {
        $folder = dirname($path);
        if (!preg_match(self::STAGING, $folder)) {
            throw new StorageException(__('Invalid revision path.'));
        }
        $listing = $this->call('SYNO.FileStation.List', 'list', [
            'folder_path' => json_encode($folder, JSON_THROW_ON_ERROR), 'offset' => 0, 'limit' => 2,
        ]);
        if (array_column($listing['files'] ?? [], 'path') === [$path]) {
            $this->call('SYNO.FileStation.Delete', 'delete', [
                'path' => json_encode([$path], JSON_THROW_ON_ERROR),
                'recursive' => 'false',
            ]);
        }
        $this->removeEmptyFolder($folder);
    }

    /**
     * @param resource $stream
     */
    public function uploadStream(
        string $folder,
        string $name,
        $stream,
        bool $parents = false,
        bool $replace = false,
    ): void {
        stream_context_set_option($stream, 'http', 'filename', $name);
        // Omit overwrite to make an existing name an error. File Station requires file last.
        $this->call('SYNO.FileStation.Upload', 'upload', [
            'path' => $folder,
            'create_parents' => $parents ? 'true' : 'false',
            ...($replace ? ['overwrite' => 'true'] : []),
            'file' => $stream,
        ]);
    }

    /**
     * Confirm the working file still matches the stable scan.
     */
    public function metadata(string $path): array
    {
        $paths = json_encode([$path], JSON_THROW_ON_ERROR);
        $info = $this->call('SYNO.FileStation.List', 'getinfo', [
            'path' => $paths, 'additional' => '["size","time"]',
        ])['files'][0] ?? [];
        if (
            ($info['path'] ?? null) !== $path || ($info['isdir'] ?? true) ||
            !is_int($info['additional']['size'] ?? null) || $info['additional']['size'] <= 0 ||
            !is_int($info['additional']['time']['mtime'] ?? null)
        ) {
            throw new StorageException(__('Missing File Station metadata.'));
        }

        return [$info['additional']['size'], $info['additional']['time']['mtime']];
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
     * Archived copies are checked by checksum instead of working modification time.
     *
     * @return resource
     */
    public function download(string $path, int $size, ?int $mtime)
    {
        if ($mtime !== null) {
            $this->checkFile($path, $size, $mtime);
        }
        $response = $this->call('SYNO.FileStation.Download', 'download', [
            'path' => json_encode([$path], JSON_THROW_ON_ERROR), 'mode' => '"download"',
        ]);
        $stream = FileTransfer::receive($this->http, $response, $size);
        if ($mtime !== null) {
            $this->checkFile($path, $size, $mtime);
        }

        return $stream;
    }
}
