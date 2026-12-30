<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

use App\Lib\StorageException;

abstract class SheetViewer extends PinViewer
{
    /**
     * @inheritDoc
     */
    protected function anchor(array $data): array
    {
        $x = $data['x'] ?? null;
        $y = $data['y'] ?? null;
        $page = $data['page'] ?? null;
        $maxPage = $this->mode() === AnnotationMode::Page ? 1000000 : 1;
        if (
            !self::number($x, 0, 1) || !self::number($y, 0, 1) ||
            !is_int($page) || $page < 1 || $page > $maxPage
        ) {
            throw new StorageException(__('Select a point on the submitted document.'));
        }

        return compact('page', 'x', 'y');
    }

    /**
     * @inheritDoc
     */
    public function annotationLabel(array $anchor): string
    {
        return sprintf(
            'Page %d · X %.3f%% · Y %.3f%% (top left)',
            $anchor['page'],
            $anchor['x'] * 100,
            $anchor['y'] * 100,
        );
    }
}
