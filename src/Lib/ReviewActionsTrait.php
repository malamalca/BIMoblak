<?php
declare(strict_types=1);

namespace App\Lib;

use App\Lib\Review\ReviewCarry;
use App\Lib\Review\ReviewDiscussion;
use App\Lib\Review\ReviewHistory;
use App\Lib\Review\ReviewPolicy;
use App\Lib\Review\ReviewService;
use App\Lib\Review\ReviewWorkflow;
use App\Lib\Storage\StorageInterface;
use App\Model\Table\ReviewEventsTable;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;

trait ReviewActionsTrait
{
    /**
     * Readers see current discussions. Only participants see the full decision history.
     */
    protected function reviewDetails(EntityInterface $revision): array
    {
        $id = $this->project->id;
        $revisionId = $revision->id;
        $doc = $revision->document;
        $stage = $doc->stage;
        $manager = $this->role->managesFiles();
        $userId = $this->getCurrentUser()->id;
        $internal = $this->reviewParticipant($revision);
        $events = [];
        $actors = [$revision->author_id, $revision->shared_by, $revision->published_by];
        $table = $this->fetchTable(ReviewEventsTable::class);
        if ($internal) {
            $actors[] = $revision->reviewer_id;
            $events = $table->find()->selectAllExcept($table, ['snapshot'])->where(['revision_id' => $revisionId])
                ->orderByAsc('id')->all()->toList();
            foreach ($events as $event) {
                array_push($actors, $event->actor_id, $event->reviewer_id);
            }
            $discussion = ReviewHistory::current($events);
        } else {
            $threads = $table->discussions([$revisionId]);
            $notes = array_filter($threads, static fn($note) => $note->anchor !== null);
            $discussion = compact('threads', 'notes') + ['pinNumbers' => []];
            foreach ($threads as $thread) {
                $actors[] = $thread->actor_id;
                $actors[] = $thread->status_event?->actor_id;
                foreach ($thread->replies as $reply) {
                    $actors[] = $reply->actor_id;
                }
            }
        }
        $receipts = [];
        $mine = null;
        if ($revision->published_at) {
            $query = $this->fetchTable('Notifications')->find()->contain(['ActivityLogs'])->where([
                'ActivityLogs.revision_id' => $revisionId, 'ActivityLogs.action' => 'published',
                'ActivityLogs.project_id' => $id,
            ]);
            if (!$manager) {
                $query->where(['Notifications.user_id' => $userId]);
            }
            foreach ($query as $item) {
                if ($manager) {
                    $receipts[] = $item;
                    $actors[] = $item->user_id;
                }
                if ($item->user_id === $userId && $doc->published === $revision->number) {
                    $mine = $item;
                }
            }
        }
        $active = $this->project->active && StageLayout::active($this->stages[$stage]);
        $targets = $this->project->active && $manager && ReviewWorkflow::current($revision);
        $independent = (bool)$this->linkedSpace()->independent_review;
        $own = ReviewPolicy::needsIndependentReviewer($revision, $independent, $userId);
        $canPublish = $active && !$own && $manager && ReviewWorkflow::publishable($revision);
        $canDecide = $active && ReviewPolicy::canDecide($revision, $this->role, $userId, $independent);

        return compact('internal', 'events', 'receipts', 'mine', 'canDecide', 'canPublish') +
            $discussion + [
            'names' => $this->names($actors),
            'targets' => $targets ? array_filter(
                $this->transferTargets($stage),
                fn($key) => !$revision->source_revision || str_ends_with($key, '/link'),
                ARRAY_FILTER_USE_KEY,
            ) : [],
            'reviewers' => $active && $manager && ReviewWorkflow::pending($revision) ? $this->participants($stage) : [],
            'canPublishDirectly' => $canDecide && $manager && ReviewWorkflow::publishable($revision, true),
            'canReview' => $manager || $this->role === CdeRole::Reviewer,
            'independentRequired' => $own && $active &&
                (ReviewWorkflow::pending($revision) || ReviewWorkflow::publishable($revision)),
            'newerPublication' => $canPublish ? (new ReviewService())->newerPublication($revision) : null,
        ];
    }

