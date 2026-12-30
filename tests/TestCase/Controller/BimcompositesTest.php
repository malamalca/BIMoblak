<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Command\ScanCommand;
use App\Lib\LinkedDocuments;
use App\Lib\StorageException;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\Http\TestSuite\HttpClientTrait;
use Cake\I18n\DateTime;

class BimcompositesTest extends CdeTestCase
{
    use HttpClientTrait;

    private const LINK = '33333333-aaaa-4444-8111-aaaaaaaaaaaa';
    private const SOURCE = '33333333-aaaa-4444-8111-bbbbbbbbbbbb';
    private const FIRST = '33333333-aaaa-4444-8111-cccccccccccc';
    private const SECOND = '33333333-aaaa-4444-8111-dddddddddddd';
    private const URL_BASE = 'https://composites.test/bimoblak/feed';
    private const MANAGE = '/bimcomposites/manage/' . self::PROJECT . '/PZI';

    protected function setUp(): void
    {
        parent::setUp();
        Configure::write('Bimcomposites.url', 'https://composites.test');
        $this->link();
    }

    protected function tearDown(): void
    {
        $this->fetchTable('SourceLinks')->deleteAll(['id' => self::LINK]);
        Configure::delete('Bimcomposites.url');
        parent::tearDown();
    }

    private function manifest(bool $next = false): array
    {
        $row = ['description' => 'Sprememba', 'date' => '2026-12-30', 'author' => 'Projektant'];
        $revisions = [['number' => 1, 'id' => self::FIRST] + $row];
        if ($next) {
            $revisions[] = ['number' => 2, 'id' => self::SECOND] + $row;
        }

        return ['link' => self::LINK, 'project' => self::SOURCE, 'phase' => 'PZI', 'revisions' => $revisions];
    }

    private function attach(): void
    {
        $this->mockClientGet(self::URL_BASE, $this->newClientResponse(200, [], json_encode($this->manifest())));
        $this->post(self::MANAGE, ['token' => str_repeat('b', 64), 'number' => 'A-10', 'discipline' => 'ARC']);
        $this->assertRedirect(self::MANAGE);
        $this->assertSame(1, $this->fetchTable('Revisions')->find()->count());
    }

    private function webhook(bool $valid): void
    {
        $body = json_encode($this->manifest(true));
        $time = (string)time();
        $signature = hash_hmac('sha256', $time . '.' . $body, hash('sha256', str_repeat('b', 64)));
        $this->configRequest(['headers' => [
            'Content-Type' => 'application/json', 'X-Bim-Time' => $time,
            'X-Bim-Signature' => $valid ? $signature : 'wrong',
        ]]);
        $this->post('/bimcomposites/exchange/' . self::LINK, $body);
        $this->assertResponseCode($valid ? 204 : 403);
    }

    private function mockContent(): void
    {
        $this->mockClientGet(self::URL_BASE . '/' . self::FIRST, $this->newClientResponse(200, [], json_encode([
            'revision' => self::FIRST, 'link' => self::LINK, 'composites' => [[
                'code' => 'Z01', 'name' => 'Zunanja stena', 'changed' => 1, 'thickness' => '08,0',
                'layers' => [
                    ['heading' => 'Konstrukcija'],
                    ['code' => 'S1', 'text' => 'Beton <test>', 'thickness' => '07,95'],
                    ['code' => '', 'text' => 'Folija', 'thickness' => '00,05'],
                ],
            ], [
                'code' => 'Z02', 'name' => 'Notranja stena', 'changed' => 1, 'thickness' => '05,0-08,0',
                'layers' => [['code' => '', 'text' => 'Polnilo', 'thickness' => 'po načrtu']],
            ]],
        ])));
    }

    public function testManageBeforeFirstConnectionWithoutNasOrProviderUrl(): void
    {
        Configure::write('Cde.roots', []);
        Configure::write('Bimcomposites.url', '');
        $this->get(self::MANAGE);
        $this->assertResponseOk();
        $this->assertResponseContains('BIMCOMPOSITES_URL');
        $this->assertResponseNotContains('name="token"');
    }

    public function testLinkFollowsArchiveInRegisterNavigation(): void
    {
        foreach (['catalog', 'activity', 'archive'] as $tab) {
            $this->get('/documents/index/' . self::PROJECT . '?stage=PZI&tab=' . $tab);
            $this->assertResponseOk();
            $html = (string)$this->_response->getBody();
            $this->assertSame(1, substr_count($html, self::MANAGE));
            $this->assertMatchesRegularExpression(
                '~<a [^>]*tab=archive[^>]*>[^<]+</a>\s*<a href="' . self::MANAGE . '">BIMcomposites</a>~',
                $html,
            );
        }
    }

