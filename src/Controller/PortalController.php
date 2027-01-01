<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\CdeRole;
use App\Lib\LinkedDocuments;
use App\Lib\NamingException;
use App\Lib\ProjectActionsTrait;
use App\Lib\StageLayout;
use App\Lib\StorageException;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\Http\Response;

abstract class PortalController extends AppController
{
    use ProjectActionsTrait;

    /**
     * Resolve membership afresh on every request, including direct file links.
     */
    protected function openProject(string $id): void
    {
        /** @var \App\Model\Table\ProjectsTable $projects */
        $projects = $this->fetchTable('Projects');
        $this->project = $projects->get($id);
        $this->Authorization->authorize($this->project, 'view');
        $this->viewBuilder()->setClassName('Portal')->setLayout('portal');
        $this->loadMembership(!$this->request->is(['get', 'head']));
        // A slow NAS transfer must not block other requests of this user. A flash message opens the session again.
        $this->request->getSession()->close();
    }

    /**
     * Keep the same scoped project switcher on detail pages and in settings.
     */
    protected function accessibleProjects(): array
    {
        $linked = $this->fetchTable('Spaces')->find()->select(['project_id']);
        $projects = $this->Authorization->applyScope($this->fetchTable('Projects')->find(), 'index')
            ->where(['Projects.active' => true, 'Projects.id IN' => $linked])
            ->select(['id', 'no', 'title'])->orderByDesc('no');

        return $projects->all()->toList();
    }

    /**
     * Open the card where the refused number or classification can be corrected.
     */
    protected function correctNaming(string $id, NamingException $e): ?Response
    {
        $this->Flash->error($e->getMessage());

        return $this->redirect([
            'controller' => 'Documents', 'action' => 'document', $id, $e->documentId, '?' => ['edit' => 1],
        ]);
    }

    /**
     * Resolve a submitted revision against the current membership and active layout.
     */
    protected function revision(string $id, string $revisionId): EntityInterface
    {
        $this->openProject($id);

        return $this->readableRevision($revisionId);
    }

    /**
     * Show the most recent action for each visible revision. The handover page keeps the full history.
     */
    protected function handoverStatuses(string $stage, array $revisions): void
    {
        if ($this->role === CdeRole::Viewer) {
            return;
        }
        $visible = [];
        foreach ($revisions as $revision) {
            if ($revision->published_at) {
                $visible[$revision->id] = true;
            }
        }
        if (!$visible) {
            return;
        }
        $byRevision = [];
        $records = $this->fetchTable('Handovers')->find()
            ->select(['id', 'title', 'approved', 'decision', 'decided', 'comment', 'revisions'])
            ->where(['project_id' => $this->project->id, 'stage' => $stage]);
        $action = $records->func()->coalesce(['decided' => 'identifier', 'approved' => 'identifier']);
        $records->orderByDesc($action)->orderByDesc('approved')->orderByAsc('decision')->orderByAsc('id');
        foreach ($records as $record) {
            foreach ($record->revisions as $revisionId) {
                if (isset($visible[$revisionId])) {
                    $byRevision[$revisionId] ??= $record;
                }
            }
        }
        $this->set('handoversByRevision', $byRevision);
    }

    /**
     * Called only with a revision returned by revision(), including release-only readers.
     */
    protected function linkedContent(EntityInterface $revision): void
    {
        if (!$revision->source_revision) {
            return;
        }
        $this->response = $this->response->withHeader('Cache-Control', 'private, no-store');
        $service = new LinkedDocuments($revision->document->source_type);
        $this->set('sourceUrl', $service->url());
        try {
            $this->set('sourceContent', $service->content($revision));
        } catch (StorageException) {
            $this->set('sourceContent', null);
        }
    }

    /**
     * Prefer an active assignment. Construction viewers can only see issues from PZI.
     */
    protected function defaultStage(): ?string
    {
        if ($this->role === CdeRole::Viewer && isset($this->stages['PZI'])) {
            return 'PZI';
        }

        return array_find_key($this->stages, StageLayout::active(...)) ?? array_key_first($this->stages);
    }

    /**
     * Use the current document's stage and the signed-in member's own assignment in the header.
     */
    public function beforeRender(EventInterface $event): void
    {
        parent::beforeRender($event);
        if (!isset($this->project, $this->role)) {
            return;
        }
        $stage = $this->viewBuilder()->getVar('stage') ?? $this->request->getQuery('stage');
        $stage = is_string($stage) && isset($this->stages[$stage]) ? $stage : $this->defaultStage();
        if ($this->viewBuilder()->getVar('allStages')) {
            $stage = null;
        }
        $unseen = $stage && $this->space && $this->viewBuilder()->isAutoLayoutEnabled()
            ? $this->activity($stage, false, null, true)[0] : [];
        $this->set([
            'projects' => $this->accessibleProjects(),
            'stages' => $this->stages,
            'space' => $this->space,
            'role' => $this->role,
            'memberDiscipline' => $this->discipline,
            'readOnly' => !$this->project->active || (is_string($stage) && isset($this->stages[$stage]) &&
                !StageLayout::active($this->stages[$stage])),
            'stage' => $stage, 'unseen' => $unseen,
        ]);
    }
}
