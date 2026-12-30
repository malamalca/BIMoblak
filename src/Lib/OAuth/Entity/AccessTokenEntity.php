<?php
declare(strict_types=1);

namespace App\Lib\OAuth\Entity;

use App\Service\OAuthService;
use DateTimeImmutable;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\Traits\AccessTokenTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;

/**
 * An access token (JWT signed by the private key); its subject is the id of
 * the MCP grant.
 */
class AccessTokenEntity implements AccessTokenEntityInterface
{
    use AccessTokenTrait;
    use EntityTrait;
    use TokenEntityTrait;

    /**
     * @inheritDoc
     */
    public function toString(): string
    {
        $this->initJwtConfiguration();
        $now = new DateTimeImmutable();
        $issuer = OAuthService::base();

        return $this->jwtConfiguration->builder()
            ->issuedBy($issuer)
            ->permittedFor($issuer . '/mcp')
            ->identifiedBy($this->getIdentifier())
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($this->getExpiryDateTime())
            ->relatedTo((string)$this->getUserIdentifier())
            ->withClaim('client_id', $this->getClient()->getIdentifier())
            ->withClaim('scopes', $this->getScopes())
            ->getToken($this->jwtConfiguration->signer(), $this->jwtConfiguration->signingKey())
            ->toString();
    }
}
