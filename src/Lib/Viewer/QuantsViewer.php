<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

use App\Lib\Review\ReviewAnnotation;
use App\Lib\StorageException;

final readonly class QuantsViewer extends LinkedViewer
{
    /**
     * @inheritDoc
     */
    public function element(): string
    {
        return 'bimquants';
    }

    /**
     * @inheritDoc
     */
    public function mode(): AnnotationMode
    {
        return AnnotationMode::Quants;
    }

    /**
     * Printed numbers can repeat. Use one-based positions in the immutable issue for navigation.
     * Only include the public number and title in the discussion and BCF export.
     */
    public function target(array $section, int $chapter, ?int $item = null): array
    {
        $quote = 'Poglavje ' . self::label($section, $chapter);
        if ($item !== null) {
            $quote .= ' · Postavka ' . self::label($section['items'][$item - 1], $item);
        }

        return compact('chapter', 'item', 'quote');
    }

    /**
     * Keep untitled entries recognizable without copying the entire specification.
     */
    private static function label(array $row, int $position): string
    {
        $number = trim((string)$row['no']);
        $title = trim((string)$row['title']);

        return trim(($number === '' ? '#' . $position : $number) . ' ' . mb_substr($title, 0, 160));
    }

    /**
     * Resolve the submitted location within the exact chapter and price scope of this issue.
     */
    public function parseAnnotation(array $data): ReviewAnnotation
    {
        $error = new StorageException(__('Izberite poglavje ali postavko v tej izdaji popisa.'));
        $chapter = $data['chapter'] ?? null;
        $item = $data['item'] ?? null;
        if (
            !is_int($chapter) || $chapter < 1 || !array_key_exists('item', $data) ||
            ($item !== null && (!is_int($item) || $item < 1)) ||
            !is_string($data['quote'] ?? null) || count($data) !== 3
        ) {
            throw $error;
        }
        $section = $this->content()[$chapter - 1] ?? null;
        if (!$section || ($item !== null && !isset($section['items'][$item - 1]))) {
            throw $error;
        }
        $target = $this->target($section, $chapter, $item);
        if ($target['quote'] !== $data['quote']) {
            throw $error;
        }

        return new ReviewAnnotation($target);
    }
}
