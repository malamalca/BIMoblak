<?php
declare(strict_types=1);

namespace App\Lib\Review;

use App\Lib\CdeRole;
use Cake\Datasource\EntityInterface;

final class ReviewPolicy
{
    /**
     * Unassigned submissions belong to the coordinators until explicitly delegated.
     */
    public static function mine(EntityInterface $revision, CdeRole $role, string $userId): bool
    {
        return ReviewWorkflow::pending($revision) && ($role->managesFiles() || $role === CdeRole::Reviewer) &&
            ($revision->reviewer_id ? $revision->reviewer_id === $userId : $role->managesFiles());
    }

    /**
     * A reviewer may withdraw their own sharing decision. Publication belongs to project managers.
     */
    public static function canWithdraw(EntityInterface $revision, string $state, CdeRole $role, string $user): bool
    {
        return in_array($state, ['shared', 'published'], true) &&
            $revision->document->get($state) === $revision->number &&
            ($role->managesFiles() ||
                ($state === 'shared' && $role === CdeRole::Reviewer && $revision->shared_by === $user));
    }

    /**
     * Authors may reassign their own submission even when independent review is required.
     */
    public static function needsIndependentReviewer(EntityInterface $revision, bool $independent, string $actor): bool
    {
        return $independent && $revision->author_id === $actor;
    }

    /**
     * An independent review leaves decisions and comments to someone other than the author.
     */
    public static function canDecide(EntityInterface $revision, CdeRole $role, string $actor, bool $independent): bool
    {
        return !self::needsIndependentReviewer($revision, $independent, $actor) && self::mine($revision, $role, $actor);
    }

    /**
     * A direct publication also requires the current reviewer's authority.
     */
    public static function canRelease(
        EntityInterface $revision,
        CdeRole $role,
        string $actor,
        bool $independent,
        string $state,
        bool $direct,
    ): bool {
        return in_array($state, ['shared', 'published'], true) &&
            !self::needsIndependentReviewer($revision, $independent, $actor) &&
            ($state !== 'published' || $role->managesFiles()) &&
            (($state === 'published' && !$direct) || self::mine($revision, $role, $actor));
    }
}
