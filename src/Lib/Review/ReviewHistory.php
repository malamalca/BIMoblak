<?php
declare(strict_types=1);

namespace App\Lib\Review;

use App\Lib\Journal;
use App\Lib\StorageException;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;

final class ReviewHistory
{
    use LocatorAwareTrait;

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
            'note_carried' => __('Annotation carried forward'),
            'note_verified' => __('Correction verified'),
            'note_dismissed' => __('Annotation dismissed'),
            'returned' => __('Returned for correction'),
            'rejected' => __('Rejected'),
            'shared' => __('Approved for sharing'),
            'published' => __('Publication authorized'),
            'unshared' => __('Withdrawn from Shared'),
            'revoked' => __('Publication revoked'),
        ];
    }

    /**
     * Replay the ordered internal history. Pin numbers and BCF topic IDs belong to the
     * original comment. A text change leaves the last marked snapshot intact.
     */
    public static function current(array $events): array
    {
        $threads = $numbers = [];
        foreach ($events as $event) {
            if ($event->action === 'comment') {
                $note = clone $event;
                $note->resolved = false;
                $note->replies = [];
                $note->last_event = $event->id;
                if ($note->anchor !== null) {
                    $note->snapshot_id = $event->id;
                    $numbers[$event->id] = count($numbers) + 1;
                    $note->pin_number = $numbers[$event->id];
                }
                $threads[$event->id] = $note;
                continue;
            }
            $id = $event->annotation_id;
            if ($id === null || !isset($threads[$id])) {
                continue;
            }
            $note = $threads[$id];
            $note->last_event = $event->id;
            if ($event->action === 'note_removed') {
                unset($threads[$id]);
            } elseif ($event->action === 'note_reply') {
                $note->replies[] = $event;
            } elseif (in_array($event->action, ['note_resolved', 'note_reopened'], true)) {
                $note->resolved = $event->action === 'note_resolved';
                $note->status_event = $event;
            } elseif (in_array($event->action, ['note_edited', 'note_moved'], true)) {
                $note->comment = $event->comment;
                $note->changed_at = $event->created;
                if ($event->action === 'note_moved') {
                    if ($note->anchor === null) {
                        $numbers[$id] = count($numbers) + 1;
                        $note->pin_number = $numbers[$id];
                    }
                    $note->needs_location = false;
                    $note->anchor = $event->anchor;
                    $note->snapshot_id = $event->id;
                }
            }
        }

        return [
            'threads' => $threads, 'pinNumbers' => $numbers,
            'notes' => array_filter($threads, static fn($note) => $note->anchor !== null),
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
        ?EntityInterface $source = null,
    ): void {
        $events = $this->fetchTable('ReviewEvents');
        $event = $events->newEmptyEntity();
        $event->patch([
            'revision_id' => $revision->id, 'actor_id' => $actor, 'reviewer_id' => $reviewer,
            'action' => $action, 'comment' => $comment === '' ? null : $comment, 'created' => DateTime::now(),
            'anchor' => $annotation?->anchor, 'snapshot' => $annotation?->snapshot,
            'annotation_id' => $annotationId,
            'source_annotation_id' => $source?->id,
            'root_annotation_id' => $source->root_annotation_id ?? $source?->id,
            'needs_location' => $action === 'comment' && $source && !$annotation &&
                ($source->anchor !== null || $source->needs_location),
        ]);
        $events->saveOrFail($event, ['atomic' => false]);
        $threadId = $action === 'comment' ? $event->id : $annotationId;
        $action = $source && $action === 'comment' ? 'note_carried' : $action;
        (new Journal())->revision($revision->id, $actor, $action, $threadId);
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
}
