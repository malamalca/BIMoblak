<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

interface ThumbnailInterface extends ViewerInterface
{
    /**
     * Render a PNG for the document card from a guarded download.
     *
     * @param resource $stream Seekable file positioned at the start.
     * @throws \RuntimeException When the browser must render the preview instead.
     */
    public function thumbnail($stream, int $size): string;
}
