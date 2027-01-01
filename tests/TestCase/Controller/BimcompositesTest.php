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
use Dom\HTMLDocument;

class BimcompositesTest extends CdeTestCase
{
    use HttpClientTrait;

    private const LINK = '33333333-aaaa-4444-8111-aaaaaaaaaaaa';
    private const SOURCE = '33333333-aaaa-4444-8111-bbbbbbbbbbbb';
    private const FIRST = '33333333-aaaa-4444-8111-cccccccccccc';
    private const SECOND = '33333333-aaaa-4444-8111-dddddddddddd';
    private const URL_BASE = 'https://composites.test/bimoblak/feed';
    private const MANAGE = '/bimcomposites/manage/' . self::PROJECT . '/PZI';
    private const CATALOG = '/documents/index/' . self::PROJECT . '?tab=catalog&stage=PZI';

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
                'id' => '33333333-aaaa-4444-8111-eeeeeeeeeeee',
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
        $this->fetchTable('CompanyStorages')->deleteAll(['company_id' => COMPANY_FIRST]);
        Configure::write('Bimcomposites.url', '');
        $this->get(self::MANAGE);
        $this->assertResponseOk();
        $this->assertResponseContains('BIMCOMPOSITES_URL');
        $this->assertResponseNotContains('name="token"');
    }

    public function testConstructionAndLayerAnnotations(): void
    {
        $this->attach();
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $this->mockContent();
        $this->get('/previews/preview-revision/' . $key);
        $this->assertResponseNotContains('data-composite-target');
        $this->get('/reviews/review/' . $key);
        $this->assertResponseOk();
        $this->assertResponseContains('data-add-composite-note');
        $this->assertResponseContains('data-review-form="mark"');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $slots = $page->querySelectorAll('[data-composite-target]');
        $this->assertCount(5, $slots);
        $targets = [];
        foreach ($slots as $slot) {
            $targets[] = json_decode($slot->getAttribute('data-composite-target'), true);
        }
        $this->assertNull($targets[0]['layer']);
        $this->assertSame('33333333-aaaa-4444-8111-eeeeeeeeeeee', $targets[0]['composite']);
        $this->assertSame('Z01 · Zunanja stena', $targets[0]['quote']);
        $this->assertSame(1, $targets[1]['layer']);
        $this->assertSame('Z01 · Zunanja stena · Sloj 1 · S1 Beton <test>', $targets[1]['quote']);
        $this->assertSame(2, $targets[2]['layer']);
        $this->assertNotSame($targets[1]['composite'], $targets[4]['composite']);

        $ajax = ['headers' => ['X-Requested-With' => 'XMLHttpRequest']];
        $note = ['decision' => 'comment', 'comment' => 'Preverite debelino'];
        foreach ([$targets[0], $targets[1]] as $version => $target) {
            $this->configRequest($ajax);
            $this->post('/reviews/decide/' . $key, $note + [
                'review_version' => (string)$version, 'annotation' => json_encode($target),
            ]);
            $this->assertResponseCode(204);
        }
        $this->get('/reviews/review/' . $key);
        $this->assertResponseOk();
        $this->assertResponseContains('S1 Beton &lt;test&gt;');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $cards = $page->querySelectorAll('[data-anchor]');
        $this->assertCount(2, $cards);
        $this->assertSame($targets[1], json_decode($cards[0]->getAttribute('data-anchor'), true));
        $this->assertSame($targets[0], json_decode($cards[1]->getAttribute('data-anchor'), true));
        $this->configRequest($ajax);
        $this->post('/reviews/decide/' . $key, $note + [
            'review_version' => '2', 'annotation_id' => $cards[0]->getAttribute('data-id'),
            'annotation_action' => 'move', 'annotation' => json_encode($targets[4]),
        ]);
        $this->assertResponseCode(204);
        $files = $this->bcfFiles('/reviews/bcf/' . $key);
        $archive = implode('', $files);
        $this->assertStringContainsString($targets[0]['quote'], $archive);
        $this->assertStringContainsString($targets[4]['quote'], $archive);
        $this->assertStringNotContainsString('S1 Beton', $archive);

        $this->cleanupMockResponses();
        $this->mockClientGet(self::URL_BASE . '/' . self::FIRST, $this->newClientResponse(503));
        $this->get('/reviews/review/' . $key);
        $this->assertResponseOk();
        $this->assertResponseContains('Izdaje trenutno ni mogoče odpreti');
        $this->assertResponseContains($targets[4]['quote']);
        $this->assertResponseNotContains('data-review-form="mark"');
    }

    public function testRejectInvalidConstructionAndLayerTargets(): void
    {
        $this->attach();
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $target = [
            'composite' => '33333333-aaaa-4444-8111-eeeeeeeeeeee',
            'layer' => null, 'quote' => 'Z01 · Zunanja stena',
        ];
        $this->mockContent();
        foreach ([['layer' => 3], ['composite' => 'unknown'], ['quote' => 'Druga sestava']] as $invalid) {
            $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
            $this->post('/reviews/decide/' . self::PROJECT . '/' . $revision->id, [
                'decision' => 'comment', 'comment' => 'Napaka', 'annotation' => json_encode($invalid + $target),
            ]);
            $this->assertResponseCode(422);
        }
        $this->assertSame(0, $this->fetchTable('Revisions')->get($revision->id)->review_version);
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
        $this->assertResponseNotContains('Osveži izdaje');
        $this->get('/documents/document/' . self::PROJECT . '/' . $first->document_id);
        $this->assertResponseOk();
        $this->assertResponseContains('Osveži izdaje');
        $this->assertResponseContains(self::MANAGE . '?from=document');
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
        $doc = $this->fetchTable('Documents')->find()->firstOrFail();
        $document = '/documents/document/' . self::PROJECT . '/' . $doc->id;
        $this->get($document);
        $this->assertResponseOk();
        $this->assertResponseContains('Čakanje na prvo izdajo');
        $this->assertResponseContains('Osveži izdaje');
        $this->cleanupMockResponses();
        $this->mockClientGet(self::URL_BASE, $this->newClientResponse(200, [], json_encode($this->manifest(true))));
        $this->post(self::MANAGE . '?from=document', ['operation' => 'refresh', 'link' => self::LINK]);
        $this->assertRedirect($document);
        $this->get($document);
        $this->assertResponseContains('R02');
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

    public function testCatalogRecoversMissingFirstIssueAndSkipsRecentChecks(): void
    {
        $empty = $this->manifest();
        $empty['revisions'] = [];
        $this->mockClientGet(self::URL_BASE, $this->newClientResponse(200, [], json_encode($empty)));
        $this->post(self::MANAGE, ['token' => str_repeat('b', 64), 'number' => 'A-10', 'discipline' => 'ARC']);
        $this->fetchTable('SourceLinks')->updateAll(['synced' => DateTime::now()->subMinutes(1)], ['id' => self::LINK]);
        $this->get(self::CATALOG);
        $this->assertResponseOk();
        $this->assertResponseContains('data-check-revision="0"');
        $this->assertResponseNotContains('Osveži izdaje');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $form = $page->querySelector('form[hidden][data-check-revision]');
        $this->assertNotNull($form);
        $this->assertNotNull($form->querySelector('input[name="operation"][value="refresh"]'));
        $this->assertResponseContains('class="tag wip"');
        $this->assertResponseContains(self::MANAGE . '?from=catalog');
        $this->assertResponseNotContains(str_repeat('b', 64));

        $this->cleanupMockResponses();
        $this->mockClientGet(self::URL_BASE, $this->newClientResponse(200, [], json_encode($this->manifest())));
        $refresh = ['operation' => 'refresh', 'link' => self::LINK];
        $ajax = ['headers' => ['X-Requested-With' => 'XMLHttpRequest']];
        $this->configRequest($ajax);
        $this->post(self::MANAGE . '?from=catalog', $refresh);
        $this->assertResponseOk();
        $this->assertResponseEquals('{"latest":1}');
        $this->get(self::CATALOG);
        $this->assertResponseContains('R01');
        $this->assertResponseContains('class="revision-status review"');
        $this->assertResponseContains('aria-label="R01 · ' . __('In review') . '"');
        $this->assertResponseNotContains('class="tag wip"');
        $this->assertResponseNotContains('data-check-revision');

        $this->cleanupMockResponses();
        $this->mockClientGet(self::URL_BASE, $this->newClientResponse(200, [], json_encode($this->manifest(true))));
        $this->configRequest($ajax);
        $this->post(self::MANAGE . '?from=catalog', $refresh);
        $this->assertResponseEquals('{"latest":1}');
        $this->post(self::MANAGE . '?from=catalog', $refresh);
        $this->assertRedirect(self::CATALOG);
        $this->assertSame(2, $this->fetchTable('Revisions')->find()->count());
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
        $this->get(self::CATALOG);
        $this->assertResponseContains('Uvoz je ustavljen');
        $this->assertResponseNotContains('Osveži izdaje');
        $doc = $this->fetchTable('Documents')->find()->firstOrFail();
        $this->get('/documents/document/' . self::PROJECT . '/' . $doc->id);
        $this->assertResponseContains('Uvoz je ustavljen');
        $this->assertResponseNotContains('Osveži izdaje');
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
        $this->post(self::MANAGE . '?from=catalog', ['operation' => 'refresh', 'link' => self::LINK]);
        $this->assertResponseCode(409);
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

    public function testMcpReadsAndRefreshesLinkedDocument(): void
    {
        $this->attach();
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->mockContent();
        $issue = $this->cdeCall('read_cde_linked_revision', ['revision_id' => $revision->id]);
        $this->assertSame(2, $issue['total']);
        $layers = $issue['items'][0]['layers'];
        $this->assertSame(['heading' => 'Konstrukcija'], $layers[0]);
        $this->assertSame([1, 2], [$layers[1]['anchor']['layer'], $layers[2]['anchor']['layer']]);
        $this->assertNull($issue['items'][0]['anchor']['layer']);

        $doc = ['document_id' => $revision->document_id];
        $this->assertTrue($this->cdeCall('get_cde_document', $doc)['source']['active']);
        $refresh = $doc + ['operation' => 'refresh'];
        $write = ['dry_run' => false];
        $this->cdeCall('set_cde_member', $write + [
            'user_id' => USER_COMMON, 'role' => 'contributor', 'stages' => ['PZI'], 'discipline' => 'ARC',
        ]);
        $this->denied('update_cde_source', $write + $refresh, USER_COMMON);
        $this->assertArrayNotHasKey('source', $this->cdeCall('get_cde_document', $doc, USER_COMMON));
        $this->cleanupMockResponses();
        $this->mockClientGet(self::URL_BASE, $this->newClientResponse(200, [], json_encode($this->manifest(true))));
        $this->assertSame(2, $this->cdeCall('update_cde_source', $refresh)['result']['latest']);
        $this->assertSame(1, $this->fetchTable('Revisions')->find()->count());
        $this->cdeCall('update_cde_source', $write + $refresh);
        $this->assertSame(2, $this->fetchTable('Revisions')->find()->count());
        $this->cdeCall('update_cde_source', $write + ['operation' => 'pause'] + $refresh);
        $this->assertFalse($this->cdeCall('get_cde_document', $doc)['source']['active']);
        $this->denied('update_cde_source', $write + $refresh);
    }
}
