<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Authentication\IdentityInterface as AuthenticationIdentity;
use Authentication\PasswordHasher\DefaultPasswordHasher;
use Authorization\AuthorizationServiceInterface;
use Authorization\IdentityInterface as AuthorizationIdentity;
use Authorization\Policy\ResultInterface;
use Cake\ORM\Entity;
use LogicException;

class User extends Entity implements AuthenticationIdentity, AuthorizationIdentity
{
    protected ?AuthorizationServiceInterface $authorization = null;
    protected array $_hidden = ['password', 'remember_me_key'];
    protected array $_accessible = ['name' => true, 'email' => true, 'password' => true];

    /**
     * Hash the password before storing it on the entity.
     */
    protected function _setPassword(string $password): string
    {
        return (new DefaultPasswordHasher())->hash($password);
    }

    /**
     * Bind CakePHP's remember-me token to the same revocations as the session.
     */
    protected function _getRememberMeKey(): string
    {
        return $this->password . ':' . $this->session_version;
    }

    /**
     * Check for system-wide administration rights.
     */
    public function isSystem(): bool
    {
        return $this->role === 'system';
    }

    /**
     * Check for either company or system administration rights.
     */
    public function isAdmin(): bool
    {
        return $this->isSystem() || $this->role === 'admin';
    }

    /**
     * Check whether the user administers the given company.
     */
    public function manages(string $company): bool
    {
        return $this->isSystem() || ($this->role === 'admin' && $this->company_id === $company);
    }

    /**
     * @inheritDoc
     */
    public function can(string $action, mixed $resource): bool
    {
        return $this->authorization()->can($this, $action, $resource);
    }

    /**
     * @inheritDoc
     */
    public function canResult(string $action, mixed $resource): ResultInterface
    {
        return $this->authorization()->canResult($this, $action, $resource);
    }

    /**
     * @inheritDoc
     */
    public function applyScope(string $action, mixed $resource, mixed ...$optionalArgs): mixed
    {
        return $this->authorization()->applyScope($this, $action, $resource, ...$optionalArgs);
    }

    /**
     * The authorization service the middleware attached to this identity.
     *
     * @return \Authorization\AuthorizationServiceInterface
     * @throws \LogicException When the identity was built outside the middleware.
     */
    protected function authorization(): AuthorizationServiceInterface
    {
        if ($this->authorization === null) {
            throw new LogicException('The identity has no authorization service.');
        }

        return $this->authorization;
    }

    /**
     * @inheritDoc
     */
    public function setAuthorization(AuthorizationServiceInterface $service): static
    {
        $this->authorization = $service;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getOriginalData(): AuthenticationIdentity|Entity
    {
        return $this;
    }

    /**
     * The primary key, as required by the authentication identity contract.
     *
     * @return array<mixed>|string|int|null
     */
    public function getIdentifier(): array|string|int|null
    {
        return $this->id;
    }
}
