<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\Location;
use App\Lib\StorageException;
use Cake\Core\Configure;
use Psr\Http\Message\UploadedFileInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Upload rules and content checks that do not depend on the storage server.
 */
final class FileTransfer
{
    /**
     * Check the same file restrictions for uploads and previews of an MCP upload.
     */
    public static function validate(UploadedFileInterface $file): void
    {
        $name = (string)$file->getClientFilename();
        if (
            $file->getError() !== UPLOAD_ERR_OK || !Location::validName($name) ||
            !$file->getSize() || $file->getSize() > Configure::read('Cde.maxUploadBytes') ||
            !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), (array)Configure::read('Cde.extensions'), true)
        ) {
            throw new StorageException(__('Check the file name, type and upload size.'));
        }
    }

    /**
     * Validate a browser or MCP file and send it without replacing an existing one.
     */
    public static function upload(StorageInterface $storage, string $folder, UploadedFileInterface $file): void
    {
        self::validate($file);
        $name = (string)$file->getClientFilename();
        $stream = $file->getStream()->detach();
        if (!is_resource($stream)) {
            throw new StorageException(__('Could not open the uploaded file.'));
        }
        try {
            $storage->uploadStream($folder, $name, $stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Save a response to a temporary file and refuse any other size than expected.
     *
     * @return resource
     */
    public static function receive(HttpClientInterface $http, ResponseInterface $response, int $size)
    {
        $stream = tmpfile();
        if (!$stream) {
            throw new StorageException(__('Download interrupted.'));
        }
        foreach ($http->stream($response) as $chunk) {
            $bytes = $chunk->getContent();
            if (fwrite($stream, $bytes) !== strlen($bytes) || ftell($stream) > $size) {
                throw new StorageException(__('Download interrupted.'));
            }
        }
        if (ftell($stream) !== $size) {
            throw new StorageException(__('Download interrupted.'));
        }
        rewind($stream);

        return $stream;
    }

    /**
     * @param resource $stream
     */
    public static function checksum($stream, int $size): string
    {
        $hash = hash_init('sha256');
        if (hash_update_stream($hash, $stream) !== $size || !rewind($stream)) {
            throw new StorageException(__('Download interrupted.'));
        }

        return hash_final($hash);
    }
}
