<?php
declare(strict_types=1);

namespace App\Policy;

use App\Model\Entity\Project;
use App\Model\Entity\User;
use App\Model\Table\ProjectsTable;
use Cake\ORM\Locator\LocatorAwareTrait;

class ProjectPolicy
{
    use LocatorAwareTrait;

    /**
     * Apply the project list restrictions to a direct project request.
     */
    public function canView(User $user, Project $project): bool
    {
        $query = $this->fetchTable(ProjectsTable::class)->find()->where(['Projects.id' => $project->id]);

        return (new ProjectsTablePolicy())->scopeIndex($user, $query)->count() === 1;
    }

    /**
     * Require management rights in the project’s company to change membership.
     */
    public function canUser(User $user, Project $project): bool
    {
        return $user->manages($project->owner_id) && $this->canView($user, $project);
    }
}
