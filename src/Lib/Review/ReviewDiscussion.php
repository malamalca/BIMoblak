<?php
declare(strict_types=1);

namespace App\Lib\Review;

use App\Lib\StorageException;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\ORM\Locator\LocatorAwareTrait;

final class ReviewDiscussion
{
    use LocatorAwareTrait;

    /**
     * Use the same event history for version checks and writes.
     */
    public function __construct(private readonly ReviewHistory $history = new ReviewHistory())
    {
    }

    /**
     * Require an explanation for negative decisions. Never silently truncate a review.
     */
    public static function comment(EntityInterface $revision, bool $required, array $data): string
    {
        $version = $data['review_version'] ?? '0';
        if ((!is_string($version) && !is_int($version)) || (string)$version !== (string)$revision->review_version) {
            throw new StorageException(__('Review changed. Reload and try again.'));
        }
        $text = $data['comment'] ?? '';
        if (!is_string($text) || mb_strlen($text) > 4000 || ($required && trim($text) === '')) {
            throw new StorageException(__('Enter a review comment of up to 4000 characters.'));
        }

        return trim($text);
    }

    /**
     * Only creating or moving an annotation replaces its stored anchor.
     *
     * @return array{string, \App\Lib\Review\ReviewAnnotation|null, int|null}
     */
    public static function annotation(EntityInterface $revision, string $action, array $data): array
    {
        $annotation = null;
        $annotationId = null;
        if (isset($data['annotation'])) {
            if ($action !== 'comment') {
                throw new ForbiddenException();
            }
            $action = match ($data['annotation_action'] ?? '') {
                '' => 'comment',
                'edit' => 'note_edited',
                'move' => 'note_moved',
                'remove' => 'note_removed',
                default => throw new StorageException(__('Invalid review action.')),
            };
            if ($action !== 'comment') {
                $id = $data['annotation_id'] ?? null;
                if (!is_string($id) || !ctype_digit($id) || (int)$id < 1) {
                    throw new StorageException(__('Invalid review action.'));
                }
                $annotationId = (int)$id;
            }
            if ($action === 'comment' || $action === 'note_moved') {
                $annotation = ReviewAnnotation::parse($revision, $data['annotation']);
            }
        }

        return [$action, $annotation, $annotationId];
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
            $this->history->update($revision, []);
            if (!$events->exists(['revision_id' => $revision->id, 'id' => $noteId, 'action' => 'comment'])) {
                throw new ForbiddenException();
            }
            $last = $events->find()->select(['action'])->where([
                'annotation_id' => $noteId, 'action IN' => ['note_removed', 'note_resolved', 'note_reopened'],
            ])->orderByDesc('id')->first()?->action;
            if (
                $last === 'note_removed' || $events->exists(['source_annotation_id' => $noteId]) ||
                !in_array($action, ['note_reply', 'note_resolved', 'note_reopened'], true) ||
                ($action !== 'note_reply' && ($action === 'note_reopened') !== ($last === 'note_resolved'))
            ) {
                throw new StorageException(__('Review changed. Reload and try again.'));
            }
            $this->history->record($revision, $actor, $action, $comment, annotationId: $noteId);
        });
    }
}
