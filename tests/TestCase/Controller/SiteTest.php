<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class SiteTest extends TestCase
{
    use IntegrationTestTrait;

    protected array $fixtures = ['app.Companies', 'app.Users', 'app.Projects', 'app.ProjectsUsers'];

    protected function setUp(): void
    {
        parent::setUp();
        Configure::write('Site.enabled', true);
        Configure::write('Site.email', 'narocila@example.test');
    }

    public static function pages(): array
    {
        return [
            ['/', '<title>CDE za BIM projekte, skupno podatkovno okolje'],
            ['/', 'common data environment'], ['/funkcije', 'skupno podatkovno okolje (CDE) za BIM projekte'],
            ['/cenik', 'na mesec na podjetje, brez DDV'],
            ['/namestitev', 'migrations migrate'], ['/zasebnost', 'bimoblak_csrf'],
        ];
    }

    /**
     * Visitors read every page. It loads only its own stylesheet and has no inline styles, which the policy blocks.
     */
    #[DataProvider('pages')]
    public function testVisitorReadsPage(string $path, string $text): void
    {
        $this->get($path);
        $this->assertResponseOk();
        $this->assertResponseContains($text);
        $this->assertResponseContains('/css/site.css');
        $this->assertResponseNotContains('/css/portal.css');
        $this->assertResponseNotContains('/css/app.css');
        $this->assertResponseNotContains('style=');
        $this->assertResponseContains('<link rel="canonical" href="http://localhost' . $path . '">');
        $this->assertResponseContains('href="/login"');
    }

    public function testSignedInUserKeepsProjectsAtRoot(): void
    {
        $this->session(['Auth' => $this->fetchTable('Users')->get(USER_ADMIN)]);
        $this->get('/');
        $this->assertResponseOk();
        $this->assertResponseContains('First Project Title');
        $this->assertResponseNotContains('/css/site.css');
        $this->get('/cenik');
        $this->assertResponseOk();
        $this->assertResponseNotContains('href="/login"');
    }

    public function testDisabledSiteOpensLogin(): void
    {
        Configure::write('Site.enabled', false);
        $this->get('/');
        $this->assertRedirectContains('/login');
        foreach (['/funkcije', '/cenik', '/namestitev', '/zasebnost', '/site/home'] as $path) {
            $this->get($path);
            $this->assertResponseCode(404);
        }
    }

    public function testOrderNeedsAddress(): void
    {
        $this->get('/cenik');
        $this->assertResponseContains('mailto:narocila@example.test?subject=');
        $this->assertResponseContains('id="narocilo"');
        Configure::write('Site.email', '');
        $this->get('/cenik');
        $this->assertResponseNotContains('mailto:');
        $this->assertResponseNotContains('narocilo');
    }

    public function testProtectedPagesStillRequireLogin(): void
    {
        foreach (['/projects', '/users/account', '/companies'] as $path) {
            $this->get($path);
            $this->assertRedirectContains('/login');
        }
    }
}
