<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\CdeRole;
use App\Lib\DocumentCatalog;
use App\Lib\DocumentMetadata;
use App\Lib\Issue;
use App\Lib\LinkedDocuments;
use App\Lib\Register;
use App\Lib\Storage\StorageInterface;
use App\Lib\StorageException;
use App\Lib\Workflow;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;

class DocumentsController extends PortalController
{
    use StageViewTrait;
    use WorkingFilesTrait;

    /**
     * @inheritDoc
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->viewBuilder()->setClassName('Portal')->setLayout('portal');
    }

    /** Project landing page, register and revision history. */
    public function index(?string $id = null): ?Response
    {
        $this->request->allowMethod('get');
        if (!$id) {
            $projects = $this->accessibleProjects();
            if (!$projects) {
                $this->viewBuilder()->setTemplate('empty');

                return null;
            }

            return $this->redirect(['controller' => 'Documents', 'action' => 'index', $projects[0]->id]);
        }
        if (in_array($this->request->getQuery('tab'), ['team', 'overview'], true)) {
            $this->openProject($id);

            return $this->redirect([
                'controller' => 'Projects', 'action' => 'overview', $id,
                '?' => ['stage' => $this->request->getQuery('stage')],
            ]);
        }
        $stage = $this->openStage($id);
        // Bookmarks made before the feed and discussion pages had their own actions.
        $landing = $this->canWork ? 'documents' : ($this->canApprove ? 'reviews' : 'published');
        $tab = $this->request->getQuery('tab', $landing);
        if (in_array($tab, ['notifications', 'audit', 'annotations'], true)) {
            $target = $tab === 'annotations'
                ? ['controller' => 'Reviews', 'action' => 'annotations']
                : ['controller' => 'Notifications', 'action' => $tab === 'audit' ? 'audit' : 'index'];

            return $this->redirect($target + [$id, '?' => $this->request->getQueryParams()]);
        }
        if (!is_string($tab)) {
            throw new ForbiddenException();
        }
        if ($tab === 'storage') {
            $this->Authorization->authorize($this->project, 'user');

            return $this->redirect([
                'controller' => 'Projects', 'action' => 'storage', $id,
                '?' => ['stage' => $stage],
            ]);
        }
        // Keep bookmarked exports and viewer register links working.
        $tab = match ($tab) {
            'published', 'site' => $tab,
            'exports' => $this->canWork ? 'catalog' : $landing,
            'documents', 'models', 'trash' => $this->canWork ? $tab : $landing,
            'reviews' => $this->canApprove ? $tab : $landing,
            'catalog', 'archive', 'activity', 'shared' => $this->canWork || $this->canApprove ? $tab : $landing,
            default => $landing,
        };
        if (in_array($tab, ['documents', 'models', 'trash'], true)) {
            $this->workingFiles($id, $stage, $tab);

            return null;
        }
        $data = $this->stageData($id, $stage, $tab);
        if ($stage === null) {
            return null;
        }
        $scope = ['project_id' => $id, 'stage' => $stage];
        $documents = $this->stageDocuments($id, $stage, $tab);
        $exports = $this->canWork && $tab === 'catalog'
            ? $this->exports($scope, $stage, $documents, $data['latest']) : [];
        $this->set(compact('exports'));
        $this->registerRows($stage, $tab, $data, $documents, $exports);

        return null;
    }

    /**
     * Match scanned export files to registered documents and their latest revisions.
     */
    private function exports(array $scope, string $stage, array $documents, array $latest): array
    {
        $exports = [];
        $matches = $scanFailures = [];
        $layout = $this->stages[$stage];
        foreach ($this->fetchTable('Entries')->find()->where($scope) as $entry) {
            if (
                !$this->permits($stage, $entry->path) || !Register::isExport($entry->path, $layout) ||
                $entry->is_folder || !Register::workingFile($entry->path)
            ) {
                continue;
            }
            if ($entry->read_failed) {
                $scanFailures[] = $entry->path;
            }
            if ($entry->ready && $entry->checksum && !isset($documents[$entry->path])) {
                $key = Register::matchKey($stage, $layout, $entry->path, $entry->checksum);
                $matches[$key][] = $entry->path;
            }
            if (isset($documents[$entry->path])) {
                $exports[$entry->path] = $entry;
            }
        }
        $suggestions = [];
        foreach ($documents as $doc) {
            $last = $latest[$doc->id] ?? null;
            if ($last && !isset($exports[$doc->path]) && Register::isExport($doc->path, $layout)) {
                $key = Register::matchKey($stage, $layout, $doc->path, $last->checksum);
                $suggestions[$doc->id] = $matches[$key] ?? [];
            }
        }
        $this->set(compact('scanFailures', 'suggestions'));

        return $exports;
    }

