<?php
declare(strict_types=1);

namespace App\Mcp;

use App\Lib\Review\BcfExport;
use App\Lib\Review\ReviewCarry;
use App\Lib\Storage\FileTransfer;
use App\Lib\Workflow;
use App\Mcp\Exception\ToolException;
use App\Model\Table\ReviewEventsTable;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;

trait ReviewToolsTrait
{
    /**
     * List the same discussions as the portal. A carried annotation belongs to its latest revision.
     */
    private function annotations(array $args): array
    {
        $revisionId = $args['revision_id'] ?? null;
        if ($revisionId !== null) {
            $this->readableRevision($revisionId);
        }
        $stage = $args['stage'] ?? null;
        $status = $args['status'] ?? 'open';
        ['threads' => $threads, 'revisions' => $revisions] = $this->reviewThreads();
        $matches = static fn($thread) => ($revisionId === null || $thread->revision_id === $revisionId) &&
            ($stage === null || $revisions[$thread->revision_id]->document->stage === $stage) &&
            ($status === 'all' || $thread->resolved === ($status === 'resolved'));
        $threads = array_filter($threads, $matches);
        usort($threads, static fn($a, $b) => $b->last_event <=> $a->last_event);

        return $this->page($this->threadRows($threads, $revisions), $args);
    }

    /**
     * Select the discussion fields. Marked snapshots stay on the server.
     */
    private function threadRows(array $threads, array $revisions): array
    {
        $actors = [];
        foreach ($threads as $thread) {
            array_push($actors, $thread->actor_id, ...array_column($thread->replies, 'actor_id'));
        }
        $names = $this->names($actors);
        $rows = [];
        foreach ($threads as $thread) {
            $r = $revisions[$thread->revision_id];
            $replies = [];
            foreach ($thread->replies as $reply) {
                $replies[] = ['author' => $names[$reply->actor_id] ?? null] + $reply->extract(['created', 'comment']);
            }
            $rows[] = ['annotation_id' => $thread->id] + $thread->extract([
                'revision_id', 'created', 'changed_at', 'comment', 'anchor', 'pin_number', 'resolved',
            ]) + [
                'needs_location' => (bool)$thread->needs_location, 'author' => $names[$thread->actor_id] ?? null,
                'own' => $thread->actor_id === $this->user->id, 'replies' => $replies,
                'document_id' => $r->document_id, 'stage' => $r->document->stage,
                'filename' => Workflow::destination($r->document), 'number' => $r->number,
                'review_version' => $r->review_version,
            ];
        }

        return $rows;
    }

    /**
     * Offer unresolved discussions from earlier revisions together with the key that binds the decision to them.
     */
    private function pendingAnnotations(EntityInterface $revision, array $details): array
    {
        $context = (new ReviewCarry())->context($revision, $details, $this->canReadRevision(...));

        return [
            'pending_annotations' => $this->threadRows($context['pending'], $context['sources']),
            'pending_check' => $context['check'],
        ];
    }

    /**
     * Translate the tool arguments into the form fields checked by the shared review rules.
     */
    private function annotate(EntityInterface $revision, array $args): void
    {
        $operation = $args['operation'];
        $id = $args['annotation_id'] ?? null;
        if (($operation === 'add') !== ($id === null)) {
            throw new ToolException('Supply annotation_id to edit, move or remove an annotation, but not to add one.');
        }
        if (in_array($operation, ['add', 'move'], true) !== isset($args['anchor'])) {
            throw new ToolException('Supply anchor to add or move an annotation only.');
        }
        if ($operation === 'move' && !isset($args['comment'])) {
            // A move is stored with its text. Keep the current one unless the caller changes it.
            $args['comment'] = $this->reviewDetails($revision)['threads'][$id]->comment ?? '';
        }
        $this->decideReview($revision, [
            'decision' => 'comment', 'comment' => $args['comment'] ?? '', 'review_version' => $args['review_version'],
            'annotation' => $this->anchor($args) ?? '', 'annotation_id' => (string)$id,
            'annotation_action' => $operation === 'add' ? '' : $operation,
        ]);
    }

    /**
     * Continue, verify or close discussions from earlier revisions.
     */
    private function carry(EntityInterface $revision, array $args): void
    {
        $this->carryNotes($revision, [
            'operation' => $args['operation'], 'source' => (string)($args['annotation_id'] ?? 0),
            'check' => $args['check'] ?? '', 'comment' => $args['comment'] ?? '',
            'review_version' => $args['review_version'], 'annotation' => $this->anchor($args),
        ]);
    }

    /**
     * The viewer of the submitted file validates the encoded location.
     */
    private function anchor(array $args): ?string
    {
        return isset($args['anchor']) ? json_encode($args['anchor'], JSON_THROW_ON_ERROR) : null;
    }

    /**
     * Only the internal review audience can export comments or their marked snapshots.
     */
    private function exportBcf(array $args): array
    {
        $r = $this->readableRevision($args['revision_id']);
        $details = $this->reviewDetails($r);
        if (!$details['internal']) {
            throw new ForbiddenException();
        }
        if (!$details['notes']) {
            throw new ToolException('This revision has no annotations with a location.');
        }
        $events = $this->fetchTable(ReviewEventsTable::class)->withSnapshots($r->id, $details['notes']);
        $body = BcfExport::archive($r, $events, $details['names']);
        $size = (int)$body->getSize();
        $stream = $body->detach();
        try {
            $checksum = FileTransfer::checksum($stream, $size);
            if (($args['checksum'] ?? $checksum) !== $checksum) {
                throw new ToolException('The annotations changed. Restart the export.');
            }
            $filename = sprintf('%s-R%02d.bcfzip', pathinfo($r->storage_path, PATHINFO_FILENAME), $r->number);

            return compact('filename', 'size', 'checksum') + $this->chunk($stream, $size, $args);
        } finally {
            fclose($stream);
        }
    }
}
