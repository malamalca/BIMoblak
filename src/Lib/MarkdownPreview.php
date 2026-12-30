<?php
declare(strict_types=1);

namespace App\Lib;

final class MarkdownPreview
{
    public const int MAX_BYTES = 2 * 1024 * 1024;
    public const int MAX_SELECTION = 4000;

    /**
     * Accept both common Markdown file extensions.
     */
    public static function supports(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['md', 'markdown'], true);
    }

    /**
     * DOM ranges count UTF-16 code units. The reader also checks the exact quote before highlighting.
     */
    public static function selection(mixed $data): array
    {
        $start = $data['start'] ?? null;
        $quote = $data['quote'] ?? null;
        if (
            !is_int($start) || $start < 0 || $start > self::MAX_BYTES ||
            !is_string($quote) || !preg_match('/\S/u', $quote) ||
            preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $quote) ||
            strlen(mb_convert_encoding($quote, 'UTF-16LE', 'UTF-8')) > 2 * self::MAX_SELECTION ||
            count($data) !== 2
        ) {
            throw new StorageException(__(
                'Select text in the submitted document (up to {0} characters).',
                self::MAX_SELECTION,
            ));
        }

        return compact('start', 'quote');
    }
}
