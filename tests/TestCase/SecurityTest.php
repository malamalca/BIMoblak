<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use App\Command\CleanupCommand;
use App\Lib\RateLimit;
use Authentication\PasswordHasher\DefaultPasswordHasher;
use Cake\Cache\Cache;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\Http\Cookie\CookieCollection;
use Cake\Http\Cookie\CookieInterface;
use Cake\I18n\DateTime;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Cake\Utility\Text;

/** Sign-in limits, reverse proxies, response headers and removal of expired access. */
class SecurityTest extends TestCase
{
    use IntegrationTestTrait;
    use RenderedFormTrait;

    private const PASS = 'mojŽig42';

    protected array $fixtures = ['app.Companies', 'app.Users'];

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::clear('limits');
        $this->enableSecurityToken();
        $this->enableCsrfToken('bimoblak_csrf');
        $this->fetchTable('Users')->updateAll([
            'email' => 'admin@example.test', 'password' => (new DefaultPasswordHasher())->hash(self::PASS),
        ], ['id' => USER_ADMIN]);
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        Cache::clear('limits');
        Configure::delete('App.trustedProxies');
        Configure::delete('App.loginAddressLimit');
        foreach (['OauthTokens', 'McpGrants', 'McpClients', 'McpTokens'] as $alias) {
            $this->fetchTable($alias)->deleteAll(['id IS NOT' => null]);
        }
        parent::tearDown();
    }

    /**
     * Sign in from an address, optionally through a proxy.
     */
    private function attempt(string $email, string $password, string $address, array $headers = []): void
    {
        $this->session(['Auth' => null]);
        $this->_request = ['environment' => ['REMOTE_ADDR' => $address], 'headers' => $headers];
        $this->post('/login', compact('email', 'password'));
    }

    /**
     * Check that the correct password signs in.
     */
    private function assertSignsIn(string $address, array $headers = []): void
    {
        $this->attempt('admin@example.test', self::PASS, $address, $headers);
        $this->assertRedirect('/');
    }

    /**
     * Authentication.Cookie writes Set-Cookie headers directly.
     */
    private function rememberCookie(): CookieInterface
    {
        return CookieCollection::createFromHeader($this->_response->getHeader('Set-Cookie'))
            ->get('bimoblak_remember');
    }

    /**
     * Exercise the real form and the encrypted cookie through a trusted HTTPS proxy.
     */
    public function testRememberMeRestoresSessionAndLogoutExpiresCookie(): void
    {
        Configure::write('App.trustedProxies', ['10.0.0.1']);
        $this->get('/login');
        $this->assertResponseContains('Zapomni si me za 30 dni');
        $this->configRequest([
            'environment' => ['REMOTE_ADDR' => '10.0.0.1'],
            'headers' => ['X-Forwarded-Proto' => 'https'],
        ]);
        $this->submitRenderedForm('form:has(input[type="checkbox"][name="remember_me"]:not(:checked))', [
            'email' => 'admin@example.test', 'password' => self::PASS, 'remember_me' => '1',
        ]);
        $this->assertRedirect('/');
        $cookie = $this->rememberCookie();
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('Lax', $cookie->getSameSite()->value);
        $this->assertEqualsWithDelta(strtotime('+30 days'), $cookie->getExpiresTimestamp(), 5);
        $this->assertStringNotContainsString('admin@example.test', $cookie->getScalarValue());

        $this->session(['Auth' => null]);
        $this->cookie($cookie->getName(), $cookie->getScalarValue());
        $this->get('/users/account');
        $this->assertResponseOk();
        $this->assertSession(USER_ADMIN, 'Auth.id');
        $this->assertSession(1, 'Auth.session_version');
        $this->enableSecurityToken();
        $this->post('/users/logout');
        $this->assertRedirectContains('/login');
        $this->assertSessionNotHasKey('Auth.id');
        $this->assertTrue($this->rememberCookie()->isExpired());
    }

    /**
     * Failed and session-only logins must leave no persistent credentials.
     */
    public function testRememberMeRequiresOptInAndValidCredentials(): void
    {
        $this->post('/login', ['email' => 'admin@example.test', 'password' => 'wrong', 'remember_me' => '1']);
        $this->assertResponseContains('Prijava ni uspela');
        $this->assertFalse(CookieCollection::createFromHeader($this->_response->getHeader('Set-Cookie'))
            ->has('bimoblak_remember'));
        $this->post('/login', ['email' => 'admin@example.test', 'password' => self::PASS, 'remember_me' => '0']);
        $this->assertRedirect('/');
        $this->assertTrue($this->rememberCookie()->isExpired());
    }

    /**
     * Reject invalid cookies, inactive companies and revoked credentials.
     */
    public function testRememberMeHonoursAccountRestrictions(): void
    {
        $this->post('/login', ['email' => 'admin@example.test', 'password' => self::PASS, 'remember_me' => '1']);
        $cookie = $this->rememberCookie();
        $this->session(['Auth' => null]);
        $this->cookie($cookie->getName(), 'invalid');
        $this->get('/users/account');
        $this->assertRedirectContains('/login');
        $this->cookie($cookie->getName(), $cookie->getScalarValue());
        $companies = $this->fetchTable('Companies');
        $companies->updateAll(['active' => false], ['id' => COMPANY_FIRST]);
        $this->get('/users/account');
        $this->assertRedirectContains('/login');
        $companies->updateAll(['active' => true], ['id' => COMPANY_FIRST]);
        $users = $this->fetchTable('Users');
        $users->updateAll(['session_version' => 2], ['id' => USER_ADMIN]);
        $this->get('/users/account');
        $this->assertRedirectContains('/login');
        $users->updateAll(['session_version' => 1, 'password' => 'changed'], ['id' => USER_ADMIN]);
        $this->get('/users/account');
        $this->assertRedirectContains('/login');
    }

    /**
     * Count failures per account and address. A successful sign-in starts again from zero.
     */
    public function testAccountLimit(): void
    {
        foreach ([7, 8] as $failures) {
            for ($i = 0; $i < $failures; $i++) {
                $this->attempt('Admin@Example.test', 'wrong', '192.0.2.1');
                $this->assertResponseContains('Prijava ni uspela');
            }
            if ($failures === 7) {
                $this->assertSignsIn('192.0.2.1');
            }
        }
        $this->attempt('admin@example.test', self::PASS, '192.0.2.1');
        $this->assertResponseContains('Preveč poskusov');
        $this->assertSignsIn('192.0.2.2');
    }

    /**
     * Trying many accounts from one address also ends.
     */
    public function testAddressLimit(): void
    {
        Configure::write('App.loginAddressLimit', 3);
        for ($i = 0; $i < 3; $i++) {
            $this->attempt("nobody$i@example.test", 'wrong', '192.0.2.1');
            $this->assertResponseContains('Prijava ni uspela');
        }
        $this->attempt('admin@example.test', self::PASS, '192.0.2.1');
        $this->assertResponseContains('Preveč poskusov');
        $this->assertSignsIn('192.0.2.2');
    }

    /**
     * Only a configured proxy may name the client address and the protocol.
     */
    public function testTrustedProxy(): void
    {
        Configure::write('App.loginAddressLimit', 1);
        $from = static fn(string $ip): array => ['X-Forwarded-For' => $ip, 'X-Forwarded-Proto' => 'https'];
        $this->attempt('nobody@example.test', 'wrong', '10.0.0.1', $from('192.0.2.1'));
        $this->assertHeaderNotContains('Content-Security-Policy', 'upgrade');
        $this->assertFalse($this->_response->hasHeader('Strict-Transport-Security'));
        $this->attempt('nobody@example.test', 'wrong', '10.0.0.1', $from('192.0.2.2'));
        $this->assertResponseContains('Preveč poskusov');

        Cache::clear('limits');
        Configure::write('App.trustedProxies', ['10.0.0.1']);
        $this->attempt('nobody@example.test', 'wrong', '10.0.0.1', $from('192.0.2.1'));
        $this->assertTrue($this->_response->hasHeader('Strict-Transport-Security'));
        $this->attempt('nobody@example.test', 'wrong', '10.0.0.1', $from('192.0.2.2'));
        $this->assertResponseContains('Prijava ni uspela');
        // A client can send its own header. The address added by the proxy counts.
        $this->attempt('nobody@example.test', 'wrong', '10.0.0.1', $from('203.0.113.9, 192.0.2.2'));
        $this->assertResponseContains('Preveč poskusov');
        $this->attempt('nobody@example.test', 'wrong', '198.51.100.7', $from('192.0.2.77'));
        $this->assertFalse($this->_response->hasHeader('Strict-Transport-Security'));
    }

    /**
     * Pages refuse framing and foreign scripts.
     */
    public function testHeaders(): void
    {
        $this->get('/login');
        $this->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertHeader('X-Frame-Options', 'DENY');
        $this->assertHeaderContains('Content-Security-Policy', "frame-ancestors 'none'");
        $this->assertHeaderContains('Content-Security-Policy', "script-src 'self'");
        // The sign-out link needs the nonce of this response instead of an inline handler.
        $this->session(['Auth' => $this->fetchTable('Users')->get(USER_ADMIN)]);
        $this->get('/users/account');
        $this->assertResponseOk();
        $this->assertResponseNotContains('onclick=');
        preg_match("/'nonce-([^']+)'/", $this->_response->getHeaderLine('Content-Security-Policy'), $match);
        $this->assertResponseContains('nonce="' . $match[1] . '"');
        $this->get('/favicon-missing.ico');
        $this->assertResponseCode(404);
    }

    /**
     * An address in the same IPv6 network does not get a fresh limit.
     */
    public function testRateLimit(): void
    {
        $this->assertSame(RateLimit::address('2001:db8:1:2::1'), RateLimit::address('2001:db8:1:2:ffff::9'));
        $this->assertNotSame(RateLimit::address('2001:db8:1:2::1'), RateLimit::address('2001:db8:1:3::1'));
        $this->assertSame('::ffff:192.0.2.1', RateLimit::address('::ffff:192.0.2.1'));
        $limit = new RateLimit('test', 2, 60);
        $this->assertTrue($limit->hit('a') && $limit->hit('a'));
        $this->assertFalse($limit->hit('a'));
        $this->assertTrue($limit->hit('b'));
        $limit->release('a');
        $this->assertTrue($limit->hit('a'));
        $this->assertTrue((new RateLimit('test', 0, 60))->hit('a'));
    }

    /**
     * Refuse an oversized body before decoding it.
     */
    public function testMcpBodyLimit(): void
    {
        $this->_request = ['headers' => ['Content-Length' => '40000000', 'Content-Type' => 'application/json']];
        $this->post('/mcp', '{}');
        $this->assertResponseCode(413);
        $this->_request = ['headers' => ['Content-Length' => '2', 'Content-Type' => 'application/json']];
        $this->post('/mcp', '{}');
        $this->assertResponseCode(401);
    }

    /**
     * Keep used tokens while they can still reveal a stolen copy.
     */
    public function testCleanup(): void
    {
        $now = DateTime::now();
        $insert = function (string $alias, array $data): string {
            $table = $this->fetchTable($alias);
            $entity = $table->newEmptyEntity();
            $entity->patch(['id' => Text::uuid()] + $data, ['guard' => false]);
            $table->saveOrFail($entity);

            return $entity->id;
        };
        $client = fn(DateTime $created): string => $insert('McpClients', [
            'name' => 'Test', 'redirect_uris' => ['http://127.0.0.1/'], 'created' => $created, 'modified' => $created,
        ]);
        $grant = fn(string $client, DateTime $expires): string => $insert('McpGrants', [
            'user_id' => USER_ADMIN, 'client_id' => $client, 'scope' => 'read', 'label' => 'Test', 'expires' => $expires,
        ]);
        $token = fn(string $grant, DateTime $expires): string => $insert('OauthTokens', [
            'user_id' => USER_ADMIN, 'grant_id' => $grant, 'kind' => 'refresh', 'used' => $now,
            'token_hash' => hash('sha256', Text::uuid()), 'expires' => $expires,
        ]);
        $used = $client($now->subDays(200));
        $recent = $client($now);
        $abandoned = $client($now->subDays(200));
        $ended = $client($now->subDays(200));
        $active = $grant($used, $now->addDays(5));
        $old = $grant($ended, $now->subDays(100));
        $keep = $token($active, $now->addDays(1));
        $expired = $token($active, $now->subDays(2));
        $orphan = $token($old, $now->addDays(1));
        (new CleanupCommand())->execute(new Arguments([], [], []), $this->createStub(ConsoleIo::class));
        $left = fn(string $alias): array => $this->fetchTable($alias)->find()->all()->extract('id')->toList();
        $this->assertSame([$keep], $left('OauthTokens'), "$expired $orphan");
        $this->assertSame([$active], $left('McpGrants'));
        $this->assertEqualsCanonicalizing([$used, $recent], $left('McpClients'), $abandoned);
    }
}
