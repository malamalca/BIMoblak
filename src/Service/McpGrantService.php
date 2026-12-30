<?php
declare(strict_types=1);

namespace App\Service;

use App\Model\Entity\McpGrant;
use App\Model\Entity\User;
use App\Model\Table\McpGrantsTable;
use App\Service\Exception\McpGrantException;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;

final class McpGrantService
{
    use LocatorAwareTrait;

    /**
     * Compute the token digest used for database lookups.
     */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Issue a time-limited grant to an OAuth client for an active account.
     */
    public function create(User $user, string $label, string $clientId, string $scope): McpGrant
    {
        if (!$user->active || !in_array($scope, McpGrant::SCOPES, true)) {
            throw new McpGrantException('Preverite račun in izbrani obseg dovoljenj.');
        }
        $table = $this->fetchTable(McpGrantsTable::class);
        $grant = $table->newEmptyEntity();
        $grant->patch([
            'user_id' => $user->id, 'client_id' => $clientId, 'scope' => $scope, 'label' => $label,
            'expires' => DateTime::now()->addDays((int)Configure::read('Mcp.grantDays', 90)),
        ], ['guard' => false]);

        return $table->saveOrFail($grant);
    }

    /**
     * Record a token digest with an expiry no later than its parent grant.
     */
    public function store(McpGrant $grant, string $kind, string $hash, DateTime $expires): void
    {
        $tokens = $this->fetchTable('OauthTokens');
        $token = $tokens->newEmptyEntity();
        $token->patch([
            'user_id' => $grant->user_id, 'grant_id' => $grant->id,
            'kind' => $kind, 'token_hash' => $hash,
            'expires' => $expires->greaterThan($grant->expires) ? $grant->expires : $expires,
        ], ['guard' => false]);
        $tokens->saveOrFail($token);
    }

    /**
     * Show the owner which connections are in use. Once an hour is enough and avoids a write on every call.
     */
    public function touch(McpGrant $grant): void
    {
        $now = DateTime::now();
        if ($grant->last_used === null || $grant->last_used->lessThan($now->subHours(1))) {
            $this->fetchTable(McpGrantsTable::class)->updateAll(['last_used' => $now], ['id' => $grant->id]);
        }
    }

    /**
     * Revoke a grant once and log the reason.
     */
    public function revoke(McpGrant $grant, string $reason = 'user'): void
    {
        $this->fetchTable(McpGrantsTable::class)->updateAll(['revoked' => DateTime::now()], [
            'id' => $grant->id, 'revoked IS' => null,
        ]);
        Log::info(sprintf('OAuth grant %s revoked (%s).', $grant->id, $reason));
    }

    /**
     * Invalidate personal tokens and OAuth grants for the account.
     */
    public function revokeAll(string $userId): void
    {
        $this->fetchTable('McpTokens')->deleteAll(['user_id' => $userId]);
        $this->fetchTable(McpGrantsTable::class)->updateAll(['revoked' => DateTime::now()], [
            'user_id' => $userId, 'revoked IS' => null,
        ]);
    }
}
