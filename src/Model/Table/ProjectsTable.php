<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * @extends \Cake\ORM\Table<array{}, \App\Model\Entity\Project>
 */
class ProjectsTable extends Table
{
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
            ->scalar('title')->notEmptyString('title')->maxLength('title', 255)->boolean('active');
    }

    /**
     * @inheritDoc
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->isUnique(['no', 'owner_id'], 'Oznaka projekta je že v uporabi.'), ['errorField' => 'no']);

        return $rules;
    }
}
