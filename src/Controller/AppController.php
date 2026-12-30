<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Entity\User;
use Cake\Controller\Controller;
use Cake\Http\Exception\ForbiddenException;

/**
 * @property \Authentication\Controller\Component\AuthenticationComponent $Authentication
 * @property \Authorization\Controller\Component\AuthorizationComponent $Authorization
 */
class AppController extends Controller
{
    /**
     * @inheritDoc
     */
    public function initialize(): void
    {
        parent::initialize();
        $this->loadComponent('Flash');
        $this->loadComponent('Authentication.Authentication');
        $this->loadComponent('Authorization.Authorization');
        $this->loadComponent('FormProtection');
    }

    /**
     * Require an authenticated account for this request.
     */
    protected function getCurrentUser(): User
    {
        return $this->request->getAttribute('identity') ?? throw new ForbiddenException();
    }

    /**
     * Require an administrator and optionally restrict access to system administrators.
     */
    protected function administrator(bool $system = false): User
    {
        $user = $this->getCurrentUser();
        if (!$user->isAdmin() || ($system && !$user->isSystem())) {
            throw new ForbiddenException();
        }
        $this->Authorization->skipAuthorization();

        return $user;
    }

    /**
     * Load an active company managed by the current administrator.
     */
    protected function company(string $id): object
    {
        if (!$this->getCurrentUser()->manages($id)) {
            throw new ForbiddenException();
        }

        return $this->fetchTable('Companies')->find()->where(['id' => $id, 'active' => true])->firstOrFail();
    }

    /**
     * Read a trimmed string from the submitted form.
     */
    protected function field(string $name): string
    {
        $value = $this->request->getData($name);

        return is_string($value) ? trim($value) : '';
    }
}
