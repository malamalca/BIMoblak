<?php
declare(strict_types=1);

namespace App\Lib\Review;

use App\Lib\StorageException;
use Cake\Datasource\EntityInterface;

final class ReviewWorkflow
{
    /**
     * A replacement submission closes earlier pending reviews, preserving their files and events.
     */
    public static function pending(EntityInterface $revision): bool
    {
        return !self::issued($revision) && !$revision->review_result &&
            $revision->number === $revision->document->latest;
    }

    /**
     * A negative decision or a full withdrawal permits a fresh review of identical content.
     */
    public static function canResubmit(EntityInterface $revision, EntityInterface $doc): bool
    {
        return $revision->number === $doc->latest &&
            !in_array($revision->number, [$doc->shared, $doc->published], true) &&
            ($revision->review_result || self::issued($revision));
    }

    /**
     * Direct publication closes the current review. The separate publication action
     * still requires the current shared revision, even if a newer draft is pending.
     */
    public static function publishable(EntityInterface $revision, bool $direct = false): bool
    {
        if (
            $revision->published_at || $revision->review_result ||
            $revision->number <= $revision->document->published
        ) {
            return false;
        }

        return $direct ? self::pending($revision) :
            $revision->shared_at && $revision->number === $revision->document->shared;
    }

    /**
     * Both release paths produce immutable sources for references and stage transfers.
     */
    public static function issued(EntityInterface $revision): bool
    {
        return $revision->shared_at || $revision->published_at;
    }

    /**
     * Only live releases can be carried into another stage.
     */
    public static function current(EntityInterface $revision): bool
    {
        $doc = $revision->document;

        return in_array($revision->number, [$doc->shared, $doc->published], true);
    }

    /**
     * Only pending submissions can accept decisions or changes to annotations.
     */
    public static function decisionFields(EntityInterface $revision, string $action, ?string $reviewer): array
    {
        if (!self::pending($revision)) {
            throw new StorageException(__('Review changed. Reload and try again.'));
        }

        return match ($action) {
            'assigned' => ['reviewer_id' => $reviewer],
            'comment', 'note_edited', 'note_moved', 'note_removed' => [],
            'returned', 'rejected' => ['review_result' => $action],
            default => throw new StorageException(__('Invalid review action.')),
        };
    }
}
