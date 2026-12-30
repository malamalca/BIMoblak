<?php
declare(strict_types=1);

namespace App\Lib;

use Cake\Datasource\EntityInterface;

/**
 * Purpose is chosen on submission. Permitted use is granted only by the release action.
 */
final class Issue
{
    /**
     * @return array<string, string>
     */
    public static function options(string $stage): array
    {
        return [
            'coordination' => __('Coordination'),
            'review' => __('Design review'),
            'reference' => __('Reference only'),
        ] + match ($stage) {
            'DPP' => ['conditions' => __('Project conditions')],
            'DGD' => ['permit' => __('Opinions and building permit')],
            'PZI' => [
                'tender' => __('Tender'),
                'construction' => __('Construction'),
            ],
            'PZR' => ['tender' => __('Tender')],
            'PID' => [
                'as_built' => __('As-built verification'),
                'occupancy' => __('Occupancy permit'),
                'handover' => __('Handover'),
            ],
            default => [],
        };
    }

    /**
     * Reject unknown codes and cross-stage purposes even on direct requests.
     */
    public static function code(string $stage, string $value): string
    {
        $code = strtolower(trim($value));
        if (!isset(self::options($stage)[$code])) {
            throw new StorageException(__('Choose an issue purpose valid for this stage.'));
        }

        return $code;
    }

    /**
     * Free text on older submissions carries no construction grant.
     */
    public static function purpose(EntityInterface $revision): string
    {
        return self::options($revision->document->stage)[$revision->purpose_code ?? ''] ?? $revision->purpose;
    }

    /**
     * Sharing permits coordination. Publication requires an explicit grant for construction.
     */
    public static function grant(EntityInterface $revision, string $state, bool $confirmed): string
    {
        if ($state === 'shared') {
            return 'coordination';
        }
        if (!$revision->purpose_code) {
            return 'legacy';
        }
        $code = self::code($revision->document->stage, $revision->purpose_code);
        if ($code === 'construction' && !$confirmed) {
            throw new StorageException(__('Confirm authorization for construction.'));
        }

        return $code;
    }

    /**
     * A submitted purpose, legacy string or old publication alone is never sufficient.
     */
    public static function construction(EntityInterface $revision): bool
    {
        return self::issuedForConstruction($revision) && $revision->document->published === $revision->number;
    }

    /**
     * Previously issued drawings may be checked by QR even after replacement.
     */
    public static function issuedForConstruction(EntityInterface $revision): bool
    {
        $doc = $revision->document;

        return $doc->stage === 'PZI' && $revision->purpose_code === 'construction' &&
            $revision->suitability === 'construction' && $revision->published_at &&
            $revision->published_by && !$revision->review_result;
    }

    /**
     * Describe current use independently of historical authorizations.
     */
    public static function usage(EntityInterface $revision): string
    {
        $doc = $revision->document;
        if ($doc->published === $revision->number) {
            if (self::construction($revision)) {
                return __('Authorized for construction');
            }
            $use = self::options($doc->stage)[$revision->suitability ?? ''] ?? null;

            return $use && $revision->suitability !== 'construction'
                ? __('{0} only. Not for construction.', $use)
                : __('Legacy issue. Not for construction.');
        }
        if ($doc->shared === $revision->number) {
            return __('Coordination only. Not for construction.');
        }

        return __('No current authorization for use.');
    }
}
