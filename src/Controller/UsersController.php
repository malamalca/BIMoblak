<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\PasswordPolicy;
use App\Lib\RateLimit;
use App\Model\Table\McpGrantsTable;
use App\Service\McpGrantService;
use Authentication\PasswordHasher\DefaultPasswordHasher;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\I18n\DateTime;

class UsersController extends AppController
{
    /**
     * Hash of a random password nobody knows. It keeps the response time equal for an unknown account.
     */
    private const DUMMY_HASH = '$2y$12$ZZEl8VqCicTzrPDQ4MfSx.S3YIwK7YofGaOBS1FzxiARkPtpe1uuu';

    /**
     * @inheritDoc
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated(['login']);
    }

    /**
     * Verify an active account and limit repeated failed sign-in attempts.
     */
    public function login(): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $this->Authorization->skipAuthorization();
        if ($this->request->getAttribute('identity')) {
            return $this->redirect('/');
        }
        if ($this->request->is('post')) {
            $email = mb_strtolower($this->field('email'));
            $password = $this->request->getData('password');
            $address = RateLimit::address($this->request->clientIp());
            $account = $address . "\0" . $email;
            // Count before the slow password check so parallel requests cannot exceed the limit.
            $accountLimit = new RateLimit('login', 8, 600);
            $addressLimit = new RateLimit('login_address', (int)Configure::read('App.loginAddressLimit', 60), 600);
            if (!$accountLimit->hit($account) || !$addressLimit->hit($address)) {
                $this->Flash->error('Preveč poskusov. Poskusite znova čez deset minut.');

                return null;
            }
            $user = $this->fetchTable('Users')->find('active')->where(['email' => $email])->first();
            $valid = (new DefaultPasswordHasher())
                ->check(is_string($password) ? $password : '', $user->password ?? self::DUMMY_HASH);
            if ($user && $valid) {
                $accountLimit->clear($account);
                $addressLimit->release($address);
                $this->Authentication->setIdentity($user);

                return $this->redirect($this->Authentication->getLoginRedirect() ?? '/');
            }
            $this->Flash->error('Prijava ni uspela. Preverite e-naslov in geslo.');
        }

