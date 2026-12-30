<?php
declare(strict_types=1);

namespace App\Lib\OAuth\Repository;

use App\Lib\OAuth\Entity\RefreshTokenEntity;
use App\Model\Entity\OauthToken;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;

/**
 * Refresh tokens: rotated on every use; a second use revokes the grant.
 */
class RefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    /**
     * @param \App\Lib\OAuth\Repository\TokenStore $store Rows of the tokens.
     */
    public function __construct(protected TokenStore $store = new TokenStore())
    {
    }

    /**
     * @inheritDoc
     */
    public function getNewRefreshToken(): ?RefreshTokenEntityInterface
    {
        return new RefreshTokenEntity();
    }

    /**
     * @inheritDoc
     */
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $this->store->persist(
            OauthToken::KIND_REFRESH,
            $refreshTokenEntity->getIdentifier(),
            $refreshTokenEntity->getAccessToken()->getUserIdentifier(),
            $refreshTokenEntity->getExpiryDateTime(),
        );
    }

    /**
     * @inheritDoc
     */
    public function revokeRefreshToken(string $tokenId): void
    {
        $this->store->spend(OauthToken::KIND_REFRESH, $tokenId, true);
    }

    /**
     * @inheritDoc
     */
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return $this->store->isRevoked(OauthToken::KIND_REFRESH, $tokenId, true);
    }
}