    /**
     * Search the project's accessible snapshots across stages, including superseded revisions.
     */
    protected function reviewThreads(bool $countOnly = false): array
    {
        $threads = $revisions = $files = [];
        if (!$this->stages) {
            return compact('threads', 'revisions', 'files');
        }
        $table = $this->fetchTable(ReviewEventsTable::class);
        $sources = $table->find()->select(['revision_id'])->where(['action' => 'comment']);
        $query = $this->fetchTable('Revisions')->find()->contain(['Documents'])->where([
            'Documents.project_id' => $this->project->id, 'Documents.stage IN' => array_keys($this->stages),
            'Revisions.id IN' => $sources,
        ]);
        if ($countOnly) {
            $query->select([
                'Revisions.id', 'Revisions.number', 'Revisions.reviewer_id', 'Revisions.purpose_code',
                'Revisions.suitability', 'Revisions.published_at', 'Revisions.published_by', 'Revisions.review_result',
                'Documents.stage', 'Documents.path', 'Documents.published', 'Documents.shared',
            ]);
        }
        foreach ($query as $revision) {
            if ($this->canReadRevision($revision)) {
                $revisions[$revision->id] = $revision;
                if (!$countOnly) {
                    $files[$revision->id] = DocumentMetadata::label(DocumentMetadata::submitted($revision));
                }
            }
        }
        $threads = $table->discussions(array_keys($revisions), $countOnly, true);

        return compact('threads', 'revisions', 'files');
    }

    /**
     * Respond to a specific comment without granting decision or publication rights.
     */
    protected function discussNote(EntityInterface $revision, int $note, string $operation, array $data): void
    {
        $this->requireActive($revision->document->stage);
        if (!$this->reviewParticipant($revision)) {
            throw new ForbiddenException();
        }
        $action = match ($operation) {
            'reply' => 'note_reply', 'resolve' => 'note_resolved', 'reopen' => 'note_reopened',
            default => throw new ForbiddenException(),
        };
        $text = ReviewDiscussion::comment($revision, $operation === 'reply', $data);
        (new ReviewDiscussion())->discuss(
            $revision,
            $this->getCurrentUser()->id,
            $note,
            $action,
            $operation === 'reply' ? $text : '',
        );
    }

    /**
     * Rebuild the eligible set for this user, document and pending review on every write.
     */
    protected function carryNotes(EntityInterface $revision, array $data): void
    {
        $details = $this->reviewDetails($revision);
        if (!$details['canDecide']) {
            throw new ForbiddenException();
        }
        $service = new ReviewCarry();
        $context = $service->context($revision, $details, $this->canReadRevision(...));
        $service->apply($revision, $this->getCurrentUser()->id, $context, $details['threads'], $data);
    }

    /**
     * Release-only readers may follow a thread without altering the review.
     */
    protected function reviewParticipant(EntityInterface $revision): bool
    {
        $doc = $revision->document;

        return $this->permitsDocument($doc) || ($this->role === CdeRole::Reviewer &&
            $revision->reviewer_id === $this->getCurrentUser()->id);
    }

    /**
     * Validate an assignment or decision against the current reviewer and version.
     */
    protected function decideReview(EntityInterface $revision, array $data): void
    {
        $action = $data['decision'] ?? null;
        $actor = $this->getCurrentUser()->id;
        $this->requireActive($revision->document->stage);
        $assign = $action === 'assigned';
        $independent = (bool)$this->linkedSpace()->independent_review;
        if (
            !in_array($action, ['assigned', 'comment', 'returned', 'rejected'], true) ||
            ($assign
                ? !$this->role->managesFiles()
                : !ReviewPolicy::canDecide($revision, $this->role, $actor, $independent))
        ) {
            throw new ForbiddenException();
        }
        $reviewer = $assign ? $this->reviewer($revision->document->stage, true, $data['reviewer_id'] ?? null) : null;
        [$action, $annotation, $annotationId] = ReviewDiscussion::annotation($revision, $action, $data);
        $comment = ReviewDiscussion::comment($revision, !$assign && $action !== 'note_removed', $data);
        (new ReviewService())->decide(
            $revision,
            $actor,
            $action,
            $action === 'note_removed' ? '' : $comment,
            $reviewer,
            $annotation,
            $annotationId,
        );
    }

