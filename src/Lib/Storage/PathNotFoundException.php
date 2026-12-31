<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\StorageException;

/**
 * The listed path does not exist on the storage server.
 */
final class PathNotFoundException extends StorageException
{
}
