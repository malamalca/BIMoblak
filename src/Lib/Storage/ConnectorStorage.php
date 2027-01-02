<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\Connector\DeviceKey;
use App\Lib\Location;
use App\Lib\StorageException;
use Cake\Core\Configure;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * Synchronous portal side of the connector. One loopback socket per operation.
 * A ready line precedes exactly size bytes of file content and a final JSON status.
 */
final class ConnectorStorage implements StorageInterface
{
    /**
     * Verify the stored company and device before opening the local connection.
     */
    public function __construct(private StorageSettings $settings, ?HttpClientInterface $http = null)
    {
        if (
            !DeviceKey::valid($settings->password, $settings->tenant) ||
            explode('.', $settings->password)[1] !== $settings->account
        ) {
            throw new StorageException('Znova povežite BIMoblak Connector.');
        }
    }

    /**
     * A device keeps its identity across address changes and reconnects.
     */
    public static function server(StorageSettings $settings): string
    {
        return 'connector://' . $settings->account;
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
        return $operation($this);
    }

    /**
     * @param resource|null $stream
     */
    private function call(string $op, string $path, array $params = [], $stream = null): array
    {
        foreach ([$path, $params['destination'] ?? $path] as $location) {
            if (
                (!str_starts_with($location, '/Projekti/') && $location !== '/Projekti') ||
                !Location::validPath(substr($location, 1)) || ($location === '/Projekti' && $op !== 'list')
            ) {
                throw new StorageException('Neveljavna pot v lokalni shrambi.');
            }
        }
        $port = (int)Configure::read('Connector.rpcPort');
        // Convert transport warnings into the checked errors below, including when the daemon is down.
        set_error_handler(static fn() => true, E_WARNING);
        try {
            $socket = stream_socket_client('tcp://127.0.0.1:' . $port, timeout: 3);
            if (!$socket) {
                throw new StorageException('Strežnik BIMoblak Connector ni dosegljiv.');
            }
            stream_set_timeout($socket, 90);
            $device = DeviceKey::route($this->settings->password);
            $command = json_encode(compact('device', 'op', 'path') + $params, JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($socket, $command) !== strlen($command)) {
                throw new StorageException('Pošiljanje ukaza ni uspelo.');
            }
            $reply = $this->reply($socket);
            if ($stream !== null) {
                if (($reply['ready'] ?? false) !== true) {
                    throw new StorageException('Connector ni potrdil prenosa.');
                }
                [$from, $to] = $op === 'upload' ? [$stream, $socket] : [$socket, $stream];
                if (stream_copy_to_stream($from, $to, $params['size']) !== $params['size']) {
                    throw new StorageException('Prenos datoteke je bil prekinjen.');
                }
                $reply = $this->reply($socket);
            }
            if (($reply['ok'] ?? false) !== true) {
                throw new StorageException('Connector ni potrdil operacije.');
            }

            return $reply;
        } catch (StorageException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new StorageException('Neveljaven odgovor Connectorja.', 0, $e);
        } finally {
            restore_error_handler();
            if (isset($socket) && is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    /**
     * @param resource $socket
     */
    private function reply($socket): array
    {
        $line = fgets($socket, 10 * 1024 * 1024 + 2);
        if (!$line || !str_ends_with($line, "\n")) {
            throw new StorageException('Povezava s Connectorjem se je prekinila.');
        }
        $reply = json_decode($line, true, 16, JSON_THROW_ON_ERROR);

        return match ($reply['error'] ?? null) {
            null => $reply,
            'missing' => throw new PathNotFoundException('Mapa ali datoteka ne obstaja.'),
            'exists' => throw new FileExistsException(__('A file already exists at the destination.')),
            'offline' => throw new StorageException('BIMoblak Connector ni povezan. Preverite napravo in ključ.'),
            'changed' => throw new StorageException('Datoteka se je spremenila. Osvežite seznam.'),
            'busy' => throw new StorageException('Connector je zaseden. Poskusite znova.'),
            default => throw new StorageException('Operacija v lokalni shrambi ni uspela. Preverite pot in pravice.'),
        };
    }

    /**
     * Validate the full listing before returning any result to the scan.
     */
    public function listing(string $folder, bool $foldersOnly = false): iterable
    {
        $items = $this->call('list', $folder, compact('foldersOnly'))['items'] ?? null;
        if (!is_array($items) || !array_is_list($items)) {
            throw new StorageException('Nepopoln seznam datotek.');
        }
        $result = [];
        foreach ($items as $item) {
            $name = $item['name'] ?? null;
            if (
                !is_string($name) || !Location::validName($name) || isset($result[$name]) ||
                !is_bool($item['folder'] ?? null) || !is_int($item['size'] ?? null) || !is_int($item['mtime'] ?? null)
            ) {
                throw new StorageException('Neveljaven vnos v seznamu datotek.');
            }
            if (!$foldersOnly || $item['folder']) {
                $result[$name] = new StorageItem(
                    $name,
                    $folder . '/' . $name,
                    $item['folder'],
                    $item['size'],
                    $item['mtime'],
                );
            }
        }

        return array_values($result);
    }

    /**
     * @inheritDoc
     */
    public function metadata(string $path): array
    {
        $data = $this->call('metadata', $path);
        if (!is_int($data['size'] ?? null) || $data['size'] <= 0 || !is_int($data['mtime'] ?? null)) {
            throw new StorageException('Manjkajo podatki o datoteki.');
        }

        return [$data['size'], $data['mtime']];
    }

    /**
     * @inheritDoc
     */
    public function createFolder(string $parent, string $name): void
    {
        if (!Location::validName($name)) {
            throw new StorageException('Neveljavno ime mape.');
        }
        $this->call('mkdir', $parent . '/' . $name);
    }

    /**
     * @inheritDoc
     */
    public function createFolders(array $paths): void
    {
        foreach ($paths as $path) {
            $this->call('mkdirs', $path);
        }
    }

    /**
     * @inheritDoc
     */
    public function removeEmptyFolder(string $path): void
    {
        $this->call('rmdir', $path);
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
        $size = fstat($stream)['size'] ?? 0;
        if (!Location::validName($name) || $size <= 0 || !rewind($stream)) {
            throw new StorageException(__('Could not open the uploaded file.'));
        }
        $this->call('upload', $folder . '/' . $name, compact('parents', 'replace', 'size'), $stream);
    }

    /**
     * @return resource
     */
    public function download(string $path, int $size, ?int $mtime)
    {
        $stream = tmpfile();
        if (!$stream || $size <= 0) {
            throw new StorageException(__('Download interrupted.'));
        }
        try {
            $this->call('download', $path, compact('size', 'mtime'), $stream);
            rewind($stream);

            return $stream;
        } catch (Throwable $e) {
            fclose($stream);

            throw $e;
        }
    }

    /**
     * @inheritDoc
     */
    public function moveFile(string $source, string $destination, int $size, int $mtime): void
    {
        $this->call('move', $source, compact('destination', 'size', 'mtime'));
    }

    /**
     * @inheritDoc
     */
    public function discardStaged(string $path): void
    {
        if (!preg_match(self::STAGING, dirname($path))) {
            throw new StorageException(__('Invalid revision path.'));
        }
        $this->call('discard', $path);
    }
}
