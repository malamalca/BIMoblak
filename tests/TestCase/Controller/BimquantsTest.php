<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\Http\TestSuite\HttpClientTrait;
use Dom\HTMLDocument;

class BimquantsTest extends CdeTestCase
{
    use HttpClientTrait;

    private const MANAGE = '/bimquants/manage/' . self::PROJECT . '/PZI';
    private const FEED = 'https://quants.test/bimoblak/feed';
    private const SOURCE = '33333333-aaaa-4444-8111-aaaaaaaaaaaa';
    private const ARC = '33333333-aaaa-4444-8111-bbbbbbbbbbbb';
    private const STR = '33333333-aaaa-4444-8111-cccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        Configure::write('Bimquants.url', 'https://quants.test');
        $this->link();
    }

    protected function tearDown(): void
    {
        $this->fetchTable('SourceLinks')->deleteAll(['source_project' => self::SOURCE]);
        Configure::delete('Bimquants.url');
        parent::tearDown();
    }

    private function manifest(string $id, bool $priced = false): array
    {
        return [
            'link' => $id, 'project' => self::SOURCE, 'phase' => '', 'category' => '4' . substr($id, 1),
            'title' => $id === self::ARC ? 'Fasada' : 'Temelji', 'with_prices' => $priced,
            'revisions' => [[
                'id' => '5' . substr($id, 1), 'number' => 1, 'date' => '2026-12-30',
                'description' => 'Prva izdaja', 'author' => 'Projektant',
            ]],
        ];
    }

    private function attach(array $manifest, string $discipline, bool $priced = false): void
    {
        $this->cleanupMockResponses();
        $this->mockClientGet(self::FEED, $this->newClientResponse(200, [], json_encode($manifest)));
        $this->post(self::MANAGE, [
            'token' => str_repeat($manifest['link'][24], 64), 'number' => $discipline . '-01',
            'discipline' => $discipline, 'with_prices' => $priced ? '1' : '0',
        ]);
        $this->assertRedirect(self::MANAGE);
    }

    private function webhook(array $manifest, int $status = 204, string $provider = 'bimquants'): void
    {
        $body = json_encode($manifest);
        $time = (string)time();
        $key = hash('sha256', str_repeat($manifest['link'][24], 64));
        $this->configRequest(['headers' => [
            'Content-Type' => 'application/json', 'X-Bim-Time' => $time,
            'X-Bim-Signature' => hash_hmac('sha256', $time . '.' . $body, $key),
        ]]);
        $this->post('/' . $provider . '/exchange/' . $manifest['link'], $body);
        $this->assertResponseCode($status);
    }

    public function testSeparateDisciplinesInOneProject(): void
    {
        $this->get(self::MANAGE);
        $this->assertResponseOk();
        $this->assertResponseContains('Izberite stroko');
        $arc = $this->manifest(self::ARC);
        $str = $this->manifest(self::STR);
        $this->attach(['revisions' => []] + $arc, 'ARC');
        $this->attach(['revisions' => []] + $str, 'STR');
        $this->webhook($arc, 403, 'bimcomposites');
        $this->webhook(['category' => $str['category']] + $arc, 409);
        $this->webhook(['with_prices' => true] + $arc, 409);
        $this->assertSame(0, $this->fetchTable('Revisions')->find()->count());
        $this->webhook($arc);
        $this->webhook($str);
        $this->webhook($str);
        $arc['revisions'][] = ['number' => 2, 'id' => '6' . substr(self::ARC, 1)] + $arc['revisions'][0];
        $this->webhook($arc);
        $this->assertSame(3, $this->fetchTable('Revisions')->find()->count());
        $docs = $this->fetchTable('Documents')->find()->all()->indexBy('source_link')->toArray();
        $this->assertSame(2, $docs[self::ARC]->latest);
        $this->assertSame(1, $docs[self::STR]->latest);
        $this->assertStringStartsWith('ARC/', $docs[self::ARC]->path);
        $this->assertStringStartsWith('STR/', $docs[self::STR]->path);
        $this->get('/documents/index/' . self::PROJECT . '?stage=PZI&tab=catalog');
        $this->assertResponseOk();
        $this->assertResponseContains('Popis del · Fasada');
        $this->assertResponseContains('Popis del · Temelji');
        $this->assertResponseContains(self::MANAGE);
        $details = '/documents/document/' . self::PROJECT . '/' . $docs[self::STR]->id;
        $this->get($details);
        $this->assertResponseOk();
        $this->assertResponseContains('Osveži izdaje');
        $this->assertResponseContains(self::MANAGE . '?from=document');
        $this->get(self::MANAGE);
        $this->assertResponseOk();
        $this->assertResponseContains('STR-01');
        $this->assertResponseContains('ARC-01');

        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
        ]);
        $this->assertRedirect();
        $this->login(USER_COMMON);
        $this->get('/documents/index/' . self::PROJECT . '?stage=PZI&tab=catalog');
        $this->assertResponseOk();
        $this->assertResponseContains('Popis del · Temelji');
        $this->assertResponseNotContains('Popis del · Fasada');
        $this->assertResponseNotContains(self::MANAGE);
        $this->get($details);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Osveži izdaje');
        $hidden = $this->fetchTable('Revisions')->find()
            ->where(['document_id' => $docs[self::ARC]->id])->firstOrFail();
        $this->get('/previews/preview-revision/' . self::PROJECT . '/' . $hidden->id);
        $this->assertResponseCode(403);
    }

    public function testUnpricedPreviewAndEstimateRequireMatchingScope(): void
    {
        $priced = $this->manifest(self::STR, true);
        $this->attach($priced, 'STR');
        $this->assertSame(0, $this->fetchTable('Documents')->find()->count());
        foreach ([$this->manifest(self::ARC), $priced] as $data) {
            $withPrices = $data['with_prices'];
            $this->attach($data, $withPrices ? 'STR' : 'ARC', $withPrices);
            $source = $data['revisions'][0]['id'];
            $revision = $this->fetchTable('Revisions')->find()->where(['source_revision' => $source])->firstOrFail();
            $content = ['revision' => $source, 'categories' => [[
                'level' => 1, 'title' => 'Stene', 'no' => 'A', 'revision_no' => 1, 'total' => 2469,
                'items' => [[
                    'no' => '01', 'title' => 'Beton <test>', 'unit' => 'm^3', 'qty' => 2,
                    'price' => 1234.5, 'amount' => 2469,
                ]],
            ]]] + $data;
            foreach (['/previews/preview-revision/', '/reviews/review/'] as $path) {
                $this->mockClientGet(self::FEED . '/' . $source, $this->newClientResponse(200, [], json_encode($content)));
                $this->get($path . self::PROJECT . '/' . $revision->id);
                $this->assertResponseOk();
                $this->assertResponseContains('Beton &lt;test&gt;');
                $this->assertResponseContains('2,00 m³');
                $this->assertResponseContains('/category-revisions/view/' . $source);
                $this->assertResponseNotContains('/files/snapshot/');
                $html = (string)$this->_response->getBody();
                $this->assertSame($path === '/reviews/review/', str_contains($html, 'data-add-composite-note'));
                $this->assertSame($withPrices, str_contains($html, '1.234,50'));
                $this->assertSame($withPrices, str_contains($html, '2.469,00'));
            }
        }
    }

    public function testChapterAndItemAnnotations(): void
    {
        $data = $this->manifest(self::ARC);
        $this->attach($data, 'ARC');
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $url = self::FEED . '/' . $revision->source_revision;
        $line = ['no' => '01', 'title' => 'Omet <test>', 'unit' => 'm^2', 'qty' => 14, 'price' => 1234.5];
        $section = ['level' => 2, 'revision_no' => 1, 'items' => [$line]];
        $content = ['revision' => $revision->source_revision, 'categories' => [
            ['level' => 1, 'title' => 'Fasada', 'no' => 'A', 'items' => []],
            ['title' => 'Sever', 'no' => 'A.1'] + $section,
            ['title' => 'Jug', 'no' => 'A.2'] + $section,
        ]] + $data;
        $this->mockClientGet($url, $this->newClientResponse(200, [], json_encode($content)));
        $this->get('/reviews/review/' . $key);
        $this->assertResponseOk();
        $this->assertResponseContains('Pripomba na poglavje');
        $this->assertResponseNotContains('1234.5');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $targets = [];
        foreach ($page->querySelectorAll('[data-composite-target]') as $slot) {
            $targets[] = json_decode($slot->getAttribute('data-composite-target'), true);
        }
        $this->assertCount(5, $targets);
        $this->assertSame(['chapter' => 1, 'item' => null, 'quote' => 'Poglavje A Fasada'], $targets[0]);
        $this->assertSame(['chapter' => 2, 'item' => null, 'quote' => 'Poglavje A.1 Sever'], $targets[1]);
        $this->assertSame([
            'chapter' => 3, 'item' => 1, 'quote' => 'Poglavje A.2 Jug · Postavka 01 Omet <test>',
        ], $targets[4]);
        $ajax = ['headers' => ['X-Requested-With' => 'XMLHttpRequest']];
        $note = ['decision' => 'comment', 'comment' => 'Preverite obseg del'];
        foreach ([['chapter' => 2], ['item' => 2], ['item' => 0], ['quote' => 'Druga postavka']] as $invalid) {
            $this->configRequest($ajax);
            $this->post('/reviews/decide/' . $key, $note + ['annotation' => json_encode($invalid + $targets[4])]);
            $this->assertResponseCode(422);
        }
        foreach ([$targets[0], $targets[1], $targets[4]] as $version => $target) {
            $this->configRequest($ajax);
            $this->post('/reviews/decide/' . $key, $note + [
                'review_version' => (string)$version, 'annotation' => json_encode($target),
            ]);
            $this->assertResponseCode(204);
        }
        $this->get('/reviews/review/' . $key);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $cards = $page->querySelectorAll('[data-anchor]');
        $this->assertCount(3, $cards);
        $this->assertSame($targets[4], json_decode($cards[0]->getAttribute('data-anchor'), true));
        $this->assertSame($targets[0]['quote'], $cards[2]->querySelector('.note-quote')->textContent);
        $this->configRequest($ajax);
        $this->post('/reviews/decide/' . $key, $note + [
            'review_version' => '3', 'annotation_id' => $cards[0]->getAttribute('data-id'),
            'annotation_action' => 'move', 'annotation' => json_encode($targets[2]),
        ]);
        $this->assertResponseCode(204);
        $archive = implode('', $this->bcfFiles('/reviews/bcf/' . $key));
        $this->assertStringContainsString('Poglavje A Fasada', $archive);
        $this->assertStringContainsString('Poglavje A.1 Sever · Postavka 01 Omet &lt;test&gt;', $archive);
        $this->assertStringNotContainsString('Poglavje A.2 Jug', $archive);
        $this->assertStringNotContainsString('1234.5', $archive);

        $this->cleanupMockResponses();
        $content['with_prices'] = true;
        $this->mockClientGet($url, $this->newClientResponse(200, [], json_encode($content)));
        $this->configRequest($ajax);
        $this->post('/reviews/decide/' . $key, $note + [
            'review_version' => '4', 'annotation' => json_encode($targets[4]),
        ]);
        $this->assertResponseCode(422);
        $this->get('/reviews/review/' . $key);
        $this->assertResponseContains('Izdaje trenutno ni mogoče odpreti');
        $this->assertResponseContains('Poglavje A.1 Sever · Postavka 01 Omet &lt;test&gt;');
        $this->assertResponseNotContains('data-add-composite-note');
    }

    public function testMcpReadsQuantitiesWithoutHiddenPrices(): void
    {
        foreach ([$this->manifest(self::ARC), $this->manifest(self::STR, true)] as $data) {
            $priced = $data['with_prices'];
            $this->attach($data, $priced ? 'STR' : 'ARC', $priced);
            $source = $data['revisions'][0]['id'];
            $revision = $this->fetchTable('Revisions')->find()->where(['source_revision' => $source])->firstOrFail();
            $content = ['revision' => $source, 'categories' => [[
                'level' => 1, 'title' => 'Stene', 'no' => 'A', 'revision_no' => 1, 'total' => 2469, 'secret' => 'x',
                'items' => [[
                    'no' => '01', 'title' => 'Beton', 'unit' => 'm^3', 'qty' => 2, 'price' => 1234.5, 'amount' => 2469,
                ]],
            ]]] + $data;
            $url = self::FEED . '/' . $source;
            $this->mockClientGet($url, $this->newClientResponse(200, [], json_encode($content)));
            $rev = ['revision_id' => $revision->id];
            $issue = $this->cdeCall('read_cde_linked_revision', $rev, USER_ADMIN, 'read');
            $this->assertSame(2, $issue['total']);
            [$chapter, $item] = $issue['items'];
            $this->assertArrayNotHasKey('secret', $chapter);
            foreach (['price', 'amount'] as $field) {
                $this->assertSame($priced, isset($item[$field]));
            }
            $this->assertSame($priced, isset($chapter['total']));
            $this->mockClientGet($url, $this->newClientResponse(200, [], json_encode($content)));
            $this->cdeCall('annotate_cde_revision', $rev + [
                'dry_run' => false, 'operation' => 'add', 'review_version' => 0, 'comment' => 'Količina',
                'anchor' => $item['anchor'],
            ]);
            $this->assertSame(
                $item['anchor'],
                $this->cdeCall('list_cde_annotations', $rev)['items'][0]['anchor'],
            );
            $this->denied('read_cde_revision', $rev);
        }
    }
}
