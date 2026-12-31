<?php
declare(strict_types=1);

namespace App\Lib\Storage;

/**
 * One listed file or folder. The size and time stay null when the server does not report them.
 */
final readonly class StorageItem
{
    /**
     * The modification time is a Unix timestamp in seconds.
     */
    public function __construct(
        public string $name,
        public string $path,
        public bool $isFolder,
        public ?int $size = null,
        public ?int $mtime = null,
    ) {
    }
}
