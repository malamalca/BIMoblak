<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\FileCache;
use App\Lib\Journal;
use App\Lib\Location;
use App\Lib\RateLimit;
use App\Lib\StageLayout;
use App\Lib\Storage\StorageInterface;
use App\Lib\Storage\StorageProvider;
use App\Lib\StorageException;
use App\Lib\Workflow;
use App\Model\Table\DocumentsTable;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\Validation\Validation;

class LinksController extends PortalController
{
    use FileResponseTrait;

    /**
     * Public access is a separate, explicit grant by a project manager.
     */
    public function publicLink(string $id, string $revisionId, string $operation): ?Response
    {
        $this->request->allowMethod(['post']);
        $revision = $this->revision($id, $revisionId);
        $this->requireActive($revision->document->stage);
        if (
            $revision->source_revision || !$this->role->managesFiles() ||
            !in_array($operation, ['create', 'revoke'], true)
        ) {
            throw new ForbiddenException();
        }
        /** @var \App\Model\Table\DocumentsTable $table */
        $table = $this->fetchTable('Documents');
        $create = $operation === 'create';
        if ($table->changePublicLink($revision, $create, $this->getCurrentUser()->id)) {
            $this->Flash->success($create ? __('Public link created') : __('Public link revoked'));
        } else {
            $this->Flash->error(__('Document changed. Reload and try again.'));
        }

        return $this->redirect([
            'controller' => 'Documents', 'action' => 'document', $id, $revision->document_id, '#' => 'public-link',
        ]);
    }

    /**
     * @inheritDoc
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated(['download']);
    }

    /**
     * The link grants access only to the snapshot currently designated as Shared.
     */
    public function download(string $documentId = '', string $token = ''): Response
    {
        $this->request->allowMethod(['get']);
        $this->Authorization->skipAuthorization();
        $response = $this->response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withHeader('Referrer-Policy', 'no-referrer');
        $missing = $response->withStatus(404);
        if (!Validation::uuid($documentId) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return $missing;
        }
        $revision = $this->fetchTable('Revisions')->find()->contain(['Documents'])->where([
            'Documents.id' => $documentId, 'Revisions.number = Documents.shared',
            'Documents.public_link_nonce IS NOT' => null, 'Revisions.shared_at IS NOT' => null,
        ])->first();
        if (!$revision || !hash_equals((string)DocumentsTable::publicToken($revision->document), $token)) {
            return $missing;
        }
        $doc = $revision->document;
        $space = $this->fetchTable('Spaces')->find()->contain(['Projects'])
            ->where([
                'Spaces.project_id' => $doc->project_id, 'Projects.active' => true,
                'Projects.owner_id IN' => $this->fetchTable('Companies')->find()
                    ->select('id')->where(['active' => true]),
            ])->first();
        if (!$space) {
            return $missing;
        }
        try {
            $stage = StageLayout::read($space->stages)[$doc->stage] ?? null;
            if (!$stage || !StageLayout::active($stage) || !StageLayout::allows($stage, $doc->path, false)) {
                return $missing;
            }
            $root = (new Location($space->project->owner_id))->project($space);
            $address = RateLimit::address($this->request->clientIp());
            $limit = new RateLimit('public_link', (int)Configure::read('Cde.publicLinkLimit', 60), 600);
            if (!$limit->hit($address . "\0" . $doc->id)) {
                return $response->withStatus(429)->withHeader('Retry-After', '600');
            }
            $this->request->getSession()->close();
            $stream = (new FileCache())->remember(
                $revision->checksum,
                $revision->size,
                fn() => StorageProvider::run(
                    $space->project->owner_id,
                    fn(StorageInterface $fs) => (new Workflow($fs, $root))->content($revision),
                ),
            );
        } catch (StorageException) {
            return $response->withStatus(503);
        }
        if ($this->firstRead(Journal::ANONYMOUS . $address, $revision->size, $revision->checksum)) {
            (new Journal())->log(
                $doc->project_id,
                $doc->stage,
                Journal::ANONYMOUS,
                'public_download',
                Workflow::destination($doc),
                $doc->id,
                $revision->id,
            );
        }

        return $this->sendFile($response, $stream, $revision->storage_path, $revision->size, $revision->checksum);
    }
}
