<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

use App\Lib\ImagePreview;

final class ImageViewer extends SheetViewer implements ThumbnailInterface
{
    /**
     * Only raster images are decoded. Never render user-supplied markup in the portal.
     */
    public function supports(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), [
            'jpg', 'jpeg', 'jfif', 'png', 'gif', 'webp', 'bmp', 'avif',
        ], true);
    }

    /**
     * @inheritDoc
     */
    public function element(): string
    {
        return 'image';
    }

    /**
     * @inheritDoc
     */
    public function mode(): AnnotationMode
    {
        return AnnotationMode::Point;
    }

    /**
     * @inheritDoc
     */
    public function thumbnail($stream, int $size): string
    {
        return ImagePreview::thumbnail($stream, $size);
    }
}