    /**
     * Prepare the register rows for the selected stage and tab.
     */
    private function registerRows(string $stage, string $tab, array $data, array $documents, array $exports): void
    {
        $history = $data['history'];
        $rows = match ($tab) {
            'reviews' => $data['reviews'],
            'activity' => $history,
            'shared', 'published', 'archive' => array_filter(
                $history,
                fn($r) => in_array($tab, DocumentCatalog::states($r), true),
            ),
            default => [],
        };
        $site = $tab === 'site' || ($this->role === CdeRole::Viewer && $tab === 'published');
        if ($site) {
            $rows = array_filter($history, Issue::construction(...));
            usort($rows, static fn($a, $b) => $b->published_at <=> $a->published_at);
            $this->response = $this->response->withHeader('Cache-Control', 'private, no-store');
        }
        $lists = ['catalog', 'activity', 'archive', 'shared', 'published', 'reviews'];
        if ($site || in_array($tab, $lists, true)) {
            $layout = $this->stages[$stage];
            $filters = array_fill_keys(['q', 'state', 'discipline', 'type', 'purpose'], '');
            if ($tab !== 'reviews') {
                $fields = array_keys($filters);
                if (!$site && in_array($tab, ['shared', 'published'], true)) {
                    $fields = array_diff($fields, ['state']);
                }
                foreach ($fields as $key) {
                    $value = $this->request->getQuery($key);
                    $filters[$key] = is_string($value) ? $value : '';
                }
                $this->set('filters', $filters);
            }
            if ($tab === 'catalog') {
                $catalog = DocumentCatalog::rows(
                    $documents,
                    $history,
                    $layout,
                    $filters['state'],
                    $exports,
                    $this->space?->scanned !== null,
                    $data['pendingUploads'],
                );
                $names = $this->names(array_map(static fn($row) => $row['metadata']['responsible_id'], $catalog));
                $catalog = DocumentCatalog::filter($catalog, $filters, $names);
                $conflicts = DocumentCatalog::conflicts($documents, $layout);
                $catalog = $this->pageRows($catalog);
                if ($this->role->managesFiles()) {
                    $ids = [];
                    foreach ($catalog as $row) {
                        if ($row['doc']->source_type === LinkedDocuments::COMPOSITES && $row['doc']->source_link) {
                            $ids[] = $row['doc']->source_link;
                        }
                    }
                    if ($ids) {
                        $this->set('compositeLinks', $this->fetchTable('SourceLinks')->find()
                            ->select(['id', 'synced', 'active'])->where(['id IN' => $ids])
                            ->all()->indexBy('id')->toArray());
                    }
                }
                $this->set(compact('catalog', 'names', 'conflicts'));
            } else {
                $actors = [];
                foreach ($rows as $revision) {
                    $actors[] = $revision->document_metadata['responsible_id'] ?? null;
                    if (!$site) {
                        array_push($actors, $revision->author_id, $revision->shared_by, $revision->published_by);
                    }
                }
                $names = $this->names($actors);
                if (!$site || array_diff($filters, [''])) {
                    $rows = DocumentCatalog::filter(DocumentCatalog::revisionRows($rows, $layout), $filters, $names);
                    if ($site) {
                        $rows = array_column($rows, 'revision');
                    }
                }
                $this->set('names', $names);
            }
        }
        if (!$site && $tab !== 'catalog' && $tab !== 'reviews') {
            $rows = $this->pageRows($rows);
        }
        $this->set(compact('rows', 'site'));
    }

    /**
     * Render one page. Filters match submitted metadata and permissions, so they run before paging.
     */
    private function pageRows(array $rows): array
    {
        $total = count($rows);
        $pageCount = max(1, (int)ceil($total / 100));
        $page = min($pageCount, max(1, (int)$this->request->getQuery('page', '1')));
        $this->set(compact('total', 'page', 'pageCount'));

        return array_slice($rows, ($page - 1) * 100, 100, true);
    }

