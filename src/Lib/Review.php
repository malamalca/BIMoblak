<?php
declare(strict_types=1);

namespace App\Lib;

use Cake\Database\Driver\Sqlite;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;

final class Review
{
    use LocatorAwareTrait;

    /**
     * Record the same decision for remote and physical revisions. Only files need a mirror.
     */
    public function release(
        EntityInterface $revision,
        string $state,
        string $actor,
        string $comment,
        bool $confirmed,
        bool $direct,
        mixed $confirmedNewer,
        ?callable $mirror = null,
    ): void {
        $doc = $revision->document;
        if (
            $revision->number <= $doc->get($state) ||
            ($state === 'published' ? !Review::publishable($revision, $direct) : !Review::pending($revision))
        ) {
            throw new StorageException(__('This revision cannot be released.'));
        }
        $use = Issue::grant($revision, $state, $confirmed);
        $documents = $this->fetchTable('Documents');
        $documents->getConnection()->transactional(function () use (
            $documents,
            $doc,
            $revision,
            $state,
            $actor,
            $comment,
            $use,
            $mirror,
            $direct,
            $confirmedNewer,
        ): void {
            $current = $doc->get($state);
            $guard = ['id' => $doc->id, $state => $current];
            $guard[$state === 'shared' || $direct ? 'latest' : 'shared'] = $revision->number;
            if (!$documents->updateAll([$state => $revision->number], $guard)) {
                throw new StorageException(__('Document changed. Reload and try again.'));
            }
            if ($state === 'published' && !$direct) {
                $newer = $this->newerPublication($revision);
                if ($newer !== null && $confirmedNewer !== (string)$newer) {
                    throw new StorageException(__('Confirm publication of the older revision first.'));
                }
            }
            $this->update($revision, [
                $state . '_by' => $actor, $state . '_at' => DateTime::now(), 'suitability' => $use,
            ]);
            $this->record($revision, $actor, $state, $comment);
            if ($mirror) {
                $mirror($current > 0);
            }
        });
    }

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
     * Return the exact newer authorization the manager must acknowledge.
     */
    public function newerPublication(EntityInterface $revision): ?int
    {
        $newer = $this->fetchTable('Revisions')->find()->select(['number'])->where([
            'document_id' => $revision->document_id, 'number >' => $revision->number, 'published_at IS NOT' => null,
        ])->orderByDesc('number')->first();

        return $newer?->number;
    }

    /**
     * Unassigned submissions belong to the coordinators until explicitly delegated.
     */
    public static function mine(EntityInterface $revision, CdeRole $role, string $userId): bool
    {
        return self::pending($revision) && ($role->managesFiles() || $role === CdeRole::Reviewer) &&
            ($revision->reviewer_id ? $revision->reviewer_id === $userId : $role->managesFiles());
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
     * Clear exactly one live release. Keep its original authorization, receipts and protected snapshot.
     * Hold the document lock through mirror removal so a newer release cannot be moved by mistake.
     */
    public function withdraw(
        EntityInterface $revision,
        string $state,
        string $actor,
        string $reason,
        callable $retireMirror,
    ): bool {
        $action = match ($state) {
            'shared' => 'unshared',
            'published' => 'revoked',
            default => throw new StorageException(__('Invalid review action.')),
        };
        $documents = $this->fetchTable('Documents');

        // Returning false from a CakePHP transaction would roll back the portal withdrawal.
        $removed = true;
        $documents->getConnection()->transactional(function () use (
            $documents,
            $revision,
            $state,
            $actor,
            $action,
            $reason,
            $retireMirror,
            &$removed,
        ): void {
            $guard = ['id' => $revision->document_id, $state => $revision->number];
            $fields = [$state => 0];
            if ($state === 'shared') {
                $fields['public_link_nonce'] = null;
            }
            if (!$documents->updateAll($fields, $guard)) {
                throw new StorageException(__('Document changed. Reload and try again.'));
            }
            $this->update($revision, []);
            $this->record($revision, $actor, $action, $reason);
            try {
                $retireMirror();
            } catch (StorageException) {
                // A NAS outage must not leave the drawing authorized on the construction site.
                (new Journal())->revision($revision->id, $actor, 'mirror_failed');

                $removed = false;
            }
        });

        return $removed;
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'assigned' => __('Reviewer assigned'),
            'comment' => __('Review comment'),
            'note_edited' => __('Annotation edited'),
            'note_moved' => __('Pin moved'),
            'note_removed' => __('Annotation removed'),
            'note_reply' => __('Reply to annotation'),
            'note_resolved' => __('Annotation resolved'),
            'note_reopened' => __('Annotation reopened'),
            'returned' => __('Returned for correction'),
            'rejected' => __('Rejected'),
            'shared' => __('Approved for sharing'),
            'published' => __('Publication authorized'),
            'unshared' => __('Withdrawn from Shared'),
            'revoked' => __('Publication revoked'),
        ];
    }

