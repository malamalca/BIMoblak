<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\OauthToken;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * Codes and tokens of MCP grants; only hashes are stored.
 *
 * @method \App\Model\Entity\OauthToken newEmptyEntity()
 * @method \App\Model\Entity\OauthToken get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \App\Model\Entity\OauthToken saveOrFail(\Cake\Datasource\EntityInterface $entity, array $options = [])
 */
class OauthTokensTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('oauth_tokens');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created' => 'new']]]);
        $this->belongsTo('McpGrants', ['foreignKey' => 'grant_id']);
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        return $validator
            ->inList('kind', OauthToken::KINDS)
            ->requirePresence('token_hash', 'create')
            ->lengthBetween('token_hash', [64, 64]);
    }

    /**
     * @param \Cake\ORM\RulesChecker $rules Rules.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add($rules->existsIn(['grant_id'], 'McpGrants'), ['errorField' => 'grant_id']);
        $rules->add($rules->isUnique(['token_hash']), ['errorField' => 'token_hash']);

        return $rules;
    }
}
