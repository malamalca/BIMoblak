<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

use App\Lib\ImagePreview;
use App\Lib\Review\ReviewAnnotation;
use App\Lib\StorageException;
use RuntimeException;

abstract class PinViewer implements AnnotatableInterface
{
    /**
     * Validate the coordinates before decoding an optional snapshot.
     */
    final public function parseAnnotation(array $data): ReviewAnnotation
    {
        $anchor = $this->anchor($data);
        $error = new StorageException(__('Select a point on the submitted document.'));
        $snapshot = null;
        if (isset($data['snapshot'])) {
            $png = is_string($data['snapshot']) ? base64_decode($data['snapshot'], true) : false;
            if (!$png || strlen($png) > 1048576) {
                throw $error;
            }
            try {
                $snapshot = ImagePreview::capture($png);
            } catch (RuntimeException) {
                throw $error;
            }
        }

        return new ReviewAnnotation($anchor, $snapshot);
    }

    /**
     * Validate coordinates and return the fields to persist in the review history.
     */
    abstract protected function anchor(array $data): array;

    /**
     * Accept JSON numbers only, including zero on a page boundary.
     */
    protected static function number(mixed $value, float $min, float $max): bool
    {
        return (is_float($value) || is_int($value)) && $value >= $min && $value <= $max;
    }
}
