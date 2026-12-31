<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Lib\CdeRole;
use App\Model\Entity\Project;
use App\Model\Entity\ProjectsUser;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Validation\Validation;
use Cake\Validation\Validator;

/**
 * ProjectsUsers Model
 *
 * @extends \Cake\ORM\Table<array{}, \App\Model\Entity\ProjectsUser>
 * @property \Cake\ORM\Association\BelongsTo $Projects
 * @property \Cake\ORM\Association\BelongsTo $Users
 * @method \App\Model\Entity\ProjectsUser newEmptyEntity()
 * @method \App\Model\Entity\ProjectsUser newEntity(array $data, array $options = [])
 * @method \App\Model\Entity\ProjectsUser[] newEntities(array $data, array $options = [])
 * @method \App\Model\Entity\ProjectsUser get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \App\Model\Entity\ProjectsUser findOrCreate($search, array<array-key, mixed>|callable|null $callback = null, $options = [])
 * @method \App\Model\Entity\ProjectsUser patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 * @method \App\Model\Entity\ProjectsUser[] patchEntities(iterable $entities, array $data, array $options = [])
 * @method \App\Model\Entity\ProjectsUser|false save(\Cake\Datasource\EntityInterface $entity, $options = [])
 * @method \App\Model\Entity\ProjectsUser saveOrFail(\Cake\Datasource\EntityInterface $entity, $options = [])
 */
class ProjectsUsersTable extends Table
{
    use LocatorAwareTrait;

    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('projects_users');
        $this->getSchema()->setColumnType('cde_stages', 'json');
        $this->setDisplayField('id');
        $this->setPrimaryKey('id');

        $this->belongsTo('Projects', [
            'foreignKey' => 'project_id',
            'className' => 'Projects',
        ]);
        $this->belongsTo('Users', [
            'foreignKey' => 'user_id',
            'className' => 'Users',
        ]);
    }

    /**
     * Default validation rules.
     *
     * @param \Cake\Validation\Validator $validator Validator instance.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->uuid('id')
            ->allowEmptyString('id', null, 'create')
            ->notEmptyString('project_id')
            ->notEmptyString('user_id')
            ->allowEmptyString('cde_role')
            ->inList('cde_role', array_column(CdeRole::cases(), 'value'))
            ->allowEmptyString('cde_discipline')
            ->add('cde_discipline', 'validCode', ['rule' => CdeRole::validDiscipline(...)]);

        return $validator;
    }

    /**
     * Returns a rules checker object that will be used for validating
     * application integrity.
     *
     * @param \Cake\ORM\RulesChecker $rules The rules object to be modified.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->existsIn(['project_id'], 'Projects'), ['errorField' => 'project_id']);
        $rules->add($rules->existsIn(['user_id'], 'Users'), ['errorField' => 'user_id']);

        $rules->add($rules->isUnique(['project_id', 'user_id']), 'uniqueMember', ['errorField' => 'user_id']);
        $rules->add(
            static fn($member): bool => !$member->cde_role || (is_array($member->cde_stages) &&
                $member->cde_stages && array_all(
                    $member->cde_stages,
                    static fn($code): bool => is_string($code) && isset(CdeRole::stages()[$code]),
                )),
            'memberStages',
            ['errorField' => 'cde_stages', 'message' => 'Izberite vsaj eno fazo.'],
        );
        $rules->add(
            fn($member): bool => (!$member->cde_discipline && $member->cde_role !== CdeRole::Contributor->value) ||
                in_array($member->cde_discipline, $this->disciplinesFor((string)$member->project_id), true),
            'contributorDiscipline',
            ['errorField' => 'cde_discipline', 'message' => 'Izberite disciplino projektanta.'],
        );

        return $rules;
    }

    /**
     * Assign a role to an active person. Company administrators already have full access.
     */
    public function assign(Project $project, ProjectsUser $member, string $userId, array $data): bool
    {
        $person = Validation::uuid($userId) ? $this->fetchTable(UsersTable::class)
            ->find('active')->where(['Users.id' => $userId])->first() : null;
        if (!$person || $person->manages($project->owner_id)) {
            $member->setError('user_id', 'Izberite aktivnega člana ali vnesite veljavno kodo sodelavca.');

            return false;
        }
        $role = $data['cde_role'];
        $this->patchEntity($member, [
            'project_id' => $project->id, 'user_id' => $userId, 'cde_role' => $role,
            'cde_stages' => array_values($data['cde_stages']),
            'cde_discipline' => $role === CdeRole::Contributor->value ? $data['cde_discipline'] : null,
        ], ['associated' => []]);
        if ($role === '') {
            $member->setError('cde_role', 'Izberite vlogo.');
        }

        return (bool)$this->save($member);
    }

    /**
     * Include custom discipline codes from this project only.
     *
     * @return list<string>
     */
    public function disciplinesFor(string $projectId): array
    {
        $space = TableRegistry::getTableLocator()->get('Spaces')->find()
            ->select(['stages'])->where(['project_id' => $projectId])->first();

        return CdeRole::disciplines($space->stages ?? []);
    }
}
