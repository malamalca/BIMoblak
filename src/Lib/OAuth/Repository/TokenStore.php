<?php
declare(strict_types=1);

namespace App\Lib\OAuth\Repository;

use App\Model\Entity\McpGrant;
use App\Model\Table\McpGrantsTable;
use App\Service\McpGrantService;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use DateTimeImmutable;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;

/**
 * Rows of `oauth_tokens` behind the codes and tokens of league/oauth2-server:
 * the sha256 of the identifier, the grant (the subject of the token) and
 * whether it was used or revoked.
 *
 * A code is used once; a second use means the code was stolen, so the whole
 * grant is revoked. The check claims the token (see `isRevoked()`), so two
 * concurrent exchanges never both get tokens.
 *
 * A refresh token is rotated on every use. Reuse revokes the grant.
 */
class TokenStore
{
    use LocatorAwareTrait;

    /**
     * Hashes of the single-use tokens this request claimed in `isRevoked()`.
     *
     * @var array<string, true>
     */
    protected array $claimed = [];

    /**
     * @param \App\Service\McpGrantService $grants Grants.
     */
    public function __construct(protected McpGrantService $grants = new McpGrantService())
    {
    }

    /**
     * Store a new code or token.
     *
     * @param string $kind `code`, `access` or `refresh`.
     * @param string $identifier Identifier from the library.
     * @param string|null $grantId Subject of the token.
     * @param \DateTimeImmutable $expires Expiry.
     * @return void
     * @throws \League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException On a repeated identifier.
     * @throws \League\OAuth2\Server\Exception\OAuthServerException When the grant is not active.
     */
    public function persist(string $kind, string $identifier, ?string $grantId, DateTimeImmutable $expires): void
    {
        $grant = $grantId === null ? null : $this->grant($grantId);
        if ($grant === null || !$grant->isActive()) {
            throw OAuthServerException::invalidGrant('The connection was revoked or has expired.');
        }
        $hash = McpGrantService::hash($identifier);
        if ($this->fetchTable('OauthTokens')->exists(['token_hash' => $hash])) {
            throw UniqueTokenIdentifierConstraintViolationException::create();
        }
        $this->grants->store($grant, $kind, $hash, new DateTime($expires));
    }

    /**
     * Mark a code or token used (revoked). When another request used a code
     * or refresh token first (`$reuseRevokes`), the grant is revoked.
     *
     * @param string $kind Kind.
     * @param string $identifier Identifier.
     * @param bool $reuseRevokes Whether a lost race revokes the grant.
     * @return void
     */
    public function spend(string $kind, string $identifier, bool $reuseRevokes): void
    {
        $hash = McpGrantService::hash($identifier);
        if (isset($this->claimed[$hash])) {
            // Claimed by the check of this request, before the new tokens were issued.
            unset($this->claimed[$hash]);

            return;
        }
        $count = $this->fetchTable('OauthTokens')->updateAll(
            ['used' => new DateTime()],
            ['token_hash' => $hash, 'kind' => $kind, 'used IS' => null],
        );
        if ($count === 0 && $reuseRevokes) {
            $this->revokeGrantOf($kind, $hash, $kind . '_reuse');
        }
    }

    /**
     * Whether a code or token may no longer be used: unknown, used, expired
     * or of a grant that is not active.
     *
     * A single-use code or refresh token (`$singleUse`) is claimed here, in one
     * atomic update, because the library checks it before it issues the new
     * tokens and spends it only afterwards: of two concurrent requests only one
     * gets new tokens, and the other one (a second use) revokes the grant.
     *
     * @param string $kind Kind.
     * @param string $identifier Identifier.
     * @param bool $singleUse Whether the token is used once (code, refresh).
     * @return bool
     */
    public function isRevoked(string $kind, string $identifier, bool $singleUse): bool
    {
        $hash = McpGrantService::hash($identifier);
        /** @var \App\Model\Entity\OauthToken|null $row */
        $row = $this->fetchTable('OauthTokens')->find()
            ->contain(['McpGrants'])
            ->where(['OauthTokens.token_hash' => $hash, 'OauthTokens.kind' => $kind])
            ->first();
        $grant = $row?->mcp_grant;
        $refusal = match (true) {
            $row === null => 'unknown',
            $grant === null => 'no grant',
            $grant->revoked !== null => 'grant revoked',
            !$grant->isActive() => 'grant expired',
            !$row->expires->greaterThan(new DateTime()) => 'expired',
            default => null,
        };
        if ($refusal !== null) {
            if ($singleUse) {
                Log::info(sprintf(
                    'MCP %s refused: %s%s.',
                    $kind,
                    $refusal,
                    $row !== null ? ' (grant ' . $row->grant_id . ')' : '',
                ));
            }

            return true;
        }
        if (!$singleUse) {
            return $row->used !== null;
        }
        $count = $this->fetchTable('OauthTokens')->updateAll(
            ['used' => new DateTime()],
            ['id' => $row->id, 'used IS' => null],
        );
        if ($count !== 1) {
            // A second use: the token was stolen or the client is broken; end the grant.
            $this->grants->revoke($grant, $kind . '_reuse');

            return true;
        }
        $this->claimed[$hash] = true;

        return false;
    }

    /**
     * Revoke the parent grant when the token is known.
     */
    protected function revokeGrantOf(string $kind, string $hash, string $reason): void
    {
        /** @var \App\Model\Entity\OauthToken|null $row */
        $row = $this->fetchTable('OauthTokens')->find()
            ->contain(['McpGrants'])
            ->where(['OauthTokens.token_hash' => $hash, 'OauthTokens.kind' => $kind])
            ->first();
        if ($row?->mcp_grant !== null) {
            $this->grants->revoke($row->mcp_grant, $reason);
        }
    }

    /**
     * A grant by id.
     *
     * @param string $grantId Grant.
     * @return \App\Model\Entity\McpGrant|null
     */
    public function grant(string $grantId): ?McpGrant
    {
        $active = $this->fetchTable('Users')->find('active')->select('Users.id');

        return $this->fetchTable(McpGrantsTable::class)->find()
            ->where(['McpGrants.id' => $grantId, 'user_id IN' => $active])->first();
    }
}
