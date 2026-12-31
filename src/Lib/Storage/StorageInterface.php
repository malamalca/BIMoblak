<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Project files on one storage server. Paths are absolute, start with a slash and use slashes as separators.
 *
 * Failures are StorageException. A missing path is PathNotFoundException and an occupied name is FileExistsException.
 * Connection errors of the Symfony HTTP client reach the operation unchanged, so that callers can recognize an outage.
 * There is no general delete on purpose.
 */
interface StorageInterface
{
    /**
     * The only folders from which a provider may discard a file.
     */
    public const string STAGING = '~/_CDE_STORAGE/_STAGING/[a-f0-9]{32}$~D';

    /**
     * Refuse incomplete settings without connecting to the server.
     */
    public function __construct(StorageSettings $settings, ?HttpClientInterface $http = null);

    /**
     * Identify the server without connecting to it. Stored location keys depend on this value.
     */
    public static function server(StorageSettings $settings): string;

    /**
     * Report whether the server changes files of this type while it stores them.
     */
    public function rewrites(string $path): bool;

    /**
     * Run a complete operation in one session. Report a connection error that the operation did not handle
     * as a StorageException.
     *
     * @param callable(self): mixed $operation
     */
    public function run(callable $operation): mixed;

    /**
     * List the entries with a valid name. Refuse a partial listing, so it cannot look like mass deletion.
     *
     * @return iterable<\App\Lib\Storage\StorageItem>
     */
    public function listing(string $folder, bool $foldersOnly = false): iterable;

    /**
     * Return the size and modification time in seconds that identify the current version of a nonempty file.
     *
     * @return array{int, int}
     */
    public function metadata(string $path): array;

    /**
     * Create one folder. Never create a missing parent.
     */
    public function createFolder(string $parent, string $name): void;

    /**
     * Create missing folders together with their parents. The caller lists parents before children.
     *
     * @param list<string> $paths
     */
    public function createFolders(array $paths): void;

    /**
     * Remove a folder only if it holds nothing, including hidden files. A missing folder is not an error.
     */
    public function removeEmptyFolder(string $path): void;

    /**
     * Upload a stream. An existing name is an error unless the caller asks for a replacement.
     *
     * @param resource $stream
     */
    public function uploadStream(
        string $folder,
        string $name,
        $stream,
        bool $parents = false,
        bool $replace = false,
    ): void;

    /**
     * Return a complete seekable copy of the file. With a modification time, refuse a file that changed
     * before or during the transfer.
     *
     * @return resource
     */
    public function download(string $path, int $size, ?int $mtime);

    /**
     * Move an unchanged file to a folder and create the folder if needed. Never replace an existing file.
     */
    public function moveFile(string $source, string $destination, int $size, int $mtime): void;

    /**
     * Remove an uploaded copy and its staging folder. Refuse a path outside the staging area.
     */
    public function discardStaged(string $path): void;
}
