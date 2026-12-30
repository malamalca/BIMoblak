<?php
declare(strict_types=1);

namespace App\Authenticator;

use ArrayAccess;
use Authentication\Authenticator\Result;
use Authentication\Authenticator\ResultInterface;
use Authentication\Authenticator\SessionAuthenticator;
use Cake\ORM\Locator\LocatorAwareTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class AccountAuthenticator extends SessionAuthenticator
{
    use LocatorAwareTrait;

    /**
     * @inheritDoc
     */
    public function authenticate(ServerRequestInterface $request): ResultInterface
    {
        $session = $request->getAttribute('session');
        $saved = $session->read('Auth');
        if (isset($saved['id'])) {
            $user = $this->fetchTable('Users')->find('active')->where(['Users.id' => $saved['id']])->first();
            if ($user && $user->session_version === ($saved['session_version'] ?? null)) {
                return new Result($user, Result::SUCCESS);
            }
            $session->delete('Auth');
        }

        return new Result(null, Result::FAILURE_IDENTITY_NOT_FOUND);
    }

    /**
     * @inheritDoc
     */
    public function persistIdentity(
        ServerRequestInterface $request,
        ResponseInterface $response,
        ArrayAccess|array $identity,
    ): array {
        $session = $request->getAttribute('session');
        if (!$session->check('Auth')) {
            $session->renew();
            $session->write('Auth', ['id' => $identity['id'], 'session_version' => $identity['session_version']]);
        }

        return compact('request', 'response');
    }
}
