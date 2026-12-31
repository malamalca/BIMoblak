<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\Issue;
use App\Lib\Review\BcfExport;
use App\Lib\Review\ReviewCarry;
use App\Lib\Review\ReviewDiscussion;
use App\Lib\StorageException;
use App\Model\Table\ReviewEventsTable;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\Routing\Router;

class ReviewsController extends PortalController
{
    use ReleaseTrait;
    use StageViewTrait;
    use ViewerTrait;

    /**
     * List review annotations visible to the current project member.
     */
    public function annotations(string $id): void
    {
        $this->request->allowMethod('get');
        $stage = $this->openStage($id);
        $this->stageData($id, $stage, 'annotations');
        if ($stage === null) {
            return;
        }
        ['threads' => $threads, 'revisions' => $revisions, 'files' => $files] = $this->annotationList(false);
        $actors = array_column($threads, 'actor_id');
        foreach ($threads as $thread) {
            foreach ($thread->replies as $reply) {
                $actors[] = $reply->actor_id;
            }
        }
        $names = $this->names($actors);
        $filters = ['q' => '', 'phase' => '', 'status' => 'open'];
        foreach ($filters as $key => $default) {
            $value = $this->request->getQuery($key);
            $filters[$key] = is_string($value) ? trim($value) : $default;
        }
        $matches = [];
        foreach ($threads as $thread) {
            $revision = $revisions[$thread->revision_id];
            $replyAuthors = array_map(fn($reply) => $names[$reply->actor_id] ?? '', $thread->replies);
            $search = [
                $files[$revision->id], basename($revision->storage_path), sprintf('R%02d', $revision->number),
                $names[$thread->actor_id] ?? '', $thread->anchor['quote'] ?? '', $thread->comment,
                ...array_column($thread->replies, 'comment'),
                ...$replyAuthors,
            ];
            if (
                ($filters['phase'] !== '' && $revision->document->stage !== $filters['phase']) ||
                ($filters['status'] !== '' && $filters['status'] !== ($thread->resolved ? 'resolved' : 'open')) ||
                ($filters['q'] !== '' && mb_stripos(implode(' ', $search), $filters['q']) === false)
            ) {
                continue;
            }
            $matches[] = $thread;
        }
        usort($matches, static fn($a, $b) => $b->last_event <=> $a->last_event);
        $total = count($matches);
        $page = $this->request->getQuery('page');
        $page = max(1, min((int)ceil($total / 50), is_string($page) ? (int)$page : 1));
        $matches = array_slice($matches, ($page - 1) * 50, 50);
        $this->set(compact('matches', 'total', 'page', 'revisions', 'files', 'filters', 'names'));
    }

    /**
     * Read a specific submission. Keep internal comments out of read-only release views.
     */
    public function review(string $id, string $revisionId): void
    {
        $this->request->allowMethod(['get']);
        $revision = $this->revision($id, $revisionId);
        $doc = $revision->document;
        $stage = $doc->stage;
        $details = $this->reviewDetails($revision);
        $carry = (new ReviewCarry())->context($revision, $details, $this->canReadRevision(...));
        $actors = [];
        foreach ($carry['earlier'] as $thread) {
            $actors[] = $thread->actor_id;
            foreach ($thread->replies as $reply) {
                $actors[] = $reply->actor_id;
            }
        }
        $details['names'] += $this->names($actors);
        $this->set($details + compact('id', 'revision', 'doc', 'stage', 'carry') + [
            'project' => $this->project,
            'download' => ['controller' => 'Files', 'action' => 'snapshot', $id, $revisionId],
            'qr' => $this->revisionQr($revision),
        ]);
        $this->linkedContent($revision);
        $this->prepareViewer($stage, $revision);
    }

