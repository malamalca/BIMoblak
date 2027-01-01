<?php
declare(strict_types=1);

namespace App\Lib;

/**
 * Shared suggestions from https://uniclass.thenbs.com/ for the examples in docs/primeri.
 * This is a shortlist, so other codes and classification systems remain usable.
 */
final class DocumentClassification
{
    /**
     * @return array<string, string>
     */
    public static function suggestions(string $system): array
    {
        if (!in_array(strtolower($system), ['uniclass', 'uniclass 2015'], true)) {
            return [];
        }

        return [
            'PM_40_35_04' => __('Architectural model'),
            'PM_40_35_83' => __('Structural model'),
            'PM_40_40_34' => __('General arrangement drawings'),
            'PM_40_40_27' => __('Elevation drawings'),
            'Ss_25_30' => __('Door and window systems'),
            'TE_10' => __('Formwork'),
            'Pr_20_96_71' => __('Reinforcement and ancillaries'),
            'Ss_50_30_02' => __('Rainwater drainage systems'),
        ];
    }

    /**
     * Read the system from the revision itself. Only drafts use the current project setting.
     */
    public static function label(array $metadata, string $draftSystem = ''): string
    {
        $code = $metadata['classification'] ?? '';
        if ($code === '') {
            return '';
        }
        $system = $metadata['naming']['system'] ?? $draftSystem;
        $description = self::suggestions($system)[$code] ?? '';

        return ltrim($system . ' ' . $code) . ($description === '' ? '' : ' – ' . $description);
    }
}
