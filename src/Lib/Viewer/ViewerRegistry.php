<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

final class ViewerRegistry
{
    /**
     * Resolve only server-known elements. Unknown formats still allow downloads and discussion.
     */
    public static function resolve(string $path): ?ViewerInterface
    {
        static $viewers = [new PdfViewer(), new ImageViewer(), new IfcViewer(), new MarkdownViewer()];

        return array_find($viewers, static fn(ViewerInterface $viewer) => $viewer->supports($path));
    }
}
