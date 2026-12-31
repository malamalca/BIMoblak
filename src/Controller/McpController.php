<?php
declare(strict_types=1);

namespace App\Controller;

use App\Mcp\Exception\ToolException;
use App\Mcp\McpContext;
use App\Mcp\ToolRegistry;
use App\Middleware\McpCorsMiddleware;
use App\Model\Entity\McpGrant;
use App\Model\Table\UsersTable;
use App\Service\McpGrantService;
use App\Service\OAuthService;
use ArrayObject;
use Cake\Event\Event;
use Cake\Event\EventInterface;
use Cake\Event\EventManager;
use Cake\Http\Response;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use JsonException;

class McpController extends AppController
{
    /**
     * @inheritDoc
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated(['exchange']);
        $this->Authorization->skipAuthorization();
        $this->FormProtection->setConfig('unlockedActions', ['exchange']);
    }

    /**
     * Authenticate the bearer token and dispatch one JSON-RPC request.
     */
    public function exchange(): Response
    {
        $request = $this->request;
        $request->allowMethod('post');
        $response = $this->response->withHeader('Cache-Control', 'no-store')->withType('json');
        if ($request->hasHeader('Origin') && !McpCorsMiddleware::isAllowed($request->getHeaderLine('Origin'))) {
            return $response->withStatus(403);
        }
        $header = $request->getHeaderLine('Authorization');
        if (preg_match('/^Bearer (bim_[a-f0-9]{64})$/D', $header, $match)) {
            $token = $this->fetchTable('McpTokens')->find()
                ->where(['digest' => hash('sha256', $match[1]), 'expires >' => DateTime::now()])->first();
        } elseif (preg_match('/^Bearer \S+$/iD', $header)) {
            $id = (new OAuthService())->grantOfRequest($request);
            if ($id !== null) {
                $token = $this->fetchTable('McpGrants')->find()->where([
                    'id' => $id, 'revoked IS' => null, 'expires >' => DateTime::now(),
                ])->first();
            }
        }
        if (isset($token)) {
            $user = $this->fetchTable(UsersTable::class)->find('active')
                ->where(['Users.id' => $token->user_id])->first();
        }
        if (!isset($token, $user)) {
            $challenge = 'Bearer realm="BIMoblak"';
            if (OAuthService::isConfigured()) {
                $challenge .= ', resource_metadata="' . OAuthService::base()
                    . '/.well-known/oauth-protected-resource/mcp"';
            }

            return $response->withStatus(401)->withHeader('WWW-Authenticate', $challenge);
        }
        if ($token instanceof McpGrant) {
            (new McpGrantService())->touch($token);
        }
        $context = new McpContext($user, $token->scope);
        try {
            $rpc = json_decode((string)$request->getBody(), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $response->withStatus(400)->withStringBody(
                '{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}',
            );
        }
        $id = $rpc['id'] ?? null;
        $method = $rpc['method'] ?? null;
        $params = $rpc['params'] ?? [];
        $result = ['jsonrpc' => '2.0', 'id' => $id];
        if (
            ($rpc['jsonrpc'] ?? '') !== '2.0' || !is_string($method) || !is_array($params) ||
            ($id !== null && !is_string($id) && !is_int($id))
        ) {
            $result['id'] = null;
            $result['error'] = ['code' => -32600, 'message' => 'Invalid request'];
        } elseif ($id === null) {
            return $response->withStatus(202);
        } else {
            $payload = match ($method) {
                'initialize' => $this->initializeServer($params),
                'ping' => (object)[],
                'tools/list' => ['tools' => (new ToolRegistry())->descriptors($context)],
                'tools/call' => $this->call($params, $context),
                default => null,
            };
            if ($payload === null) {
                $result['error'] = ['code' => -32601, 'message' => 'Method not found'];
            } else {
                $result['result'] = $payload;
            }
        }

        return $response->withStringBody(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Negotiate the protocol version and advertise server capabilities.
     */
    private function initializeServer(array $params): array
    {
        $instructions = new ArrayObject();
        EventManager::instance()->dispatch(new Event('App.Mcp.instructions', $this, [$instructions]));
        $versions = ['2025-11-25', '2025-06-18', '2025-03-26'];
        $version = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($version, $versions, true) ? $version : $versions[0],
            'serverInfo' => ['name' => 'BIMoblak', 'version' => '1.0.0'],
            'capabilities' => ['tools' => (object)[]],
            'instructions' => implode("\n", (array)$instructions),
        ];
    }

    /**
     * Invoke a tool with the permissions of the authenticated account.
     */
    private function call(array $params, McpContext $context): array
    {
        try {
            $args = $params['arguments'] ?? [];
            if (!is_string($params['name'] ?? null) || !is_array($args)) {
                throw new ToolException('Invalid tool request.');
            }
            $tool = (new ToolRegistry())->get($params['name'], $context);
            $content = $tool->run($args, $context);
            $error = false;
        } catch (ToolException $exception) {
            $content = [['type' => 'text', 'text' => $exception->getMessage()]];
            $error = true;
            // The client gets a general message. Only an unexpected failure has a previous exception.
            if ($exception->getPrevious()) {
                Log::error(sprintf('MCP tool %s failed: %s', $params['name'], $exception->getPrevious()));
            }
        }

        return ['isError' => $error, 'content' => $content];
    }
}
