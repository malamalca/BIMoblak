<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

interface ViewerInterface
{
    /**
     * Check the file path without opening an untrusted file.
     */
    public function supports(string $path): bool;

    /**
     * Return the trusted CakePHP element name for this preview.
     */
    public function element(): string;
}
