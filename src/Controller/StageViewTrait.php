<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\CdeRole;
use App\Lib\DocumentCatalog;
use App\Lib\Review\ReviewPolicy;
use App\Model\Table\ActivityLogsTable;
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
        $stage = $this->request->getQuery('stage');
        if ($stage === null || $stage === '') {
            $stage = $this->defaultStage();
        }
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
            // Handovers that wait for a decision of this member.
            'handoverCount' => $stage === null ? 0 : $this->fetchTable('Handovers')->find()->where([
                'project_id' => $id, 'stage' => $stage,
                'client_id' => $this->getCurrentUser()->id, 'decision IS' => null,
            ])->count(),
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
            // WIP rows and their action menus only describe the latest submission.
            if ($tab === 'shared') {
                $pointers[] = 'Revisions.number = Documents.shared';
            }
            if (in_array($tab, ['published', 'site'], true)) {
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
        $pendingUploads = [];
        if ($this->canWork && in_array($tab, ['documents', 'models', 'catalog'], true)) {
            $pendingUploads = $this->fetchTable(ActivityLogsTable::class)->pendingUploads($id, $stage, $latest);
            $this->set(compact('pendingUploads'));
        }
        if (in_array($tab, ['documents', 'models', 'catalog', 'shared', 'published', 'archive', 'activity'], true)) {
            $this->handoverStatuses($stage, $history);
        }
        if (in_array($tab, ['documents', 'models'], true)) {
            $this->set('names', $this->names($this->revisionActors($history)));
        }
        $reviews = array_filter($history, fn($r) => ReviewPolicy::mine($r, $this->role, $user->id));
        $this->set(compact('reviews', 'latest', 'currentStates'));
        if ($tab !== 'annotations') {
            $this->openNotes();
        }

        return compact('history', 'reviews', 'latest', 'pendingUploads');
    }

    /**
     * Resolve names for the visible revision events in one lookup per view.
     */
    private function revisionActors(array $revisions): array
    {
        return [
            ...array_column($revisions, 'author_id'),
            ...array_column($revisions, 'shared_by'),
            ...array_column($revisions, 'published_by'),
        ];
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
     * Set the counters shown next to the list of review threads.
     */
    private function annotationList(bool $countOnly): array
    {
        $result = $this->reviewThreads($countOnly);
        $open = array_filter($result['threads'], static fn($thread) => !$thread->resolved);
        $this->set('openCount', count($open));
        if ($countOnly) {
            $this->set('noteCounts', array_count_values(array_column($open, 'revision_id')));

            return [];
        }

        return $result;
    }
}
