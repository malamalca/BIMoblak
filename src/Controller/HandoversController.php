<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\CdeRole;
use App\Lib\DocumentMetadata;
use App\Lib\StageLayout;
use App\Lib\StorageException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;

/** A project manager approves a set of revisions and the client accepts or rejects it. */
class HandoversController extends PortalController
{
    use StageViewTrait;

    // PHP reads at most 1000 form fields by default.
    private const PRESELECTED = 900;

    /**
     * List the handovers of a stage, with the approval form for managers.
     */
    public function index(string $id): void
    {
        $this->request->allowMethod('get');
        $stage = $this->openStage($id);
        $this->members();
        $this->stageData($id, $stage, 'handovers');
        if ($stage === null) {
            return;
        }
        $handovers = $this->fetchTable('Handovers')->find()->where(['project_id' => $id, 'stage' => $stage])
            ->orderByDesc('approved')->orderByAsc('id')->all()->toList();
        $revisions = [];
        $ids = array_values(array_unique(array_merge([], ...array_column($handovers, 'revisions'))));
        foreach (array_chunk($ids, 500) as $part) {
            $revisions += $this->fetchTable('Revisions')->find()->contain(['Documents'])
                ->where(['Revisions.id IN' => $part, 'Documents.project_id' => $id])->all()
                ->indexBy('id')->toArray();
        }
        $readable = array_filter($revisions, $this->canReadRevision(...));
        $names = $this->names([
            ...array_column($handovers, 'approved_by'), ...array_column($handovers, 'client_id'),
        ]);
        $options = $clients = [];
        $canCreate = $this->role->managesFiles() && $this->project->active &&
            StageLayout::active($this->stages[$stage]);
        if ($canCreate) {
            $options = $this->published($stage);
            $clients = $this->clients($stage);
        }
        $selected = count($options) > self::PRESELECTED ? [] : array_keys($options);
        $this->set(compact(
            'handovers',
            'revisions',
            'readable',
            'names',
            'canCreate',
            'options',
            'clients',
            'selected',
        ));
    }

    /**
     * Approve the exact revisions shown in the form and pass them to the client.
     */
    public function approve(string $id, string $stage): ?Response
    {
        $this->request->allowMethod('post');
        $this->openProject($id);
        $this->requireActive($stage);
        if (!$this->role->managesFiles()) {
            throw new ForbiddenException();
        }
        $data = $this->request->getData();
        try {
            $client = $data['client_id'] ?? null;
            if (!is_string($client) || !isset($this->clients($stage)[$client])) {
                throw new StorageException(__('Choose the client or their representative.'));
            }
            $revisions = array_values(array_unique(array_filter((array)($data['revisions'] ?? []), is_string(...))));
            if (array_diff($revisions, array_keys($this->published($stage)))) {
                throw new StorageException(__('Document changed. Reload and try again.'));
            }
            /** @var \App\Model\Table\HandoversTable $handovers */
            $handovers = $this->fetchTable('Handovers');
            $handovers->approve(
                $id,
                $stage,
                $data['title'] ?? null,
                $data['criteria'] ?? null,
                $revisions,
                $client,
                $this->getCurrentUser()->id,
            );
            $this->Flash->success(__('Handover approved.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $stage]]);
    }

    /**
     * Only the named client can decide. This also works after the stage is complete.
     */
    public function decide(string $id, string $handoverId): ?Response
    {
        $this->request->allowMethod('post');
        $this->openProject($id);
        $this->members();
        /** @var \App\Model\Table\HandoversTable $handovers */
        $handovers = $this->fetchTable('Handovers');
        $handover = $handovers->find()->where(['id' => $handoverId, 'project_id' => $id])->firstOrFail();
        $this->stage($handover->stage);
        if ($handover->client_id !== $this->getCurrentUser()->id) {
            throw new ForbiddenException();
        }
        try {
            $handovers->decide(
                $handover,
                $this->request->getData('decision'),
                $this->request->getData('comment'),
            );
            $this->Flash->success(__('Decision saved.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $handover->stage]]);
    }

    /**
     * Site viewers see only construction releases, never the record of a whole stage.
     */
    private function members(): void
    {
        if ($this->role === CdeRole::Viewer) {
            throw new ForbiddenException();
        }
    }

    /**
     * The approver cannot also accept the handover.
     *
     * @return array<string, string>
     */
    private function clients(string $stage): array
    {
        return array_diff_key($this->participants($stage), [$this->getCurrentUser()->id => true]);
    }

    /**
     * List the currently published revisions of a stage.
     *
     * @return array<string, string>
     */
    private function published(string $stage): array
    {
        $revisions = $this->fetchTable('Revisions')->find()->contain(['Documents'])->where([
            'Documents.project_id' => $this->project->id, 'Documents.stage' => $stage,
            'Revisions.number = Documents.published',
        ])->orderByAsc('Documents.path');
        $options = [];
        foreach ($revisions as $revision) {
            if ($this->canReadRevision($revision)) {
                $options[$revision->id] = DocumentMetadata::label(DocumentMetadata::submitted($revision)) .
                    sprintf(' · R%02d · %s', $revision->number, basename($revision->storage_path));
            }
        }

        return $options;
    }
}
