<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use App\Lib\OAuth\KeyGenerator;
use Authentication\PasswordHasher\DefaultPasswordHasher;
use Cake\Core\Configure;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class OAuthTest extends TestCase
{
    use IntegrationTestTrait;
    use RenderedFormTrait;

    protected array $fixtures = ['app.Companies', 'app.Users'];
    private const RESOURCE = 'http://localhost/mcp';
    private const CALLBACK = 'http://127.0.0.1:53201/callback';
    private const VERIFIER = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private string $client;

    protected function setUp(): void
    {
        parent::setUp();
        static $keys;
        Configure::write('Mcp.oauth', $keys ??= KeyGenerator::generate());
        Configure::write('Mcp.registerRateLimit', 0);
    }

    protected function tearDown(): void
    {
        foreach (['OauthTokens', 'McpGrants', 'McpClients'] as $alias) {
            $this->fetchTable($alias)->deleteAll(['id IS NOT' => null]);
        }
        parent::tearDown();
    }

    private function jsonBody(): array
    {
        return json_decode((string)$this->_response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function register(): array
    {
        $this->configRequest(['headers' => ['Content-Type' => 'application/json']]);
        $this->post('/oauth/register', json_encode([
            'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'],
            'client_name' => 'Preizkus ČŠŽ', 'redirect_uris' => [self::CALLBACK], 'token_endpoint_auth_method' => 'none',
        ]));
        $this->assertResponseCode(201);
        $this->client = $this->jsonBody()['client_id'];

        return [
            'response_type' => 'code', 'client_id' => $this->client, 'scope' => 'read write',
            'redirect_uri' => self::CALLBACK, 'state' => 'test-state', 'resource' => self::RESOURCE,
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='),
        ];
    }

    private function authorize(string $scope = 'read', string $decision = 'allow'): array
    {
        $url = '/oauth/authorize?' . http_build_query($this->register());
        $this->session(['Auth' => $this->fetchTable('Users')->get(USER_COMMON)]);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('Preizkus ČŠŽ');
        $this->submitRenderedForm('form:has(input[name="request_id"])', compact('scope', 'decision'));
        $this->assertRedirectContains(self::CALLBACK);
        parse_str(parse_url($this->_response->getHeaderLine('Location'), PHP_URL_QUERY), $params);
        $this->assertSame('test-state', $params['state']);
        $this->session(['Auth' => null]);

        return $params;
    }

    private function exchange(string $scope = 'read'): array
    {
        $code = $this->authorize($scope)['code'];
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->client,
            'redirect_uri' => self::CALLBACK, 'code_verifier' => self::VERIFIER, 'resource' => self::RESOURCE,
        ]);
        $this->assertResponseOk();
        $this->assertSame($scope, $this->jsonBody()['scope']);

        return $this->jsonBody();
    }

    private function tools(string $token): void
    {
        $this->configRequest(['headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json']]);
        $this->post('/mcp', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
    }

    public function testLoginReturnsToRequestedClient(): void
    {
        $params = $this->register();
        $params['state'] = 'client+a/b=';
        $url = '/oauth/authorize?' . http_build_query($params);
        $this->get($url);
        $this->assertRedirectContains('/login?redirect=');
        $this->get($this->_response->getHeaderLine('Location'));
        $this->assertResponseOk();
        $this->fetchTable('Users')->updateAll([
            'password' => (new DefaultPasswordHasher())->hash('Žirafa12'),
        ], ['id' => USER_COMMON]);
        $this->submitRenderedForm('form:has(input[name="password"])', [
            'email' => 'user@arhim.si', 'password' => 'Žirafa12',
        ]);
        $this->assertSession(USER_COMMON, 'Auth.id');
        $this->assertRedirectContains('/oauth/authorize?');
        parse_str(parse_url($this->_response->getHeaderLine('Location'), PHP_URL_QUERY), $actual);
        $this->assertSame($params, $actual);
    }

    public function testRegistrationRejectsNonStringTypes(): void
    {
        foreach (['grant_types', 'response_types'] as $field) {
            $this->configRequest(['headers' => ['Content-Type' => 'application/json']]);
            $this->post('/oauth/register', json_encode(['redirect_uris' => [self::CALLBACK], $field => [17]]));
            $this->assertResponseCode(400);
            $this->assertSame('invalid_client_metadata', $this->jsonBody()['error']);
        }
        $this->assertSame(0, $this->fetchTable('McpClients')->find()->count());
    }

    public function testInvalidVerifierCannotGetTokens(): void
    {
        $code = $this->authorize()['code'];
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->client,
            'redirect_uri' => self::CALLBACK, 'code_verifier' => strrev(self::VERIFIER), 'resource' => self::RESOURCE,
        ]);
        $this->assertResponseCode(400);
        $this->assertArrayNotHasKey('access_token', $this->jsonBody());
    }

    public function testRefreshReplayRevokesGrant(): void
    {
        $tokens = $this->exchange();
        $payload = [
            'grant_type' => 'refresh_token', 'client_id' => $this->client,
            'refresh_token' => $tokens['refresh_token'], 'resource' => self::RESOURCE,
        ];
        $this->post('/oauth/token', $payload);
        $this->assertResponseOk();
        $renewed = $this->jsonBody();
        $this->post('/oauth/token', $payload);
        $this->assertResponseCode(400);
        $this->tools($renewed['access_token']);
        $this->assertResponseCode(401);
    }

    public function testOAuth(): void
    {
        $this->post('/mcp');
        $this->assertResponseCode(401);
        $this->assertStringContainsString('/.well-known/oauth-protected-resource/mcp', $this->_response->getHeaderLine('WWW-Authenticate'));
        $this->get('/.well-known/oauth-protected-resource/mcp');
        $this->assertSame(self::RESOURCE, $this->jsonBody()['resource']);
        $this->get('/.well-known/oauth-authorization-server');
        $this->assertSame(['S256'], $this->jsonBody()['code_challenge_methods_supported']);
        $tokens = $this->exchange();
        $this->tools($tokens['access_token']);
        $this->assertResponseOk();
        $this->assertResponseContains('list_cde_projects');
        $this->assertResponseNotContains('upload_cde_file');
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token', 'client_id' => $this->client,
            'refresh_token' => $tokens['refresh_token'], 'resource' => self::RESOURCE,
        ]);
        $this->assertResponseOk();
        $renewed = $this->jsonBody();
        $this->assertNotSame($tokens['refresh_token'], $renewed['refresh_token']);
        $this->tools($renewed['access_token']);
        $this->assertResponseOk();
        $this->post('/oauth/revoke', ['client_id' => $this->client, 'token' => $renewed['access_token']]);
        $this->assertResponseOk();
        $this->tools($renewed['access_token']);
        $this->assertResponseCode(401);
    }

    public function testWriteAndDisconnect(): void
    {
        $tokens = $this->exchange('write');
        $this->tools($tokens['access_token']);
        $this->assertResponseContains('upload_cde_file');
        $id = $this->fetchTable('McpGrants')->find()->firstOrFail()->id;
        $this->session(['Auth' => $this->fetchTable('Users')->get(USER_COMMON)]);
        $this->get('/users/account');
        $this->assertResponseContains('Preizkus ČŠŽ');
        $this->submitRenderedForm('form[action="/users/disconnect/' . $id . '"]', []);
        $this->assertRedirectContains('/users/account');
        $this->session(['Auth' => null]);
        $this->tools($tokens['access_token']);
        $this->assertResponseCode(401);
    }

    public function testDenialAndInvalidRequests(): void
    {
        $this->assertSame('access_denied', $this->authorize('read', 'deny')['error']);
        $this->assertSame(0, $this->fetchTable('McpGrants')->find()->count());
        $params = $this->register();
        $this->session(['Auth' => $this->fetchTable('Users')->get(USER_COMMON)]);
        foreach (['resource' => 'https://other.invalid/mcp', 'code_challenge_method' => 'plain', 'redirect_uri' => 'https://other.invalid'] as $key => $value) {
            $this->get('/oauth/authorize?' . http_build_query([$key => $value] + $params));
            $this->assertResponseNotContains('name="request_id"');
            $this->assertStringNotContainsString('other.invalid', $this->_response->getHeaderLine('Location'));
        }
    }
}
