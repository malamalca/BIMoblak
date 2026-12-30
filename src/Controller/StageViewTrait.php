<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\CdeRole;
use App\Lib\DocumentCatalog;
use App\Lib\DocumentMetadata;
use App\Lib\Review\ReviewPolicy;
use App\Model\Table\ReviewEventsTable;
use Cake\Cache\Cache;
use Cake\Http\Exception\ForbiddenException;

/** Stage navigation and the visible revision pointers behind its counters. */
trait StageViewTrait
{
    private bool $canWork;
    private bool $canApprove;

    /**
     * Check access to the selected stage and set the view permissions.
     */
    private function openStage(string $id): ?string
    {
        $this->openProject($id);
        $this->viewBuilder()->setTemplatePath('Documents')->setTemplate('index');
        $default = $this->role === CdeRole::Viewer && isset($this->stages['PZI'])
            ? 'PZI' : array_key_first($this->stages);
        $stage = $this->request->getQuery('stage') ?? $default;
        if ($stage !== null) {
            if (!is_string($stage)) {
                throw new ForbiddenException();
            }
            $this->stage($stage);
        }
        $this->canWork = $this->role->managesFiles() || $this->role === CdeRole::Contributor;
        $this->canApprove = $this->role->managesFiles() || $this->role === CdeRole::Reviewer;
        $this->set([
            'project' => $this->project,
            'discipline' => $this->discipline,
            'stage' => $stage,
            'site' => false,
            'canWork' => $this->canWork,
            'canApprove' => $this->canApprove,
        ]);

        return $stage;
    }

    /**
     * Index permitted working documents by path for the selected tab.
     */
    private function stageDocuments(string $id, string $stage, string $tab): array
    {
        $scope = ['project_id' => $id, 'stage' => $stage];
        $documents = [];
        if ($this->canWork && in_array($tab, ['documents', 'models', 'catalog'], true)) {
            foreach ($this->fetchTable('Documents')->find()->where($scope) as $document) {
                if ($this->permitsDocument($document)) {
                    $documents[$document->path] = $document;
                }
            }
            $this->set('reviewers', $this->participants($stage));
        }
        $this->set(compact('documents'));

        return $documents;
    }

    /**
     * Collect visible revisions and counters for stage navigation.
     */
    private function stageData(string $id, ?string $stage, string $tab): array
    {
        $this->set('tab', $tab);
        if ($stage === null) {
            $this->set('reviews', []);

            return [];
        }
        $history = $latest = $currentStates = [];
        $revisions = $this->fetchTable('Revisions')->find()->contain(['Documents'])
            ->where(['Documents.project_id' => $id, 'Documents.stage' => $stage])
            ->orderByDesc('Revisions.created')->orderByDesc('Revisions.number');
        // History and archive need superseded revisions. Other views need current pointers
        // and the latest review for the navigation counter.
        if ($tab === 'archive') {
            $revisions->where(['OR' => [
                'Revisions.number = Documents.latest',
                ['Revisions.number != Documents.shared', 'Revisions.number != Documents.published'],
            ]]);
        } elseif (!in_array($tab, ['activity', 'catalog'], true)) {
            $pointers = ['Revisions.number = Documents.latest'];
            if (in_array($tab, ['documents', 'models', 'shared'], true)) {
                $pointers[] = 'Revisions.number = Documents.shared';
            }
            if (in_array($tab, ['documents', 'models', 'published', 'site'], true)) {
                $pointers[] = 'Revisions.number = Documents.published';
            }
            $revisions->where(['OR' => $pointers]);
        }
        foreach ($revisions as $revision) {
            if ($this->canReadRevision($revision)) {
                $history[] = $revision;
                if ($revision->number === $revision->document->latest) {
                    $latest[$revision->document_id] = $revision;
                }
                $states = DocumentCatalog::states($revision);
                if (!in_array('archive', $states, true)) {
                    foreach ($states as $state) {
                        $currentStates[$revision->document_id][$state] = $revision;
                    }
                }
            }
        }
        $user = $this->getCurrentUser();
        $reviews = array_filter($history, fn($r) => ReviewPolicy::mine($r, $this->role, $user->id));
        $this->set(compact('reviews', 'latest', 'currentStates'));
        if ($tab !== 'annotations') {
            $this->openNotes();
        }

        return compact('history', 'reviews', 'latest');
    }

    /**
     * Count open annotations once per change. Every comment, decision and release adds a log record,
     * so the newest records and the member's own access identify the result.
     */
    private function openNotes(): void
    {
        $newest = static fn($table, array $scope) => $table->find()->select(['id'])->where($scope)
            ->orderByDesc('id')->disableHydration()->first()['id'] ?? 0;
        $key = 'notes_' . hash('sha256', serialize([
            $this->project->id, $this->getCurrentUser()->id, $this->role, $this->discipline, $this->stages,
            $newest($this->fetchTable(ReviewEventsTable::class), []),
            array_map(fn($stage) => $newest($this->fetchTable('ActivityLogs'), [
                'project_id' => $this->project->id, 'stage' => $stage,
            ]), array_map(strval(...), array_keys($this->stages))),
        ]));
        $counts = Cache::remember($key, function (): array {
            $this->annotationList(true);

            return [$this->viewBuilder()->getVar('openCount'), $this->viewBuilder()->getVar('noteCounts')];
        }, 'cde_index');
        $this->set(['openCount' => $counts[0], 'noteCounts' => $counts[1]]);
    }

    /**
     * Search the project's accessible snapshots across stages, including superseded revisions.
     */
    private function annotationList(bool $countOnly): array
    {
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
        $revisions = $files = [];
        foreach ($query as $revision) {
            if ($this->canReadRevision($revision)) {
                $revisions[$revision->id] = $revision;
                if (!$countOnly) {
                    $files[$revision->id] = DocumentMetadata::label(DocumentMetadata::submitted($revision));
                }
            }
        }
        $threads = $table->discussions(array_keys($revisions), $countOnly);
        $open = array_filter($threads, static fn($thread) => !$thread->resolved);
        $this->set('openCount', count($open));
        if ($countOnly) {
            $this->set('noteCounts', array_count_values(array_column($open, 'revision_id')));

            return [];
        }

        return compact('threads', 'revisions', 'files');
    }
}
