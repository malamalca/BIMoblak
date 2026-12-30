<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Lib\PasswordPolicy;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * @extends \Cake\ORM\Table<array{}, \App\Model\Entity\User>
 * @property \Cake\ORM\Association\BelongsTo $Companies
 */
class UsersTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->belongsTo('Companies');
    }

    /**
     * Include system accounts and users of active companies only if their account is active.
     */
    public function findActive(SelectQuery $query): SelectQuery
    {
        return $query->where(['Users.active' => true, 'OR' => [
            ['Users.role' => 'system', 'Users.company_id IS' => null],
            ['Users.company_id IN' => $this->Companies->find()->select('id')->where(['active' => true])],
        ]]);
    }

    /**
     * Find active company administrators and explicitly assigned members.
     */
    public function findParticipants(SelectQuery $query, string $owner, array $members): SelectQuery
    {
        $filter = [['Users.company_id' => $owner, 'Users.role' => 'admin']];
        if ($members) {
            $filter[] = ['Users.id IN' => $members];
        }

        return $this->findActive($query)->where(['OR' => $filter]);
    }

    /**
     * @inheritDoc
     */
    public function validationDefault(Validator $validator): Validator
    {
        return $validator->requirePresence(['name', 'email', 'password'], 'create')
            ->scalar('name')->notEmptyString('name')->maxLength('name', 255)
            ->email('email')->notEmptyString('email')->maxLength('email', 254)
            ->notEmptyString('password', PasswordPolicy::MESSAGE)
            ->add('password', 'strength', [
                'rule' => PasswordPolicy::accepts(...),
                'message' => PasswordPolicy::MESSAGE,
            ]);
    }

    /**
     * @inheritDoc
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->isUnique(['email'], 'E-naslov je že v uporabi.'));

        return $rules;
    }
}
