<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\McpGrant;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * Permissions of a user over MCP: connections of AI clients and personal tokens.
 *
 * @extends \Cake\ORM\Table<array{}, \App\Model\Entity\McpGrant>
 */
class McpGrantsTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('mcp_grants');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
        $this->belongsTo('McpClients', ['foreignKey' => 'client_id']);
        $this->hasMany('OauthTokens', ['foreignKey' => 'grant_id']);
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        return $validator
            ->inList('scope', McpGrant::SCOPES)
            ->requirePresence('label', 'create')
            ->notEmptyString('label')
            ->maxLength('label', 200)
            ->requirePresence('expires', 'create');
    }

    /**
     * @param \Cake\ORM\RulesChecker $rules Rules.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->existsIn(['client_id'], 'McpClients', ['allowNullableNulls' => true]), [
            'errorField' => 'client_id',
        ]);

        return $rules;
    }
}
