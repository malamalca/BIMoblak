<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use App\Mcp\McpContext;
use App\Mcp\ToolRegistry;
use Authentication\PasswordHasher\DefaultPasswordHasher;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class AccessTest extends TestCase
{
    use IntegrationTestTrait;
    use RenderedFormTrait;

    protected array $fixtures = ['app.Companies', 'app.Users', 'app.Projects', 'app.ProjectsUsers'];
    private const PROJECT = '4dd53305-9715-4be4-b169-20defe113d2b';
    private const PARTNER = '4dd53305-9715-4be4-b169-20defe113d2a';
    private const PASS = 'mojŽig42';

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableSecurityToken();
        $this->enableCsrfToken('bimoblak_csrf');
    }

    protected function tearDown(): void
    {
        $this->fetchTable('McpTokens')->deleteAll(['user_id IS NOT' => null]);
        parent::tearDown();
    }

    private function loginAs(string $id): void
    {
        $this->session(['Auth' => $this->fetchTable('Users')->get($id)]);
    }

    public function testAdministration(): void
    {
        $this->get('/projects');
        $this->assertRedirectContains('/login');
        $this->get('/login');
        $this->assertResponseOk();
        $table = $this->fetchTable('Users');
        $table->updateAll(['role' => 'system', 'company_id' => null], ['id' => USER_ADMIN]);
        $this->loginAs(USER_ADMIN);
        $this->get('/companies');
        $this->assertResponseOk();
        $this->post('/companies/edit', ['name' => 'Špica Žužemberk 🏗', 'active' => '1']);
        $this->assertRedirect();
        $company = $this->fetchTable('Companies')->find()->where(['name' => 'Špica Žužemberk 🏗'])->firstOrFail();
        $this->post('/users/edit/' . $company->id, [
            'name' => 'Žiga', 'email' => 'ziga@example.test', 'password' => self::PASS, 'role' => 'admin', 'active' => '1',
        ]);
        $this->assertRedirect();
        $admin = $table->find()->where(['email' => 'ziga@example.test'])->firstOrFail();
        $this->assertNotSame(self::PASS, $admin->password);
        $this->loginAs($admin->id);
        $this->get('/users');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Regular User');
        $this->get('/users/index/' . COMPANY_FIRST);
        $this->assertResponseCode(403);
        $this->post('/users/edit/' . $company->id, [
            'name' => 'Janez', 'email' => 'janez@example.test', 'password' => self::PASS, 'role' => 'system',
        ]);
        $this->assertRedirect();
        $this->assertSame('member', $table->find()->where(['email' => 'janez@example.test'])->firstOrFail()->role);
        $this->post('/projects/edit', ['no' => 'Š-01', 'title' => 'Načrt 🏠', 'owner_id' => COMPANY_FIRST]);
        $this->assertRedirect();
        $this->get('/');
        $this->assertResponseOk();
        $this->assertResponseContains('Načrt 🏠');
        $this->assertResponseNotContains('Second Project Title');
        $this->assertResponseNotContains('Podrobnosti');
        $this->assertResponseNotContains('Odpri CDE');
        $project = $this->fetchTable('Projects')->find()->where(['no' => 'Š-01'])->firstOrFail();
        $this->assertResponseContains('class="row project-row" href="/documents/index/' . $project->id . '"');
        $this->get('/documents/index/' . $project->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Projekt in člani');
        $this->get('/cde/documents/index/' . $project->id);
        $this->assertResponseOk();
        $this->get('/projects/view/' . self::PROJECT);
        $this->assertResponseCode(403);
        $this->get('/companies');
        $this->assertResponseCode(403);
    }

    public function testPartnerAdministratorGetsOnlyAssignedRole(): void
    {
        $table = $this->fetchTable('Users');
        $table->updateAll(['role' => 'admin', 'company_id' => self::PARTNER], ['id' => USER_COMMON]);
        $this->loginAs(USER_ADMIN);
        $this->post('/projects/user/' . self::PARTNER, [
            'external' => USER_COMMON, 'cde_role' => 'viewer', 'cde_stages' => ['PZI'],
        ]);
        $this->assertRedirect();
        $this->loginAs(USER_COMMON);
        $this->get('/');
        $this->assertResponseContains('First Project Title');
        $this->assertResponseNotContains('Second Project Title');
        $this->get('/projects/view/' . self::PARTNER);
        $this->assertResponseOk();
        $this->get('/projects/setup/' . self::PARTNER);
        $this->assertResponseCode(403);
        $this->get('/projects/edit/' . self::PARTNER);
        $this->assertResponseCode(403);
        $context = new McpContext($table->get(USER_COMMON), 'read');
        $tool = (new ToolRegistry())->get('get_cde_project', $context);
        $info = json_decode($tool->run(['project_id' => self::PARTNER], $context)[0]['text'], true);
        $this->assertSame('viewer', $info['role']);
        $this->loginAs(USER_ADMIN);
        $this->post('/projects/revoke/' . self::PARTNER . '/' . USER_COMMON);
        $this->assertRedirect();
        $this->loginAs(USER_COMMON);
        $this->get('/documents/index/' . self::PARTNER);
        $this->assertResponseCode(403);
        $this->fetchTable('Companies')->updateAll(['active' => false], ['id' => self::PARTNER]);
        $this->get('/projects');
        $this->assertRedirectContains('/login');
    }

    public function testChangingPassword(): void
    {
        $table = $this->fetchTable('Users');
        $hasher = new DefaultPasswordHasher();
        $hash = $hasher->hash(self::PASS);
        $table->updateAll(['password' => $hash], ['id' => USER_COMMON]);
        $this->loginAs(USER_COMMON);
        $this->get('/users/account');
        $this->assertResponseContains('minlength="8"');
        foreach (['Abcdef1', 'abcdefgh1', 'Abcdefgh', 'Č123456', str_repeat('Ž1', 25), ''] as $invalid) {
            $entity = $table->patchEntity($table->get(USER_COMMON), ['password' => $invalid]);
            $this->assertNotEmpty($entity->getError('password'));
        }
        $this->submitRenderedForm('form:has(input[name="password"])', ['current' => self::PASS, 'password' => 'abcdefg1']);
        $this->assertResponseOk();
        $this->assertResponseContains('vsaj 8 znakov');
        $this->assertSame($hash, $table->get(USER_COMMON)->password);
        $this->loginAs(USER_COMMON);
        $this->submitRenderedForm('form:has(input[name="password"])', ['current' => self::PASS, 'password' => 'Čebela42']);
        $this->assertRedirectContains('/login');
        $this->assertTrue($hasher->check('Čebela42', $table->get(USER_COMMON)->password));
    }

    public function testLoginAndToken(): void
    {
        $users = $this->fetchTable('Users');
        $users->updateAll(['password' => (new DefaultPasswordHasher())->hash(self::PASS)], ['id' => USER_COMMON]);
        $this->post('/login', ['email' => 'user@arhim.si', 'password' => self::PASS]);
        $this->assertRedirect();
        $this->assertSession(USER_COMMON, 'Auth.id');
        $this->loginAs(USER_COMMON);
        $this->get('/users/account');
        $this->assertResponseOk();
        $this->submitRenderedForm('form#token', ['scope' => 'read', 'name' => 'Test', 'current' => self::PASS]);
        $this->assertResponseOk();
        $this->assertSame(1, preg_match('/bim_[a-f0-9]{64}/', (string)$this->_response->getBody(), $matches));
        $this->session(['Auth' => null]);
        $this->_csrfToken = false;
        $this->_securityToken = false;
        $rpc = function (string $method, array $params = []) use ($matches): void {
            $this->configRequest(['headers' => ['Authorization' => 'Bearer ' . $matches[0], 'Content-Type' => 'application/json']]);
            $this->post('/mcp', json_encode(compact('method', 'params') + ['jsonrpc' => '2.0', 'id' => 1]));
        };
        $rpc('initialize');
        $this->assertResponseOk();
        $this->assertResponseContains('BIMoblak');
        $rpc('tools/list');
        $this->assertResponseContains('list_cde_projects');
        $this->assertResponseNotContains('upload_cde_file');
        $rpc('tools/call', ['name' => 'list_cde_projects']);
        $this->assertResponseContains('"isError":false');
        $users->updateAll(['active' => false], ['id' => USER_COMMON]);
        $rpc('tools/list');
        $this->assertResponseCode(401);
    }
}
