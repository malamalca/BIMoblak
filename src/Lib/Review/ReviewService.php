<?php
declare(strict_types=1);

namespace App\Lib\Review;

use App\Lib\Issue;
use App\Lib\Journal;
use App\Lib\StorageException;
use Cake\Database\Driver\Sqlite;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;

final class ReviewService
{
    use LocatorAwareTrait;

    /**
     * Use the same event history for version checks and writes.
     */
    public function __construct(private readonly ReviewHistory $history = new ReviewHistory())
    {
    }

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
            ($state === 'published'
                ? !ReviewWorkflow::publishable($revision, $direct)
                : !ReviewWorkflow::pending($revision))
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
            $this->history->update($revision, [
                $state . '_by' => $actor, $state . '_at' => DateTime::now(), 'suitability' => $use,
            ]);
            $this->history->record($revision, $actor, $state, $comment);
            if ($mirror) {
                $mirror($current > 0);
            }
        });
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
            $this->history->update($revision, []);
            $this->history->record($revision, $actor, $action, $reason);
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
        $fields = ReviewWorkflow::decisionFields($revision, $action, $reviewer);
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
            $this->history->update($revision, $fields);
            if ($annotationId !== null) {
                $events = $this->fetchTable('ReviewEvents');
                $original = $events->find()->select(['id', 'anchor', 'needs_location'])->where([
                    'id' => $annotationId, 'revision_id' => $revision->id, 'actor_id' => $actor,
                    'action' => 'comment',
                ])->first();
                $placed = $original && $original->needs_location &&
                    $events->exists(['annotation_id' => $annotationId, 'action' => 'note_moved']);
                if (!$original || (!$original->anchor && !$placed)) {
                    throw new ForbiddenException();
                }
                if ($events->exists(['annotation_id' => $annotationId, 'action' => 'note_removed'])) {
                    throw new StorageException(__('Review changed. Reload and try again.'));
                }
            }
            $this->history->record($revision, $actor, $action, $comment, $reviewer, $annotation, $annotationId);
        });
    }
}
