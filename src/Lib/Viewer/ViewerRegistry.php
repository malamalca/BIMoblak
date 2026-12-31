<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

use App\Lib\LinkedDocuments;
use Cake\Datasource\EntityInterface;

final class ViewerRegistry
{
    /**
     * Resolve only server-known elements. Unknown formats still allow downloads and discussion.
     */
    public static function resolve(string|EntityInterface $file): ?ViewerInterface
    {
        if ($file instanceof EntityInterface && $file->source_revision) {
            return match ($file->document->source_type) {
                LinkedDocuments::COMPOSITES => new CompositeViewer($file),
                LinkedDocuments::QUANTS => new QuantsViewer($file),
                default => null,
            };
        }
        $path = is_string($file) ? $file : $file->storage_path;
        static $viewers = [new PdfViewer(), new ImageViewer(), new IfcViewer(), new MarkdownViewer()];

        return array_find($viewers, static fn(ViewerInterface $viewer) => $viewer->supports($path));
    }
}