    /**
     * Assignment, comments and decisions are recorded alongside the exact protected revision.
     * Call inside the same transaction as the release or submission, if applicable.
     */
    public function record(
        EntityInterface $revision,
        string $actor,
        string $action,
        string $comment = '',
        ?string $reviewer = null,
        ?ReviewAnnotation $annotation = null,
        ?int $annotationId = null,
    ): void {
        $events = $this->fetchTable('ReviewEvents');
        $event = $events->newEmptyEntity();
        $event->patch([
            'revision_id' => $revision->id, 'actor_id' => $actor, 'reviewer_id' => $reviewer,
            'action' => $action, 'comment' => $comment === '' ? null : $comment, 'created' => DateTime::now(),
            'anchor' => $annotation?->anchor, 'snapshot' => $annotation?->snapshot,
            'annotation_id' => $annotationId,
        ]);
        $events->saveOrFail($event, ['atomic' => false]);
        $threadId = $action === 'comment' ? $event->id : $annotationId;
        (new Journal())->revision($revision->id, $actor, $action, $threadId);
    }

    /**
     * Discussion remains available after a review decision. A reply is never an approval.
     */
    public function discuss(
        EntityInterface $revision,
        string $actor,
        int $noteId,
        string $action,
        string $comment,
    ): void {
        $events = $this->fetchTable('ReviewEvents');
        $events->getConnection()->transactional(function () use (
            $events,
            $revision,
            $actor,
            $noteId,
            $action,
            $comment,
        ): void {
            $this->update($revision, []);
            if (!$events->exists(['revision_id' => $revision->id, 'id' => $noteId, 'action' => 'comment'])) {
                throw new ForbiddenException();
            }
            $last = $events->find()->select(['action'])->where([
                'annotation_id' => $noteId, 'action IN' => ['note_removed', 'note_resolved', 'note_reopened'],
            ])->orderByDesc('id')->first()?->action;
            if (
                $last === 'note_removed' ||
                !in_array($action, ['note_reply', 'note_resolved', 'note_reopened'], true) ||
                ($action !== 'note_reply' && ($action === 'note_reopened') !== ($last === 'note_resolved'))
            ) {
                throw new StorageException(__('Review changed. Reload and try again.'));
            }
            $this->record($revision, $actor, $action, $comment, annotationId: $noteId);
        });
    }

    /**
     * Compare the version read by the caller so an old form cannot override a new assignment.
     */
    public function update(EntityInterface $revision, array $fields): void
    {
        $version = $revision->review_version;
        $changed = $this->fetchTable('Revisions')->updateAll(
            ['review_version' => $version + 1] + $fields,
            ['id' => $revision->id, 'review_version' => $version],
        );
        if (!$changed) {
            throw new StorageException(__('Review changed. Reload and try again.'));
        }
    }

    /**
     * Serialize changes with submissions and sharing, taking the document lock first.
     */
    public function decide(
        EntityInterface $revision,
        string $actor,
        string $action,
        string $comment,
        ?string $reviewer,
        ?ReviewAnnotation $annotation = null,
        ?int $annotationId = null,
    ): void {
        if (!self::pending($revision)) {
            throw new StorageException(__('Review changed. Reload and try again.'));
        }
        $fields = match ($action) {
            'assigned' => ['reviewer_id' => $reviewer],
            'comment', 'note_edited', 'note_moved', 'note_removed' => [],
            'returned', 'rejected' => ['review_result' => $action],
            default => throw new StorageException(__('Invalid review action.')),
        };
        $documents = $this->fetchTable('Documents');
        $db = $documents->getConnection();
        $db->transactional(function () use (
            $db,
            $documents,
            $revision,
            $actor,
            $action,
            $comment,
            $reviewer,
            $annotation,
            $annotationId,
            $fields,
        ): void {
            $query = $documents->find()->select(['latest'])->where(['id' => $revision->document_id]);
            if (!$db->getDriver() instanceof Sqlite) {
                $query->epilog('FOR UPDATE');
            }
            if ($query->firstOrFail()->latest !== $revision->number) {
                throw new StorageException(__('Review changed. Reload and try again.'));
            }
            $this->update($revision, $fields);
            if ($annotationId !== null) {
                $events = $this->fetchTable('ReviewEvents');
                $original = $events->exists([
                    'id' => $annotationId, 'revision_id' => $revision->id, 'actor_id' => $actor,
                    'action' => 'comment', 'anchor IS NOT' => null,
                ]);
                if (!$original) {
                    throw new ForbiddenException();
                }
                if ($events->exists(['annotation_id' => $annotationId, 'action' => 'note_removed'])) {
                    throw new StorageException(__('Review changed. Reload and try again.'));
                }
            }
            $this->record($revision, $actor, $action, $comment, $reviewer, $annotation, $annotationId);
        });
    }
}
