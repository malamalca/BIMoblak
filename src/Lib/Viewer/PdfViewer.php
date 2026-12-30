<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

use App\Lib\PopplerTools;

final class PdfViewer extends SheetViewer implements ThumbnailInterface
{
    /**
     * @inheritDoc
     */
    public function supports(string $path): bool
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf';
    }

    /**
     * @inheritDoc
     */
    public function element(): string
    {
        return 'pdf';
    }

    /**
     * @inheritDoc
     */
    public function mode(): AnnotationMode
    {
        return AnnotationMode::Page;
    }

    /**
     * @inheritDoc
     */
    public function thumbnail($stream, int $size): string
    {
        return (new PopplerTools())->thumbnail($stream);
    }
}