    /**
     * Check both review and publication rights before direct publication.
     */
    protected function releaseRevision(
        EntityInterface $revision,
        string $state,
        bool $direct,
        array $data,
        bool $preview = false,
    ): void {
        $actor = $this->getCurrentUser()->id;
        $deciding = $state === 'shared' || $direct;
        $independent = (bool)$this->linkedSpace()->independent_review;
        if (!ReviewPolicy::canRelease($revision, $this->role, $actor, $independent, $state, $direct)) {
            throw new ForbiddenException();
        }
        $code = $revision->document->stage;
        $this->requireActive($code);
        $comment = $deciding ? ReviewDiscussion::comment($revision, false, $data) : '';
        $construction = ($data['construction'] ?? null) === '1';
        if ($preview) {
            if ($state === 'published' && !ReviewWorkflow::publishable($revision, $direct)) {
                throw new StorageException(__('This revision cannot be released.'));
            }
            Issue::grant($revision, $state, $construction);
            if ($state === 'published' && !$direct) {
                $newer = (new ReviewService())->newerPublication($revision);
                if ($newer !== null && ($data['confirm_older'] ?? null) !== (string)$newer) {
                    throw new StorageException(__('Confirm publication of the older revision first.'));
                }
            }

            return;
        }
        if ($revision->source_revision) {
            (new LinkedDocuments($revision->document->source_type))->content($revision);
            (new ReviewService())->release(
                $revision,
                $state,
                $actor,
                $comment,
                $construction,
                $direct,
                $data['confirm_older'] ?? null,
            );

            return;
        }
        $folder = $this->stage($code);
        $root = dirname($this->stageRoot($folder));
        $this->withStorage(fn(StorageInterface $fs) => (new Workflow($fs, $root))->release(
            $revision,
            $folder,
            $state,
            $actor,
            $comment,
            $construction,
            $direct,
            $data['confirm_older'] ?? null,
        ));
    }

    /**
     * Withdraw one specific channel. A failed mirror removal must be reported to the caller.
     */
    protected function withdrawRevision(
        EntityInterface $revision,
        string $state,
        array $data,
        bool $preview = false,
    ): bool {
        $actor = $this->getCurrentUser()->id;
        if (!ReviewPolicy::canWithdraw($revision, $state, $this->role, $actor)) {
            throw new ForbiddenException();
        }
        $stage = $revision->document->stage;
        $this->requireActive($stage);
        $reason = ReviewDiscussion::comment($revision, $state === 'published', $data);
        if ($preview) {
            return true;
        }

        if ($revision->source_revision) {
            return (new ReviewService())->withdraw($revision, $state, $actor, $reason, static fn() => null);
        }
        $folder = $this->stage($stage);
        $mtime = $failure = null;
        try {
            $root = dirname($this->stageRoot($folder));
            $mtime = $this->withStorage(fn(StorageInterface $fs) => (new Workflow($fs, $root))
                ->verifyMirror($revision, $folder, $state));
        } catch (StorageException $e) {
            // Withdraw in the portal anyway. The callback reports the copy that stays on the NAS.
            $failure = $e;
        }

        return (new ReviewService())->withdraw($revision, $state, $actor, $reason, function () use (
            $revision,
            $state,
            $folder,
            $mtime,
            $failure,
        ): void {
            if ($failure) {
                throw $failure;
            }
            $root = dirname($this->stageRoot($folder));
            $this->withStorage(fn(StorageInterface $fs) => (new Workflow($fs, $root))
                ->retireMirror($revision, $folder, $state, $mtime));
        });
    }
}
