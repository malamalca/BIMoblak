<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\Project;
use Cake\Database\Driver\Sqlite;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * @extends \Cake\ORM\Table<array{}, \App\Model\Entity\Project>
 */
class ProjectsTable extends Table
{
    use LocatorAwareTrait;

    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->belongsTo('Companies', ['foreignKey' => 'owner_id']);
        $this->hasOne('Spaces', ['className' => 'Spaces', 'foreignKey' => 'project_id']);
    }

    /**
     * @inheritDoc
     */
    public function validationDefault(Validator $validator): Validator
    {
        return $validator->requirePresence(['no', 'title'], 'create')
            ->scalar('no')->notEmptyString('no')->maxLength('no', 64)
            ->scalar('title')->notEmptyString('title')->maxLength('title', 255)->boolean('active')
            ->date('retain_until', ['ymd'], 'Vnesite veljaven datum hrambe.')->allowEmptyDate('retain_until');
    }

    /**
     * @inheritDoc
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->isUnique(['no', 'owner_id'], 'Oznaka projekta je že v uporabi.'), ['errorField' => 'no']);

        return $rules;
    }

    /**
     * Remove dependent records in foreign-key order. Storage files and shared accounts stay intact.
     */
    public function deleteProject(Project $project): bool
    {
        return $this->getConnection()->transactional(function () use ($project): bool {
            $query = $this->find()->where(['id' => $project->id, 'owner_id' => $project->owner_id]);
            if (!$this->getConnection()->getDriver() instanceof Sqlite) {
                $query->epilog('FOR UPDATE');
            }
            $current = $query->first();
            if (!$current || $current->no !== $project->no || $current->retained()) {
                return false;
            }

            $scope = ['project_id' => $current->id];
            $logs = $this->fetchTable('ActivityLogs');
            $this->fetchTable('Notifications')->deleteAll([
                'activity_id IN' => $logs->find()->select('id')->where($scope),
            ]);
            $logs->deleteAll($scope);
            $this->fetchTable('StageLinks')->deleteAll($scope);

            $documents = $this->fetchTable('Documents');
            $revisions = $this->fetchTable('Revisions');
            $versions = ['document_id IN' => $documents->find()->select('id')->where($scope)];
            $this->fetchTable('ReviewEvents')->deleteAll([
                'revision_id IN' => $revisions->find()->select('id')->where($versions),
            ]);
            $revisions->deleteAll($versions);
            $this->fetchTable('SourceLinks')->deleteAll([
                'id IN' => $documents->find()->select('source_link')->where($scope + ['source_link IS NOT' => null]),
            ]);
            $documents->deleteAll($scope);
            foreach (['Handovers', 'Entries', 'SmbAssignments', 'ProjectsUsers', 'Spaces'] as $alias) {
                $this->fetchTable($alias)->deleteAll($scope);
            }

            return $this->delete($current, ['atomic' => false]);
        });
    }
}
