<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Exception\McpGrantException;
use App\Service\OAuthService;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * The consent page of the OAuth 2.1 server of MCP: the signed-in user allows an AI client to act as them.
 */
class OAuthConsentController extends AppController
{
    /**
     * Access is checked by the OAuth request; the user must be signed in (the login redirects back here).
     *
     * @param \Cake\Event\EventInterface $event Event.
     * @return void
     * @throws \Cake\Http\Exception\NotFoundException When the MCP server or OAuth is off.
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authorization->skipAuthorization();
        if (!Configure::read('Mcp.enabled') || !OAuthService::isConfigured()) {
            throw new NotFoundException();
        }
    }

    /**
     * `/oauth/authorize`: the consent page. The client and its redirect are
     * checked before anything is shown; an error about them is shown here and
     * never redirected.
     *
     * @return \Cake\Http\Response|null
     */
    public function consent(): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $this->setResponse($this->response->withHeader('Cache-Control', 'no-store')
            ->withHeader('Referrer-Policy', 'no-referrer')->withHeader('X-Frame-Options', 'DENY'));
        $oauth = new OAuthService();
        try {
            $authRequest = $oauth->authorizationRequest($this->request);
        } catch (OAuthServerException $e) {
            if ($e->getRedirectUri() !== null) {
                /** @var \Cake\Http\Response */
                return $e->generateHttpResponse($this->response);
            }
            $this->set('error', $e->getHint() ?? $e->getMessage());

            return $this->render('error');
        }

        $user = $this->getCurrentUser();

        // Bind the protected form to the exact request and account the user saw.
        $requestId = hash('sha256', json_encode([$user->id, $this->request->getQueryParams()], JSON_THROW_ON_ERROR));
        if ($this->request->is('post')) {
            if ($this->request->getData('request_id') !== $requestId) {
                throw new ForbiddenException();
            }
            if ($this->request->getData('decision') !== 'allow') {
                /** @var \Cake\Http\Response */
                return $oauth->deny($authRequest, $this->response);
            }
            try {
                $scope = $this->request->getData('scope', 'read');

                /** @var \Cake\Http\Response */
                return $oauth->approve(
                    $authRequest,
                    $user,
                    $this->response,
                    $scope === 'write' ? 'write' : 'read',
                );
            } catch (McpGrantException $e) {
                $this->Flash->error($e->getMessage());
            }
        }

        $redirect = (string)$authRequest->getRedirectUri();
        $this->set([
            'clientName' => $authRequest->getClient()->getName(),
            'redirect' => $redirect, 'requestId' => $requestId,
            'requestedScope' => OAuthService::requestedScope($authRequest),
        ]);

        return null;
    }
}
