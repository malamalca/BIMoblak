<?php
declare(strict_types=1);

namespace App\Service;

use App\Lib\CdeRole;
use App\Lib\DocumentMetadata;
use App\Lib\Review\ReviewWorkflow;
use App\Model\Entity\Project;
use App\Model\Entity\User;
use App\Model\Table\ReviewEventsTable;
use App\Model\Table\UsersTable;
use Cake\ORM\Locator\LocatorAwareTrait;
use Closure;

/** Read-only projection of the register, review queue and team. No NAS requests. */
final class ProjectOverview
{
    use LocatorAwareTrait;

    /**
     * Use the project’s stage, path and revision access rules for all overview data.
     */
    public function __construct(
        private Project $project,
        private User $actor,
        private array $stages,
        private Closure $permits,
        private Closure $canReadRevision,
    ) {
    }

    /**
     * Build the overview for one stage or all accessible stages.
     */
    public function data(?string $stage): array
    {
        $scope = $stage === null ? $this->stages : [$stage => $this->stages[$stage]];
        $codes = array_keys($scope);
        $manage = $this->actor->manages($this->project->owner_id);
        $team = $this->team($scope, $manage);
        $owner = $this->fetchTable('Companies')->get($this->project->owner_id)->name;
        $sources = $codes ? $this->sources($codes) : [];
        [$counts, $tasks] = $codes ? $this->documents($codes) : [[], []];

        return compact('manage', 'owner', 'team', 'sources', 'counts', 'tasks');
    }

    /**
     * Count unique documents and group pending reviews and unresolved notes by revision.
     */
    private function documents(array $codes): array
    {
        $registered = $shared = $published = $reviews = $visible = [];
        $projectId = $this->project->id;
        $documents = $this->fetchTable('Documents')->find()->select(['id', 'stage', 'path'])
            ->where(['project_id' => $projectId, 'stage IN' => $codes]);
        foreach ($documents as $doc) {
            if (($this->permits)($doc->stage, $doc->path)) {
                $registered[$doc->id] = true;
            }
        }

        // Every readable revision contributes to the register once per document. Only
        // the current release pointers count, even after a later draft was submitted.
        $revisions = $this->fetchTable('Revisions')->find()->contain(['Documents'])
            ->select([
                'Revisions.id', 'Revisions.document_id', 'Revisions.number', 'Revisions.reviewer_id',
                'Revisions.review_result', 'Revisions.shared_at', 'Revisions.published_at',
                'Revisions.published_by', 'Revisions.purpose_code', 'Revisions.suitability',
                'Documents.id', 'Documents.stage', 'Documents.path', 'Documents.latest',
                'Documents.shared', 'Documents.published',
            ])
            ->where(['Documents.project_id' => $projectId, 'Documents.stage IN' => $codes])
            ->disableBufferedResults();
        foreach ($revisions as $revision) {
            if (!($this->canReadRevision)($revision)) {
                continue;
            }
            $doc = $revision->document;
            $visible[] = $revision->id;
            $registered[$doc->id] = true;
            if ($revision->number === $doc->shared) {
                $shared[$doc->id] = true;
            }
            if ($revision->number === $doc->published) {
                $published[$doc->id] = true;
            }
            if (ReviewWorkflow::pending($revision)) {
                $reviews[$revision->id] = true;
            }
        }

        $notes = [];
        $events = $this->fetchTable(ReviewEventsTable::class);
        foreach (array_chunk($visible, 500) as $batch) {
            foreach ($events->discussions($batch, true, true) as $thread) {
                if (!$thread->resolved) {
                    $notes[$thread->revision_id][] = $thread->id;
                }
            }
        }
        $counts = [
            'registered' => count($registered), 'shared' => count($shared), 'published' => count($published),
            'reviews' => count($reviews), 'notes' => array_sum(array_map('count', $notes)),
        ];
        $tasks = [];
        $ids = array_keys($reviews + $notes);
        foreach (array_chunk($ids, 500) as $batch) {
            $items = $this->fetchTable('Revisions')->find()->contain(['Documents'])
                ->where([
                    'Revisions.id IN' => $batch, 'Documents.project_id' => $projectId, 'Documents.stage IN' => $codes,
                ])
                ->disableBufferedResults();
            foreach ($items as $item) {
                if (($this->canReadRevision)($item)) {
                    $tasks[] = [
                        'id' => $item->id, 'created' => $item->created,
                        'stage' => $item->document->stage, 'number' => $item->number,
                        'label' => DocumentMetadata::label(DocumentMetadata::submitted($item)),
                        'pending' => isset($reviews[$item->id]), 'notes' => $notes[$item->id] ?? [],
                    ];
                }
            }
        }

        usort($tasks, static fn($a, $b) => $b['created'] <=> $a['created'] ?: ($b['id'] <=> $a['id']));

        return [$counts, $tasks];
    }

    /**
     * Return links to readable source revisions for the selected stages.
     */
    private function sources(array $codes): array
    {
        $links = $this->fetchTable('StageLinks')->find()->contain(['Revisions.Documents'])->where([
            'StageLinks.project_id' => $this->project->id, 'StageLinks.stage IN' => $codes,
            'Documents.project_id' => $this->project->id, 'Documents.stage IN' => array_keys($this->stages),
        ])->orderByDesc('StageLinks.id');

        return $links->all()->filter(fn($link) => ($this->canReadRevision)($link->revision))->toList();
    }

    /**
     * List assignments in scope, restricting non-managers to their own membership.
     */
    private function team(array $scope, bool $manage): array
    {
        $query = $this->fetchTable('ProjectsUsers')->find()->where(['project_id' => $this->project->id]);
        if (!$manage) {
            $query->where(['user_id' => $this->actor->id]);
        }
        $members = $query->all()->indexBy('user_id')->toArray();
        $users = $this->fetchTable(UsersTable::class)
            ->find('participants', owner: $this->project->owner_id, members: array_keys($members))
            ->contain(['Companies'])
            ->select(['Users.id', 'Users.name', 'Users.company_id', 'Users.role', 'Companies.name'])
            ->orderByAsc('Users.name');
        if (!$manage) {
            $users->where(['Users.id' => $this->actor->id]);
        }
        $rows = [];
        foreach ($users as $user) {
            $member = $members[$user->id] ?? null;
            $admin = $user->manages($this->project->owner_id);
            $role = $admin ? CdeRole::Administrator : CdeRole::tryFrom((string)$member?->cde_role);
            $discipline = $role === CdeRole::Contributor ? $member->cde_discipline : null;
            $phases = $admin ? $scope : array_intersect_key($scope, array_flip((array)$member?->cde_stages));
            if ($role === CdeRole::Contributor) {
                $phases = array_filter($phases, fn($layout) => in_array($discipline, $layout['disciplines'], true));
            }
            if (!$role || ($scope && !$phases)) {
                continue;
            }
            $rows[] = [
                'name' => $user->name, 'company' => $user->company->name, 'role' => CdeRole::labels()[$role->value],
                'discipline' => $discipline, 'stages' => array_keys($phases),
            ];
        }

        return $rows;
    }
}