    /**
     * Rebuild the eligible set for this user, document and pending review on every write.
     */
    public function carry(string $id, string $revisionId): ?Response
    {
        $this->request->allowMethod('post');
        $revision = $this->revision($id, $revisionId);
        $details = $this->reviewDetails($revision);
        if (!$details['canDecide']) {
            throw new ForbiddenException();
        }
        $service = new ReviewCarry();
        $threads = $details['threads'];
        $context = $service->context($revision, $details, $this->canReadRevision(...));
        try {
            $service->apply($revision, $this->getCurrentUser()->id, $context, $threads, $this->request->getData());
            $this->Flash->success(__('Review saved.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['controller' => 'Reviews', 'action' => 'review', $id, $revisionId]);
    }

    /**
     * Only the internal review audience can export comments or their marked snapshots.
     */
    public function bcf(string $id, string $revisionId): Response
    {
        $this->request->allowMethod(['get']);
        $revision = $this->revision($id, $revisionId);
        $details = $this->reviewDetails($revision);
        if (!$details['internal']) {
            throw new ForbiddenException();
        }
        $notes = $details['notes'];
        if (!$notes) {
            throw new NotFoundException();
        }
        $events = $this->fetchTable(ReviewEventsTable::class)->withSnapshots($revisionId, $notes);
        $body = BcfExport::archive($revision, $events, $details['names']);

        $name = pathinfo($revision->storage_path, PATHINFO_FILENAME);

        return $this->response->withBody($body)->withType('application/zip')
            ->withDownload(sprintf('%s-R%02d.bcfzip', $name, $revision->number))
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * An assignment grants access to this revision only. Reassignment revokes the old grant.
     */
    public function decide(string $id, string $revisionId): ?Response
    {
        $this->request->allowMethod(['post']);
        $action = $this->request->getData('decision');
        $annotation = $this->request->getData('annotation') !== null;
        if ($action !== 'comment' && $annotation) {
            throw new ForbiddenException();
        }
        if (in_array($action, ['shared', 'published'], true)) {
            return $this->authorizeRelease($id, $revisionId, $action, $action === 'published');
        }
        $revision = $this->revision($id, $revisionId);
        try {
            $this->decideReview($revision, $this->request->getData());
            if ($annotation && $this->request->is('ajax')) {
                return $this->response->withStatus(204);
            }
            $this->Flash->success(__('Review saved.'));
        } catch (StorageException $e) {
            if ($annotation && $this->request->is('ajax')) {
                return $this->response->withStatus(422)->withType('text/plain')->withStringBody($e->getMessage());
            }
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['controller' => 'Reviews', 'action' => 'review', $id, $revisionId]);
    }

    /**
     * Respond to a specific comment without granting decision or publication rights.
     */
    public function discuss(string $id, string $revisionId, string $note, string $operation): ?Response
    {
        $this->request->allowMethod(['post']);
        $revision = $this->revision($id, $revisionId);
        $this->requireActive($revision->document->stage);
        if (!$this->reviewParticipant($revision) || !ctype_digit($note)) {
            throw new ForbiddenException();
        }
        $action = match ($operation) {
            'reply' => 'note_reply', 'resolve' => 'note_resolved', 'reopen' => 'note_reopened',
            default => throw new ForbiddenException(),
        };
        try {
            $text = ReviewDiscussion::comment($revision, $operation === 'reply', $this->request->getData());
            (new ReviewDiscussion())->discuss(
                $revision,
                $this->getCurrentUser()->id,
                (int)$note,
                $action,
                $operation === 'reply' ? $text : '',
            );
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect([
            'controller' => 'Reviews', 'action' => 'review', $id, $revisionId,
            '?' => ['note' => $note],
        ]);
    }

    /**
     * The code contains an authenticated portal URL. It is never a download token.
     */
    private function revisionQr(EntityInterface $revision): ?array
    {
        if (!Issue::issuedForConstruction($revision)) {
            return null;
        }
        $url = Router::url(['controller' => 'Revisions', 'action' => 'check', $this->project->id, $revision->id], true);
        $writer = new Writer(new ImageRenderer(new RendererStyle(320), new SvgImageBackEnd()));

        return ['url' => $url, 'src' => 'data:image/svg+xml;base64,' . base64_encode($writer->writeString($url))];
    }
}