    public function testLinkedReviewAndInstantRefreshWithoutNas(): void
    {
        $this->attach();
        $this->get(self::MANAGE);
        $this->assertResponseOk();
        $this->assertResponseContains('Osveži izdaje');
        $this->assertResponseNotContains(str_repeat('b', 64));
        $first = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->get('/documents/index/' . self::PROJECT . '?stage=PZI&tab=catalog');
        $this->assertResponseOk();
        $this->assertResponseContains('Seznam konstrukcij');
        $this->assertResponseContains($first->id);
        $this->assertResponseNotContains('bimcomposites.js');
        $this->get('/documents/document/' . self::PROJECT . '/' . $first->document_id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('/files/download/');
        foreach (['/previews/preview-revision/', '/reviews/review/'] as $path) {
            $this->mockContent();
            $this->get($path . self::PROJECT . '/' . $first->id);
            $this->assertResponseOk();
            $this->assertResponseContains('Beton &lt;test&gt;');
            $this->assertResponseContains('/css/composites.css');
            $this->assertResponseContains('data-toggle-composites');
            $this->assertResponseContains('2 sloja');
            $this->assertResponseContains('1 sloj');
            $this->assertResponseContains('8,0 cm');
            $this->assertResponseContains('5,0–8,0 cm');
            $this->assertResponseContains('0,05');
            $this->assertResponseContains('po načrtu');
            $this->assertSame(2, substr_count((string)$this->_response->getBody(), 'class="composite-card"'));
            $this->assertResponseNotContains('/files/snapshot/');
        }
        $this->mockContent();
        $this->post('/reviews/decide/' . self::PROJECT . '/' . $first->id, [
            'decision' => 'published', 'review_version' => '0',
        ]);
        $this->assertRedirect();
        $this->assertSame(1, $this->fetchTable('Documents')->get($first->document_id)->published);
        $this->webhook(false);
        $this->assertSame(1, $this->fetchTable('Revisions')->find()->count());
        $this->webhook(true);
        $this->webhook(true);
        $doc = $this->fetchTable('Documents')->get($first->document_id);
        $this->assertSame(2, $doc->latest);
        $this->get('/documents/index/' . self::PROJECT . '?stage=PZI&tab=catalog');
        $this->assertResponseOk();
        $this->assertResponseContains('R02');
        $this->assertSame(1, $doc->published);
        $this->assertSame(2, $this->fetchTable('Revisions')->find()->count());
        $this->assertSame(0, $this->downloads);
        $this->assertSame([], $this->contents);
    }

    public function testEmptyLinkRecoveryAndAccess(): void
    {
        $manifest = $this->manifest();
        $manifest['revisions'] = [];
        $this->mockClientGet(self::URL_BASE, $this->newClientResponse(200, [], json_encode($manifest)));
        $this->post(self::MANAGE, ['token' => str_repeat('b', 64), 'number' => 'A-10', 'discipline' => 'ARC']);
        $this->get('/documents/index/' . self::PROJECT . '?stage=PZI&tab=catalog');
        $this->assertResponseOk();
        $this->assertResponseContains('Seznam konstrukcij');
        $this->assertResponseNotContains('bimcomposites.js');
        $this->cleanupMockResponses();
        $this->mockClientGet(self::URL_BASE, $this->newClientResponse(200, [], json_encode($this->manifest(true))));
        $this->post(self::MANAGE, ['operation' => 'refresh', 'link' => self::LINK]);
        $this->assertRedirect();
        $this->assertSame(2, $this->fetchTable('Revisions')->find()->count());
        $first = $this->fetchTable('Revisions')->find()->where(['number' => 1])->firstOrFail();
        $path = '/previews/preview-revision/' . self::PROJECT . '/' . $first->id;
        $this->mockClientGet(self::URL_BASE . '/' . self::FIRST, $this->newClientResponse(503));
        $this->get($path);
        $this->assertResponseOk();
        $this->assertResponseContains('Izdaje trenutno ni mogoče odpreti');
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get($path);
        $this->assertResponseCode(403);
        $this->get(self::MANAGE);
        $this->assertResponseCode(403);
    }

    public function testPausedAndExpiredHooksCannotImport(): void
    {
        $this->attach();
        $link = $this->fetchTable('SourceLinks')->get(self::LINK);
        $time = (string)(time() - 600);
        $body = json_encode($this->manifest(true));
        $signature = hash_hmac('sha256', $time . '.' . $body, hash('sha256', str_repeat('b', 64)));
        $this->assertFalse((new LinkedDocuments(LinkedDocuments::COMPOSITES))->accepts($link, $time, $body, $signature));
        $this->post(self::MANAGE, ['operation' => 'pause', 'link' => self::LINK]);
        $this->assertRedirect();
        $this->assertFalse($this->fetchTable('SourceLinks')->get(self::LINK)->active);
        $this->assertSame(1, $this->fetchTable('Revisions')->find()->count());
    }

    public function testScanReconcilesOnlyStaleLinks(): void
    {
        $this->attach();
        $this->cleanupMockResponses();
        $this->mockClientGet(self::URL_BASE, $this->newClientResponse(200, [], json_encode($this->manifest(true))));
        $args = new Arguments([self::PROJECT], [], ['project']);
        $io = $this->createStub(ConsoleIo::class);
        (new ScanCommand())->execute($args, $io);
        $this->assertSame(1, $this->fetchTable('Revisions')->find()->count());
        $this->fetchTable('SourceLinks')->updateAll(
            ['synced' => DateTime::now()->subMinutes(16)],
            ['id' => self::LINK],
        );
        (new ScanCommand())->execute($args, $io);
        $this->assertSame(2, $this->fetchTable('Revisions')->find()->count());
    }

    public function testRejectRewrittenHistory(): void
    {
        $this->attach();
        $data = $this->manifest(true);
        $data['revisions'][0]['id'] = self::SECOND;
        $this->expectException(StorageException::class);
        (new LinkedDocuments(LinkedDocuments::COMPOSITES))->synchronize($this->fetchTable('SourceLinks')->get(self::LINK), $data);
    }
}
