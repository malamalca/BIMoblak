<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

use App\Lib\Review\ReviewAnnotation;

interface AnnotatableInterface extends ViewerInterface
{
    /**
     * Describe how the review panel should prompt for a location.
     */
    public function mode(): AnnotationMode;

    /**
     * Validate decoded input and keep only the fields supported by this viewer.
     */
    public function parseAnnotation(array $data): ReviewAnnotation;

    /**
     * Format the anchor for the plain-text BCF description.
     */
    public function annotationLabel(array $anchor): string;
}
