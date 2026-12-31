<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\StorageException;

/**
 * The destination name is taken and the caller did not ask for a replacement.
 */
final class FileExistsException extends StorageException
{
}
