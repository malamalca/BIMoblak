<?php
declare(strict_types=1);

namespace App\Lib\Review;

use App\Lib\StorageException;
use App\Model\Table\ReviewEventsTable;
use Cake\Database\Driver\Sqlite;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Continue a discussion on a new snapshot without changing earlier review events.
 */
final class ReviewCarry
{
    use LocatorAwareTrait;

    /**
     * Only readable revisions can contribute text, links or suggested locations.
     * Include missed reviews, so an unchecked item survives a second submission.
     */
    public function context(EntityInterface $revision, array $details, callable $readable): array
    {
        $threads = $details['threads'];
        $decide = $details['canDecide'];
        $pending = $earlier = $sources = $forward = [];
        $table = $this->fetchTable(ReviewEventsTable::class);
        $history = $details['internal'] ? $details['events'] : $threads;
        $previous = $revision->number > 1 && ($decide || array_filter(array_column($history, 'source_annotation_id')));
        if ($previous || ($threads && $revision->number < $revision->document->latest)) {
            $query = $this->fetchTable('Revisions')->find()->where([
                'document_id' => $revision->document_id, 'id !=' => $revision->id,
            ])->orderByDesc('number');
            $visible = [];
            foreach ($query as $other) {
                $other->document = $revision->document;
                if ($readable($other)) {
                    $visible[$other->id] = $other;
                    if ($previous && $other->number < $revision->number) {
                        $sources[$other->id] = $other;
                    }
                }
            }
            $earlier = $table->discussions(array_keys($sources));
            $successors = [];
            foreach ($table->successors(array_keys($earlier + $threads)) as $event) {
                $source = $event->source_annotation_id;
                $successors[$source] = true;
                if (!isset($threads[$source])) {
                    continue;
                }
                $forward[$source] = null;
                if (isset($visible[$event->revision_id])) {
                    $event->number = $visible[$event->revision_id]->number;
                    $forward[$source] = $event;
                }
            }
            if ($decide) {
                $pending = array_filter(array_diff_key($earlier, $successors), static fn($note) => !$note->resolved);
                ksort($pending);
            }
        }

        return compact('pending', 'earlier', 'sources', 'forward') + [
            'check' => self::fingerprint($pending),
        ];
    }

    /**
     * Bind "all" to exactly the discussions that were displayed, including replies and status changes.
     */
    private static function fingerprint(array $pending): string
    {
        return hash('sha256', json_encode(array_column($pending, 'last_event', 'id'), JSON_THROW_ON_ERROR));
    }

    /**
     * The caller checks decision rights. The document lock serializes submissions and decisions,
     * and both review versions guard against concurrent replies, reassignment and duplicate clicks.
     */
    public function apply(EntityInterface $revision, string $actor, array $context, array $threads, array $data): void
    {
        $reason = ReviewDiscussion::comment($revision, false, $data);
        $operation = $data['operation'] ?? null;
        $id = $data['source'] ?? '';
        if (!is_string($id) || !ctype_digit($id)) {
            throw new ForbiddenException();
        }
        $locate = $operation === 'locate';
        $pending = $context['pending'];
        if ($locate) {
            if (empty($threads[$id]->needs_location) || $threads[$id]->resolved) {
                throw new ForbiddenException();
            }
            $selected = [];
            $reason = $threads[$id]->comment;
        } else {
            if (($data['check'] ?? '') !== $context['check']) {
                throw new StorageException(__('Review changed. Reload and try again.'));
            }
            $selected = $id === '0' ? $pending : array_intersect_key($pending, [$id => true]);
            if (
                !$selected || !in_array($operation, ['carry', 'verify', 'dismiss', 'place'], true) ||
                ($id === '0' && $operation !== 'carry')
            ) {
                throw new ForbiddenException();
            }
        }
        $annotation = $locate || $operation === 'place'
            ? ReviewAnnotation::parse($revision, $data['annotation'] ?? null) : null;
        $documents = $this->fetchTable('Documents');
        $db = $documents->getConnection();
        $db->transactional(function () use (
            $documents,
            $db,
            $revision,
            $actor,
            $operation,
            $selected,
            $context,
            $reason,
            $annotation,
            $id,
        ): void {
            $query = $documents->find()->select(['latest'])->where(['id' => $revision->document_id]);
            if (!$db->getDriver() instanceof Sqlite) {
                $query->epilog('FOR UPDATE');
            }
            if ($query->firstOrFail()->latest !== $revision->number || !ReviewWorkflow::pending($revision)) {
                throw new StorageException(__('Review changed. Reload and try again.'));
            }
            $history = new ReviewHistory();
            $history->update($revision, []);
            if ($operation === 'locate') {
                $history->record($revision, $actor, 'note_moved', $reason, null, $annotation, (int)$id);

                return;
            }
            foreach (array_unique(array_column($selected, 'revision_id')) as $sourceId) {
                $history->update($context['sources'][$sourceId], []);
            }
            $action = match ($operation) {
                'verify' => 'note_verified',
                'dismiss' => 'note_dismissed',
                default => 'comment',
            };
            foreach ($selected as $note) {
                $text = $action === 'comment' ? $note->comment : $reason;
                $history->record($revision, $actor, $action, $text, annotation: $annotation, source: $note);
            }
        });
    }
}