    /**
     * The UUID is stable across path changes. Restrict draft metadata to working-file readers.
     */
    public function document(string $id, string $documentId): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $this->openProject($id);
        /** @var \App\Model\Table\DocumentsTable $table */
        $table = $this->fetchTable('Documents');
        $doc = $table->find()->where(['id' => $documentId, 'project_id' => $id])->firstOrFail();
        $stage = $doc->stage;
        $this->stage($stage);
        $layout = $this->stages[$stage];
        $discipline = DocumentMetadata::discipline($doc->path, $layout);
        $editable = $this->permitsDocument($doc);
        if ($this->request->is('post')) {
            $this->requireActive($stage);
        }
        $this->set('origin', $this->origin($doc));
        $rows = [];
        $actors = [];
        $query = $this->fetchTable('Revisions')->find()->contain(['Documents'])
            ->where(['Revisions.document_id' => $doc->id])->orderByDesc('Revisions.number');
        foreach ($query as $revision) {
            if ($this->canReadRevision($revision)) {
                $rows[] = $revision;
                array_push($actors, $revision->author_id, $revision->shared_by, $revision->published_by);
                $actors[] = $revision->document_metadata['responsible_id'] ?? null;
            }
        }
        if (!$editable && (!$rows || $this->request->is('post'))) {
            throw new ForbiddenException();
        }
        $this->handoverStatuses($stage, $rows);
        $proposed = $this->request->getQuery('relink');
        if (
            !$editable || !is_string($proposed) || !$this->permits($stage, $proposed) || !$rows ||
            !$this->fetchTable('Entries')->exists([
                'project_id' => $id, 'stage' => $stage, 'path_key' => hash('sha256', $stage . '/' . $proposed),
                'ready' => true, 'checksum' => $rows[0]->checksum,
            ])
        ) {
            $proposed = null;
        }
        $this->set('proposed', $proposed);
        $metadata = $editable ? DocumentMetadata::current($doc) : DocumentMetadata::submitted($rows[0]);
        if ($doc->source_link && $this->role->managesFiles()) {
            $this->set('sourceLink', $this->fetchTable('SourceLinks')->find()
                ->select(['id', 'active'])->where(['id' => $doc->source_link])->first());
        }
        if (!$doc->source_link && $this->role->managesFiles() && $editable && $doc->shared) {
            $this->set('sharedRevision', array_find($rows, fn($row) => $row->number === $doc->shared));
            $this->set('publicToken', $table::publicToken($doc));
            $this->setResponse($this->response->withHeader('Cache-Control', 'private, no-store'));
        }
        $actors[] = $metadata['responsible_id'];
        $names = $this->names($actors);
        $people = $sources = $outputs = $references = [];
        $isExport = Register::isExport($doc->path, $layout);
        if ($editable) {
            $people = $this->participants($stage, $discipline);
            [$sources, $outputs] = $this->relatedFiles($doc, $layout, $discipline);
            $chosen = $this->request->getData('reference_revision_id');
            $references = $this->revisionReferences(
                $doc,
                '',
                is_string($chosen) && $chosen !== '' ? $chosen : $metadata['reference_revision_id'],
            );
        }
        if ($this->request->is('post')) {
            try {
                $data = $this->request->getData();
                if ((string)$doc->edit_version !== ($data['edit_version'] ?? null)) {
                    throw new StorageException(__('Document changed. Reload and try again.'));
                }
                $values = DocumentMetadata::validate($data, $people, $sources, $references, $metadata);
                $path = $this->relinkPath($doc, $data['path'] ?? $doc->path, $layout, $discipline);
                $this->saveDetails($doc, $values, $path);
                $this->Flash->success(__('Document details saved.'));

                return $this->redirect(['controller' => 'Documents', 'action' => 'document', $id, $doc->id]);
            } catch (StorageException $e) {
                $this->Flash->error($e->getMessage());
            }
        }
        $this->set(compact(
            'id',
            'doc',
            'stage',
            'discipline',
            'metadata',
            'editable',
            'people',
            'sources',
            'outputs',
            'references',
            'isExport',
            'rows',
            'names',
        ));
        $this->set([
            'project' => $this->project,
            'canApprove' => $this->role->managesFiles() || $this->role === CdeRole::Reviewer,
        ]);

        return null;
    }

    /**
     * Find revisions for the reference field, restricted to those the signed-in user may read.
     */
    public function references(string $id, string $documentId): Response
    {
        $this->request->allowMethod('get');
        $this->openProject($id);
        $doc = $this->fetchTable('Documents')->find()
            ->where(['id' => $documentId, 'project_id' => $id])->firstOrFail();
        $this->stage($doc->stage);
        if (!$this->permitsDocument($doc)) {
            throw new ForbiddenException();
        }
        $search = $this->request->getQuery('q');
        $options = [];
        foreach ($this->revisionReferences($doc, is_string($search) ? $search : '') as $value => $text) {
            $options[] = compact('value', 'text');
        }

        return $this->response->withType('json')->withHeader('Cache-Control', 'private, no-store')
            ->withStringBody(json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Assign a permanent identifier without taking a snapshot.
     */
    public function register(string $id, string $code): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $path = $this->workingPath($code, $this->request->getData('path'));
        try {
            $root = $this->stageRoot($this->stage($code));
            $doc = $this->withStorage(function (StorageInterface $fs) use ($root, $id, $code, $path) {
                $fs->metadata($root . '/01_WIP/' . $path);

                return (new Workflow($fs, dirname($root)))->register($id, $code, $path, $this->getCurrentUser()->id);
            });
            $this->Flash->success(__('Document registered. No revision was created.'));

            return $this->redirect(['controller' => 'Documents', 'action' => 'document', $id, $doc->id]);
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['controller' => 'Documents', 'action' => 'index', $id, '?' => [
            'stage' => $code, 'folder' => dirname($path) === '.' ? '' : dirname($path),
        ]]);
    }
}
