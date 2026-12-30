<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Lib\FileCache;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\Utility\Text;

/** Local copies of verified files, partial downloads, limits and long lists. */
class TransferTest extends CdeTestCase
{
    private string $cache;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::clear('limits');
        $this->cache = sys_get_temp_dir() . DS . 'bimoblak-test-files';
        $this->clearFiles();
        Configure::write('Cde.cachePath', $this->cache);
        Configure::write('Cde.cacheBytes', 100);
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        // Windows keeps an open file until the last response releases it.
        $this->_response = null;
        gc_collect_cycles();
        $this->clearFiles();
        parent::tearDown();
    }

    /**
     * Remove the copies left by a test. The empty folder stays in the temporary directory.
     */
    private function clearFiles(): void
    {
        array_map(unlink(...), glob($this->cache . DS . '*') ?: []);
    }

    /**
     * Submit the plan and return its first revision.
     */
    private function submitted(string $content = 'data'): EntityInterface
    {
        $this->link();
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = $content;
        $this->tree[self::ROOT . '/ARC']['Plan.pdf'] = strlen($content);
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => strlen($content), 'mtime' => 500, 'purpose' => 'review',
        ]);

        return $this->fetchTable('Revisions')->find()->firstOrFail();
    }

    /**
     * Count the recorded downloads of the signed-in user or of public links.
     */
    private function logged(string $action = 'download'): int
    {
        return $this->fetchTable('ActivityLogs')->find()->where(compact('action'))->count();
    }

    /**
     * One transfer from the NAS serves all parts of a file. Access is checked on every call.
     */
    public function testChunkedMcpReads(): void
    {
        $revision = $this->submitted('0123456789');
        $before = $this->downloads;
        $data = '';
        $offset = 0;
        while ($offset !== null) {
            $part = $this->cdeCall('read_cde_revision', [
                'revision_id' => $revision->id, 'offset' => $offset, 'length' => 4,
            ]);
            $data .= base64_decode($part['data']);
            $offset = $part['next_offset'];
        }
        $this->assertSame('0123456789', $data);
        $this->assertSame(1, $this->downloads - $before);
        $this->assertSame(1, $this->logged());
        $this->denied('read_cde_revision', ['revision_id' => $revision->id], USER_COMMON);

        $file = ['stage' => 'PZI', 'path' => 'ARC/Plan.pdf', 'length' => 4];
        $before = $this->downloads;
        $this->cdeCall('read_cde_file', $file);
        $this->cdeCall('read_cde_file', $file + ['offset' => 4]);
        $this->assertSame(1, $this->downloads - $before);
        // A changed file has another time and is read again.
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'abcdefghij';
        $this->mtime = 600;
        $this->assertSame('abcd', base64_decode($this->cdeCall('read_cde_file', $file)['data']));
    }

    /**
     * Skipping the first byte must not hide the read.
     */
    public function testPartialReadIsLogged(): void
    {
        $revision = $this->submitted('0123456789');
        $args = ['revision_id' => $revision->id, 'length' => 4];
        $this->cdeCall('read_cde_revision', $args + ['offset' => 1]);
        $this->assertSame(1, $this->logged());
        $this->cdeCall('read_cde_revision', $args + ['offset' => 5]);
        $this->assertSame(1, $this->logged());
        $this->cdeCall('read_cde_revision', $args + ['offset' => 0]);
        $this->assertSame(2, $this->logged());
    }

    /**
     * An immutable snapshot can be resumed.
     */
    public function testRange(): void
    {
        $revision = $this->submitted('0123456789');
        $url = '/files/snapshot/' . self::PROJECT . '/' . $revision->id;
        $etag = '"' . $revision->checksum . '"';
        $cases = [
            ['bytes=4-', '', 206, 'bytes 4-9/10', '6'],
            ['bytes=2-3', $etag, 206, 'bytes 2-3/10', '2'],
            ['bytes=-3', '', 206, 'bytes 7-9/10', '3'],
            ['bytes=8-99', '', 206, 'bytes 8-9/10', '2'],
            ['bytes=10-', '', 416, 'bytes */10', '0'],
            ['bytes=5-2', '', 416, 'bytes */10', '0'],
            ['bytes=2-3', '"other"', 200, '', '10'],
            ['bytes=0-1,4-5', '', 200, '', '10'],
            ['items=1-2', '', 200, '', '10'],
        ];
        foreach ($cases as [$range, $condition, $status, $content, $length]) {
            $this->_request = ['headers' => array_filter(['Range' => $range, 'If-Range' => $condition])];
            $this->get($url);
            $this->assertResponseCode($status, $range);
            $this->assertSame($content, $this->_response->getHeaderLine('Content-Range'));
            $this->assertHeader('Content-Length', $length);
            $this->assertHeader('ETag', $etag);
        }
        $this->_request = ['headers' => []];
    }

    /**
     * The least recently used copy goes first. A copy of the wrong size is never used.
     */
    public function testCacheLimit(): void
    {
        $cache = new FileCache();
        $names = [];
        foreach (['a', 'b', 'c'] as $i => $letter) {
            $content = str_repeat($letter, 40);
            $names[$letter] = hash('sha256', $content);
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $content);
            $this->assertSame($content, stream_get_contents($cache->store($names[$letter], $stream, 40)));
            if ($i < 2) {
                touch($this->cache . DS . $names[$letter], time() - 100 + $i);
            }
        }
        clearstatcache();
        $this->assertNull($cache->open($names['a'], 40));
        $this->assertNull($cache->open($names['b'], 39));
        $copy = $cache->open($names['b'], 40);
        $this->assertSame(str_repeat('b', 40), stream_get_contents($copy));
        fclose($copy);
        touch($this->cache . DS . $names['c'], time() - 8 * 86400);
        clearstatcache();
        $this->assertSame(1, $cache->prune());
        Configure::write('Cde.cacheBytes', 0);
        $this->assertNull((new FileCache())->open($names['b'], 40));
    }

    /**
     * Limit downloads of one link and transfer the file once.
     */
    public function testPublicLinkLimit(): void
    {
        $revision = $this->submitted();
        Configure::write('Cde.publicLinkLimit', 2);
        $key = self::PROJECT . '/' . $revision->id;
        $this->post('/revisions/release/' . $key . '/shared');
        $this->post('/links/public-link/' . $key . '/create');
        $url = $this->publicDownloadPath('/documents/document/' . self::PROJECT . '/' . $revision->document_id);
        $this->session(['Auth' => null]);
        $before = $this->downloads;
        for ($i = 0; $i < 2; $i++) {
            $this->get($url);
            $this->assertResponseEquals('data');
        }
        $this->assertSame(1, $this->downloads - $before);
        $this->assertSame(2, $this->logged('public_download'));
        $this->get($url);
        $this->assertResponseCode(429);
        $this->assertHeader('Retry-After', '600');
        $this->_request = ['environment' => ['REMOTE_ADDR' => '192.0.2.9']];
        $this->get($url);
        $this->assertResponseOk();
    }

    /**
     * A failed submission leaves neither a revision nor a staged copy.
     */
    public function testStagedSubmission(): void
    {
        $revision = $this->submitted();
        $staged = fn(): array => array_filter(
            array_keys($this->contents),
            static fn($path) => str_contains($path, '/_STAGING/'),
        );
        $this->assertSame([], $staged());
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'next';
        $this->contents['/Projects/Building/_CDE_STORAGE/PZI/ARC/Plan/R02/Plan.pdf'] = 'oops';
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
        ]);
        $this->assertSame(1, $this->fetchTable('Revisions')->find()->count());
        $this->assertSame(1, $this->fetchTable('Documents')->get($revision->document_id)->latest);
        $this->assertSame([], $staged());
    }

    /**
     * A file over the MCP limit goes through the portal.
     */
    public function testMcpUploadLimit(): void
    {
        $this->link();
        $before = Configure::read('Mcp.maxUploadBytes');
        Configure::write('Mcp.maxUploadBytes', 6);
        try {
            $args = ['stage' => 'PZI', 'folder' => 'ARC', 'dry_run' => false];
            $this->denied('upload_cde_file', $args + ['filename' => 'Big.pdf', 'base64' => base64_encode('0123456789')]);
            $this->assertArrayNotHasKey(self::ROOT . '/ARC/Big.pdf', $this->contents);
        } finally {
            Configure::write('Mcp.maxUploadBytes', $before);
        }
    }

    /**
     * Wait longer after each failure. A changed file is read again at once.
     */
    public function testUnreadableExportBackOff(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $this->tree[$folder] = ['Bad.pdf' => 4];
        $this->httpErrors = [$folder . '/Bad.pdf'];
        $this->scan(1000);
        $tries = [];
        for ($now = 1060; $now <= 1060 + 60 * 20; $now += 60) {
            $before = $this->downloads;
            $this->scan($now);
            if ($this->downloads > $before) {
                $tries[] = ($now - 1060) / 60;
            }
            $this->assertTrue($this->fetchTable('Entries')->find()->firstOrFail()->read_failed);
        }
        $this->assertSame([0, 1, 3, 7, 15], $tries);
        $this->httpErrors = [];
        $this->mtime++;
        $this->scan($now);
        $this->scan($now + 60);
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $this->assertFalse($entry->read_failed);
        $this->assertSame(0, $entry->read_failures);
        $this->assertNotNull($entry->checksum);
    }

    /**
     * The author cannot decide, comment or annotate under an independent review.
     */
    public function testAuthorCannotDecideIndependentReview(): void
    {
        $revision = $this->submitted();
        $this->fetchTable('Spaces')->updateAll(['independent_review' => true], ['project_id' => self::PROJECT]);
        $url = '/reviews/decide/' . self::PROJECT . '/' . $revision->id;
        foreach (['returned', 'rejected', 'comment'] as $decision) {
            $this->post($url, ['decision' => $decision, 'comment' => 'Own']);
            $this->assertResponseCode(403);
        }
        $this->assertNull($this->fetchTable('Revisions')->get($revision->id)->review_result);
        $this->post($url, ['decision' => 'assigned', 'reviewer_id' => '']);
        $this->assertRedirect();
    }

    /**
     * Page long lists, keep their totals and find references beyond the first matches.
     */
    public function testLongLists(): void
    {
        $this->link();
        $documents = $this->fetchTable('Documents');
        $revisions = $this->fetchTable('Revisions');
        $logs = $this->fetchTable('ActivityLogs');
        $notices = $this->fetchTable('Notifications');
        $now = DateTime::now();
        $documents->getConnection()->transactional(function () use ($documents, $revisions, $logs, $notices, $now): void {
            for ($i = 1; $i <= 130; $i++) {
                $path = sprintf('ARC/N%03d.pdf', $i);
                $doc = $documents->newEmptyEntity();
                $doc->patch([
                    'id' => Text::uuid(), 'project_id' => self::PROJECT, 'stage' => 'PZI', 'path' => $path,
                    'path_key' => hash('sha256', 'PZI/' . $path), 'latest' => 1, 'shared' => 1, 'published' => 0,
                    'created' => $now,
                ], ['guard' => false]);
                $documents->saveOrFail($doc, ['atomic' => false]);
                $revision = $revisions->newEmptyEntity();
                $revision->patch([
                    'id' => Text::uuid(), 'document_id' => $doc->id, 'number' => 1, 'size' => 4, 'mtime' => 500,
                    'checksum' => hash('sha256', 'data'), 'purpose' => 'Test', 'purpose_code' => 'review',
                    'storage_path' => "_CDE_STORAGE/PZI/$path/R01/" . basename($path), 'author_id' => USER_COMMON,
                    'created' => $now, 'shared_at' => $now, 'shared_by' => USER_COMMON,
                ], ['guard' => false]);
                $revisions->saveOrFail($revision, ['atomic' => false]);
                $log = $logs->newEmptyEntity();
                $log->patch([
                    'project_id' => self::PROJECT, 'stage' => 'PZI', 'actor_id' => USER_COMMON, 'action' => 'shared',
                    'document_id' => $doc->id, 'revision_id' => $revision->id, 'path' => $path, 'created' => $now,
                ], ['guard' => false]);
                $logs->saveOrFail($log, ['atomic' => false]);
                $notice = $notices->newEmptyEntity();
                $notice->patch([
                    'activity_id' => $log->id, 'user_id' => USER_ADMIN, 'available' => $now,
                ], ['guard' => false]);
                $notices->saveOrFail($notice, ['atomic' => false]);
            }
        });
        $list = '/documents/index/' . self::PROJECT . '?stage=PZI&tab=';
        foreach (['catalog', 'activity', 'shared'] as $tab) {
            $this->get($list . $tab);
            $this->assertResponseOk();
            $this->assertResponseContains('<small>130</small>');
            $this->assertSame(100, substr_count((string)$this->_response->getBody(), 'data-row-actions'));
            $this->assertResponseContains('page=2');
            $this->get($list . $tab . '&page=2');
            $this->assertSame(30, substr_count((string)$this->_response->getBody(), 'data-row-actions'));
            $this->get($list . $tab . '&q=N13&page=9');
            $this->assertSame(1, substr_count((string)$this->_response->getBody(), 'data-row-actions'));
        }
        $this->assertResponseContains('<span class="notice-count">99+</span>');
        $this->get('/notifications/index/' . self::PROJECT . '?stage=PZI&tab=notifications');
        $oldest = $logs->find()->orderByAsc('id')->firstOrFail()->id;
        $this->get('/notifications/index/' . self::PROJECT . '?stage=PZI&tab=notifications&before=' . ($oldest + 10));
        $this->assertSame(10, substr_count((string)$this->_response->getBody(), 'class="new-notice"'));

        $page = $this->cdeCall('list_cde_revisions', ['stage' => 'PZI', 'state' => 'shared', 'limit' => 20, 'page' => 7]);
        $this->assertSame([130, 10, null], [$page['total'], count($page['items']), $page['next_page']]);
        $this->assertSame(1, $this->cdeCall('list_cde_revisions', ['stage' => 'PZI', 'q' => 'N077'])['total']);
        $this->assertSame(0, $this->cdeCall('list_cde_revisions', ['stage' => 'PZI', 'state' => 'archive'])['total']);
        $this->assertSame(130, $this->cdeCall('list_cde_documents', ['stage' => 'PZI'])['total']);

        $doc = $documents->find()->where(['path' => 'ARC/N001.pdf'])->firstOrFail();
        $url = '/documents/references/' . self::PROJECT . '/' . $doc->id;
        $this->get($url);
        $this->assertCount(50, json_decode((string)$this->_response->getBody(), true));
        $this->get($url . '?q=n130');
        $found = json_decode((string)$this->_response->getBody(), true);
        $this->assertCount(1, $found);
        $edit = '/documents/document/' . self::PROJECT . '/' . $doc->id;
        $this->get($edit);
        $this->assertResponseContains('data-reference-search');
        $this->post($edit, [
            'edit_version' => (string)$doc->edit_version, 'document_no' => 'A', 'title' => '', 'location' => '',
            'document_type' => 'drawing', 'reference_revision_id' => $found[0]['value'],
        ]);
        $this->assertSame($found[0]['value'], $documents->get($doc->id)->reference_revision_id);
        $this->login(USER_COMMON);
        $this->get($url);
        $this->assertResponseCode(403);
    }
}