        return null;
    }

    /**
     * End the current session.
     */
    public function logout(): Response
    {
        $this->request->allowMethod('post');
        $this->Authorization->skipAuthorization();
        $this->Authentication->logout();

        return $this->redirect(['action' => 'login']);
    }

    /**
     * List accounts for a company managed by the administrator.
     */
    public function index(?string $companyId = null): ?Response
    {
        $admin = $this->administrator();
        if ($admin->isSystem() && !$companyId) {
            return $this->redirect(['controller' => 'Companies', 'action' => 'index']);
        }
        $company = $this->company($companyId ?? $admin->company_id);
        $users = $this->fetchTable('Users')->find()->where(['company_id' => $company->id])
            ->orderBy(['active' => 'DESC', 'name' => 'ASC'])->all();
        $this->set(compact('company', 'users'));

        return null;
    }

    /**
     * Create or update a company account.
     */
    public function edit(string $companyId, ?string $id = null): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $admin = $this->administrator();
        $company = $this->company($companyId);
        $table = $this->fetchTable('Users');
        $user = $id ? $table->find()->where(['id' => $id, 'company_id' => $companyId])->firstOrFail()
            : $table->newEmptyEntity();
        if ($id === $admin->id || (!$admin->isSystem() && $user->role === 'admin')) {
            throw new ForbiddenException();
        }
        if ($this->request->is('post')) {
            $data = ['name' => $this->field('name'), 'email' => mb_strtolower($this->field('email'))];
            $password = $this->request->getData('password', '');
            if (!$id || $password !== '') {
                $data['password'] = is_string($password) ? $password : '';
            }
            $table->patchEntity($user, $data);
            $user->company_id = $companyId;
            $user->role = $admin->isSystem() && $this->field('role') === 'admin' ? 'admin' : 'member';
            $user->active = $this->field('active') !== '0';
            $invalidate = $id && ($user->isDirty('password') || $user->isDirty('role') || !$user->active);
            if ($invalidate) {
                $user->session_version++;
            }
            $saved = $table->getConnection()->transactional(function () use ($table, $user, $invalidate) {
                if (!$table->save($user)) {
                    return false;
                }
                if ($invalidate) {
                    (new McpGrantService())->revokeAll($user->id);
                }

                return true;
            });
            if ($saved) {
                $this->Flash->success('Uporabnik je shranjen.');

                return $this->redirect(['action' => 'index', $companyId]);
            }
        }
        $this->set(compact('company', 'user'));
        $this->setResponse($this->response->withHeader('Cache-Control', 'no-store'));

        return null;
    }

    /**
     * Manage the signed-in user’s profile, password and MCP access.
     */
    public function account(): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $this->Authorization->skipAuthorization();
        $user = $this->getCurrentUser();
        $tokens = $this->fetchTable('McpTokens');
        $this->setResponse($this->response->withHeader('Cache-Control', 'no-store'));
        if ($this->request->is('post')) {
            $password = $this->request->getData('current');
            if (!is_string($password) || !(new DefaultPasswordHasher())->check($password, $user->password)) {
                $this->Flash->error('Trenutno geslo ni pravilno.');
            } elseif ($this->field('operation') === 'token') {
                $name = $this->field('name');
                $scope = $this->field('scope');
                if ($name === '' || mb_strlen($name) > 80 || !in_array($scope, ['read', 'write'], true)) {
                    throw new ForbiddenException();
                }
                $secret = 'bim_' . bin2hex(random_bytes(32));
                $tokens->saveOrFail($tokens->newEntity([
                    'user_id' => $user->id, 'name' => $name, 'scope' => $scope,
                    'digest' => hash('sha256', $secret), 'expires' => DateTime::now()->addDays(90),
                ]));
                $this->set('secret', $secret);
            } elseif ($this->field('operation') === 'change_password') {
                $table = $this->fetchTable('Users');
                $new = $this->request->getData('password');
                $table->patchEntity($user, ['password' => is_string($new) ? $new : '']);
                $user->session_version++;
                $saved = $table->getConnection()->transactional(function () use ($table, $user) {
                    if (!$table->save($user)) {
                        return false;
                    }
                    (new McpGrantService())->revokeAll($user->id);

                    return true;
                });
                if ($saved) {
                    $this->Authentication->logout();
                    $this->Flash->success('Geslo je spremenjeno. Prijavite se z novim geslom.');

                    return $this->redirect(['action' => 'login']);
                }
                $this->Flash->error(PasswordPolicy::MESSAGE);
            } else {
                throw new ForbiddenException();
            }
        }
        $this->set('grants', $this->fetchTable(McpGrantsTable::class)->find()->where([
            'user_id' => $user->id, 'revoked IS' => null, 'expires >' => DateTime::now(),
        ])->orderByDesc('expires')->all());
        $this->set('tokens', $tokens->find()->where(['user_id' => $user->id])->orderByDesc('expires')->all());
        $this->set(compact('user'));

        return null;
    }

    /**
     * Revoke an OAuth grant owned by the current user.
     */
    public function disconnect(string $id): Response
    {
        $this->request->allowMethod('post');
        $this->Authorization->skipAuthorization();
        $grant = $this->fetchTable(McpGrantsTable::class)->find()
            ->where(['id' => $id, 'user_id' => $this->getCurrentUser()->id])->firstOrFail();
        (new McpGrantService())->revoke($grant);

        return $this->redirect(['action' => 'account']);
    }

    /**
     * Delete a personal MCP token belonging to the current user.
     */
    public function revoke(string $id): Response
    {
        $this->request->allowMethod('post');
        $this->Authorization->skipAuthorization();
        $this->fetchTable('McpTokens')->deleteAll(['id' => $id, 'user_id' => $this->getCurrentUser()->id]);

        return $this->redirect(['action' => 'account']);
    }
}
