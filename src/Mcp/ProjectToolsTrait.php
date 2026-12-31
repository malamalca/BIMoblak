<?php
declare(strict_types=1);

namespace App\Mcp;

use App\Lib\CdeRole;
use App\Mcp\Exception\ToolException;
use App\Model\Entity\Project;
use App\Model\Table\ProjectsTable;
use App\Model\Table\ProjectsUsersTable;
use App\Model\Table\UsersTable;
use App\Policy\ProjectPolicy;
use App\Service\ProjectOverview;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Utility\Hash;

trait ProjectToolsTrait
{
    /**
     * Summarize the visible stages or one selected stage, with open reviews and annotations as tasks.
     */
    private function dashboard(?string $stage, array $args): array
    {
        $overview = new ProjectOverview(
            $this->project,
            $this->user,
            $this->stages,
            $this->permits(...),
            $this->canReadRevision(...),
        );
        $data = $overview->data($stage);

        return [
            'company' => ['id' => $this->project->owner_id, 'name' => $data['owner']],
            'team' => $data['team'], 'counts' => (object)$data['counts'], 'tasks' => $this->page($data['tasks'], $args),
        ];
    }

    /**
     * Create a project in a company managed by the administrator.
     */
    private function createProject(array $args): array
    {
        $company = $args['company_id'] ?? $this->user->company_id;
        if ($company === null) {
            throw new ToolException('Supply company_id. Read it with get_cde_overview of a project in this company.');
        }
        if (
            !$this->user->manages($company) ||
            !$this->fetchTable('Companies')->exists(['id' => $company, 'active' => true])
        ) {
            throw new ForbiddenException();
        }
        $project = $this->fetchTable(ProjectsTable::class)->newEmptyEntity();
        $project->owner_id = $company;

        return $this->saveProject($project, $args + ['active' => true]);
    }

    /**
     * Change the details of an existing project. This is the only way to reactivate a closed one.
     */
    private function updateProject(array $args): array
    {
        if (!(new ProjectPolicy())->canUser($this->user, $this->project)) {
            throw new ForbiddenException();
        }

        return $this->saveProject($this->project, $args);
    }

    /**
     * Validate and store the supplied project fields.
     */
    private function saveProject(Project $project, array $args): array
    {
        $table = $this->fetchTable(ProjectsTable::class);
        $data = array_intersect_key($args, array_flip(['no', 'title', 'active']));
        $table->patchEntity($project, array_map(static fn($v) => is_string($v) ? trim($v) : $v, $data));
        if (!$table->save($project)) {
            throw self::invalid($project);
        }

        return ['project_id' => $project->id] + $project->extract(['no', 'title', 'active']);
    }

    /**
     * Report the validation messages shown in the portal form.
     */
    private static function invalid(EntityInterface $entity): ToolException
    {
        return new ToolException(implode(' ', array_unique(Hash::flatten($entity->getErrors()))) ?: 'Invalid data.');
    }

    /**
     * List assignments and people of the company who can still be added.
     */
    private function members(array $args): array
    {
        $table = $this->fetchTable(ProjectsUsersTable::class);
        $id = $this->project->id;
        $rows = $assigned = [];
        $query = $table->find()->contain(['Users.Companies'])->where(['project_id' => $id])->orderByAsc('Users.name');
        foreach ($query as $member) {
            $assigned[] = $member->user_id;
            $rows[] = [
                'user_id' => $member->user_id, 'name' => $member->user->name,
                'company' => $member->user->company?->name, 'active' => (bool)$member->user->active,
                'role' => $member->cde_role, 'stages' => $member->cde_stages, 'discipline' => $member->cde_discipline,
            ];
        }
        $candidates = $this->fetchTable(UsersTable::class)->find('active')->select(['Users.id', 'Users.name'])
            ->where(['Users.company_id' => $this->project->owner_id, 'Users.role' => 'member'])
            ->orderByAsc('Users.name');
        if ($assigned) {
            $candidates->where(['Users.id NOT IN' => $assigned]);
        }
        $people = [];
        foreach ($candidates as $person) {
            $people[] = ['user_id' => $person->id, 'name' => $person->name];
        }

        return $this->page($rows, $args) + [
            'candidates' => $people, 'available_stages' => array_keys(CdeRole::stages()),
            'disciplines' => $table->disciplinesFor($id),
        ];
    }

    /**
     * Add, change or remove one explicit project assignment.
     */
    private function changeMember(string $name, array $args): array
    {
        $table = $this->fetchTable(ProjectsUsersTable::class);
        $key = ['project_id' => $this->project->id, 'user_id' => $args['user_id']];
        $member = $table->find()->where($key)->first();
        if ($name === 'remove_cde_member') {
            $table->deleteOrFail($member ?? throw new ForbiddenException());

            return ['user_id' => $args['user_id'], 'removed' => true];
        }
        $previous = $member?->extract(['cde_role', 'cde_stages', 'cde_discipline']);
        $member ??= $table->newEmptyEntity();
        $saved = $table->assign($this->project, $member, $args['user_id'], [
            'cde_role' => $args['role'], 'cde_stages' => $args['stages'], 'cde_discipline' => $args['discipline'] ?? '',
        ]);
        if (!$saved) {
            throw self::invalid($member);
        }

        return compact('previous') + [
            'user_id' => $member->user_id, 'role' => $member->cde_role, 'stages' => $member->cde_stages,
            'discipline' => $member->cde_discipline,
        ];
    }
}
