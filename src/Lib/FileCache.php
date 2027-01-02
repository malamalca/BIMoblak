<?php
declare(strict_types=1);

namespace App\Lib;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use DirectoryIterator;

/**
 * Local copies of files that passed the checksum check, so repeated and partial reads do not download them again.
 * The caller must authorize every read. `Cde.cacheBytes` limits the total size, zero turns the cache off.
 */
final class FileCache
{
    /**
     * An unused copy is removed after this many seconds.
     */
    private const LIFETIME = 7 * 86400;

    private string $folder;
    private int $limit;

    /**
     * The folder holds project files. Keep it outside the web root and readable by the application only.
     */
    public function __construct()
    {
        $this->limit = (int)Configure::read('Cde.cacheBytes', 0);
        $this->folder = rtrim((string)Configure::read('Cde.cachePath', TMP . 'cde_files'), '/\\') . DIRECTORY_SEPARATOR;
    }

    /**
     * @return resource|null
     */
    public function open(string $checksum, int $size)
    {
        $path = $this->path($checksum);
        if ($this->limit <= 0 || !is_file($path) || filesize($path) !== $size) {
            return null;
        }
        $stream = fopen($path, 'rb');
        if (!$stream) {
            return null;
        }
        // The modification time records the last use for the cleanup.
        touch($path);

        return $stream;
    }

    /**
     * Save a verified stream and return it positioned at the start. A full disk must not block the download.
     *
     * @param resource $stream
     * @return resource
     */
    public function store(string $checksum, $stream, int $size)
    {
        if ($this->limit <= 0 || $size > $this->limit || is_file($this->path($checksum))) {
            return $stream;
        }
        if (!is_dir($this->folder) && !mkdir($this->folder, 0700, true) && !is_dir($this->folder)) {
            return $stream;
        }
        $this->prune($this->limit - $size);
        $part = $this->folder . bin2hex(random_bytes(8)) . '.part';
        $copy = fopen($part, 'xb');
        if (!$copy) {
            return $stream;
        }
        chmod($part, 0600);
        rewind($stream);
        $written = stream_copy_to_stream($stream, $copy);
        fclose($copy);
        rewind($stream);
        if ($written !== $size || !rename($part, $this->path($checksum))) {
            $this->remove($part);
        }

        return $stream;
    }

    /**
     * Return the verified copy, or load and save it on the first read.
     *
     * @param callable(): resource $load Returns a stream that already matches the checksum.
     * @return resource
     */
    public function remember(string $checksum, int $size, callable $load)
    {
        return $this->open($checksum, $size) ?? $this->store($checksum, $load(), $size);
    }

    /**
     * Remember the checksum of an unchanged working file. Its project location, size and modification
     * time are part of the identity.
     */
    public function working(string $location, string $path, int $size, int $mtime, ?string $checksum = null): ?string
    {
        if ($this->limit <= 0) {
            return null;
        }
        $key = 'wip_' . hash('sha256', serialize([$location, $path, $size, $mtime]));
        if ($checksum !== null) {
            Cache::write($key, $checksum, 'cde_index');

            return $checksum;
        }
        $saved = Cache::read($key, 'cde_index');

        return is_string($saved) ? $saved : null;
    }

    /**
     * Remove unused copies first, then the least recently used ones until the rest fits the limit.
     *
     * @return int Number of removed files.
     */
    public function prune(?int $limit = null): int
    {
        if (!is_dir($this->folder)) {
            return 0;
        }
        $limit ??= max(0, $this->limit);
        $files = [];
        foreach (new DirectoryIterator($this->folder) as $item) {
            if ($item->isFile() && preg_match('/^(?:[a-f0-9]{64}|[a-f0-9]{16}\.part)$/D', $item->getFilename())) {
                $files[$item->getPathname()] = [$item->getMTime(), $item->getSize()];
            }
        }
        arsort($files);
        $total = $removed = 0;
        foreach ($files as $path => [$used, $size]) {
            // A partial copy belongs to a running download until it is clearly abandoned.
            $partial = str_ends_with($path, '.part');
            $expired = $used < time() - ($partial ? 86400 : self::LIFETIME);
            if ($expired || (!$partial && $total + $size > $limit)) {
                $removed += (int)$this->remove($path);
                continue;
            }
            $total += $size;
        }

        return $removed;
    }

    /**
     * Address a copy by its content only. Names and project paths stay out of the cache folder.
     */
    private function path(string $checksum): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $checksum)) {
            throw new StorageException(__('Invalid revision path.'));
        }

        return $this->folder . $checksum;
    }

    /**
     * Another request may have removed the file already. Windows also refuses to delete an open file.
     */
    private function remove(string $path): bool
    {
        set_error_handler(static fn() => true, E_WARNING);
        try {
            return unlink($path);
        } finally {
            restore_error_handler();
        }
    }
}
