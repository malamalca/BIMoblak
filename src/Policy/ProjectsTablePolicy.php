<?php
declare(strict_types=1);

namespace App\Policy;

use App\Lib\CdeRole;
use App\Model\Entity\User;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;

class ProjectsTablePolicy
{
    use LocatorAwareTrait;

    /**
     * Limit results to active companies and projects the user manages or belongs to.
     *
     * @param \Cake\ORM\Query\SelectQuery<\App\Model\Entity\Project> $projects Project query.
     * @return \Cake\ORM\Query\SelectQuery<\App\Model\Entity\Project>
     */
    public function scopeIndex(User $user, SelectQuery $projects): SelectQuery
    {
        $companies = $this->fetchTable('Companies')->find()->select('id')->where(['active' => true]);
        $projects->where(['Projects.owner_id IN' => $companies]);
        if ($user->isSystem()) {
            return $projects;
        }

        $members = $this->fetchTable('ProjectsUsers')->find()->select('project_id')
            ->where(['user_id' => $user->id, 'cde_role IN' => array_column(CdeRole::cases(), 'value')]);
        $filter = ['Projects.id IN' => $members];
        if ($user->isAdmin()) {
            $filter['Projects.owner_id'] = $user->company_id;
        }

        return $projects->where(['OR' => $filter]);
    }
}
