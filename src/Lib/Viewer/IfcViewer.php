<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

use App\Lib\StorageException;

final class IfcViewer extends PinViewer
{
    /**
     * @inheritDoc
     */
    public function supports(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['ifc', 'ifczip'], true);
    }

    /**
     * @inheritDoc
     */
    public function element(): string
    {
        return 'ifc';
    }

    /**
     * @inheritDoc
     */
    public function mode(): AnnotationMode
    {
        return AnnotationMode::Model;
    }

    /**
     * @inheritDoc
     */
    public function annotationLabel(array $anchor): string
    {
        return 'IFC (m) · ' . implode(', ', $anchor['point']);
    }

    /**
     * @inheritDoc
     */
    protected function anchor(array $data): array
    {
        $error = new StorageException(__('Select a point on the submitted document.'));
        // Coordinates in metres, in the unshifted IFC coordinate system (Z up).
        $point = $data['point'] ?? null;
        $eye = $data['eye'] ?? null;
        $guid = $data['guid'] ?? null;
        $fov = $data['fov'] ?? null;
        $aspect = $data['aspect'] ?? null;
        if (
            !self::vector($point) || !self::vector($eye) ||
            $point == $eye || !self::number($fov, 1, 120) || !self::number($aspect, 0.01, 100) ||
            ($guid !== null && (!is_string($guid) || !preg_match('/^[0-9A-Za-z_$]{22}$/D', $guid)))
        ) {
            throw $error;
        }
        $anchor = compact('point', 'eye', 'guid', 'fov', 'aspect');
        if (isset($data['axis'])) {
            $axis = $data['axis'];
            $flip = $data['flip'] ?? null;
            $cut = $data['cut'] ?? null;
            if (!in_array($axis, ['X', 'Y', 'Z'], true) || !is_bool($flip) || !self::number($cut, -1e9, 1e9)) {
                throw $error;
            }
            $anchor += compact('axis', 'flip', 'cut');
        }

        return $anchor;
    }

    /**
     * Require exactly three finite coordinates in metres.
     */
    private static function vector(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && count($value) === 3 &&
            array_all($value, fn($v) => self::number($v, -1e9, 1e9));
    }
}
