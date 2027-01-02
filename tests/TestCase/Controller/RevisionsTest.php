<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Command\NotifyCommand;
use App\Command\ScanCommand;
use App\Lib\DocumentMetadata;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Dom\HTMLDocument;

/** Submission, release, withdrawal and document metadata. */
class RevisionsTest extends CdeTestCase
{
    /**
     * Issuing the same bytes for construction requires a separate snapshot and positive authorization.
     */
    public function testPurposeReissueAndSiteAccess(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Plan.pdf' => 4];
        $this->tree['/Projects/Building/02_DGD/01_WIP/ARC/05_EXPORT'] = ['Permit.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entries = $this->fetchTable('Entries')->find()->all()->indexBy('stage')->toArray();
        $submit = '/revisions/submit/' . self::PROJECT . '/';
        $release = '/revisions/release/' . self::PROJECT . '/';
        $snapshot = '/files/snapshot/' . self::PROJECT . '/';
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $revisions = $this->fetchTable('Revisions');
        $this->post($submit . $entries['DGD']->id, [
            'purpose' => 'construction', 'checksum' => $entries['DGD']->checksum,
        ]);
        $path = $submit . $entries['PZI']->id;
        $data = ['checksum' => $entries['PZI']->checksum];
        $this->post($path, ['purpose' => 'Please approve for site'] + $data);
        $this->assertSame(0, $revisions->find()->count());
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'viewer', 'cde_stages' => ['PZI', 'DGD'],
        ]);
        $this->post($path, ['purpose' => 'tender'] + $data);
        $first = $revisions->find()->firstOrFail();
        $this->post($release . $first->id . '/shared');
        $this->post($release . $first->id . '/published', ['construction' => '1']);
        $this->assertSame('tender', $revisions->get($first->id)->suitability);
        $this->assertSame(0, $this->fetchTable('Notifications')->find()->count());
        $this->login(USER_COMMON);
        $this->get($snapshot . $first->id);
        $this->assertResponseCode(403);
        $this->get($index . 'catalog');
        $this->assertResponseNotContains('Plan.pdf');
        $this->login(USER_ADMIN);
        $this->get($index . 'catalog');
        $this->assertResponseContains('name="reissue"');
        $data['reissue'] = $first->id;
        $this->post($path, ['purpose' => 'tender'] + $data);
        $this->assertSame(1, $revisions->find()->count());
        $this->post($path, ['purpose' => 'construction'] + $data);
        $second = $revisions->find()->where(['number' => 2])->firstOrFail();
        $this->assertSame($first->checksum, $second->checksum);
        $this->assertNotSame($first->storage_path, $second->storage_path);
        $preview = '/previews/preview-revision/' . self::PROJECT . '/';
        foreach ([$preview, '/reviews/review/' . self::PROJECT . '/'] as $url) {
            $this->get($url . $second->id);
            $this->assertResponseOk();
            $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
            $options = $page->querySelectorAll('dialog.pdf-compare select[data-base] option');
            $this->assertCount(1, $options);
            $this->assertStringEndsWith($snapshot . $first->id, $options->item(0)->getAttribute('value'));
        }
        $this->get($preview . $first->id);
        $this->assertResponseNotContains('data-compare');
        $this->post($release . $second->id . '/shared');
        $this->assertSame('coordination', $revisions->get($second->id)->suitability);
        $this->post($release . $second->id . '/published');
        $this->assertNull($revisions->get($second->id)->published_at);
        $this->post($release . $second->id . '/published', ['construction' => '1']);
        $this->assertSame('construction', $revisions->get($second->id)->suitability);
        $this->login(USER_COMMON);
        $this->get('/notifications/index/' . self::PROJECT . '?stage=PZI&tab=notifications');
        $this->assertResponseOk();
        $this->assertResponseContains('Plan.pdf');
        $this->assertResponseNotContains('R01');
        $this->get($index . 'catalog&purpose=tender');
        $this->assertResponseNotContains('Plan.pdf');
        $this->get($index . 'published&q=plan&discipline=ARC');
        $this->assertResponseContains('Plan.pdf');
        $this->assertResponseNotContains('R01');
        $this->get($index . 'published&discipline=STR');
        $this->assertResponseNotContains('Plan.pdf');
        $this->get($snapshot . $second->id);
        $this->assertResponseEquals('data');
        $ack = '/revisions/acknowledge/' . self::PROJECT . '/' . $second->id;
        $review = '/reviews/review/' . self::PROJECT . '/' . $second->id;
        $this->get($review);
        $this->assertResponseContains('/acknowledge/');
        $this->assertResponseNotContains('data-compare');
        $this->assertResponseNotContains($snapshot . $first->id);
        $this->post($ack);
        $this->assertRedirect();
        $this->post($ack);
        $this->assertSame(1, $this->fetchTable('ActivityLogs')->find()->where([
            'action' => 'acknowledged', 'actor_id' => USER_COMMON, 'revision_id' => $second->id,
        ])->count());
        $this->assertSame(USER_ADMIN, $revisions->get($second->id)->published_by);
        $this->login(USER_ADMIN);
        $this->get($review);
        $this->assertResponseContains('Regular User');
        $this->post($ack);
        $this->assertResponseCode(403);
        $this->post($path, ['purpose' => 'tender', 'reissue' => $second->id] + $data);
        $third = $revisions->find()->where(['number' => 3])->firstOrFail();
        $this->post($release . $third->id . '/shared');
        $this->post($release . $third->id . '/published');
        $this->login(USER_COMMON);
        $this->get($snapshot . $second->id);
        $this->assertResponseCode(403);
        $this->get('/notifications/index/' . self::PROJECT . '?stage=PZI&tab=notifications');
        $this->assertResponseNotContains('Plan.pdf');
    }

    public function testWithdrawIndependentReleasesAndSiteAccess(): void
    {
        $this->linkLegacy();
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'viewer', 'cde_stages' => ['PZI'],
        ]);
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Plan.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $this->post('/revisions/submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'construction', 'checksum' => $entry->checksum,
        ]);
        $table = $this->fetchTable('Revisions');
        $revision = $table->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $withdraw = '/revisions/withdraw/' . $key;
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $this->post('/revisions/release/' . $key . '/shared');
        $this->post('/revisions/release/' . $key . '/published', ['construction' => '1']);
        $shared = '/Projects/Building/03_PZI/02_SHARED/ARC/Plan.pdf';
        $published = '/Projects/Building/03_PZI/03_PUBLISHED/ARC/Plan.pdf';
        $this->get($index . 'shared');
        $this->assertResponseContains($withdraw . '/shared');
        $this->assertResponseNotContains($withdraw . '/published');
        $this->get($index . 'published');
        $this->assertResponseContains($withdraw . '/published');
        $this->get('/reviews/review/' . $key);
        $this->assertResponseContains($withdraw . '/shared');
        $this->assertResponseContains($withdraw . '/published');
        $this->login(USER_COMMON);
        $this->get('/reviews/review/' . $key);
        $this->assertResponseNotContains($withdraw);
        $this->post($withdraw . '/published', ['review_version' => '2', 'comment' => 'test']);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->post($withdraw . '/published', ['review_version' => '2', 'comment' => '   ']);
        $this->assertRedirect();
        $this->assertSame('data', $this->contents[$published]);
        $this->post($withdraw . '/shared', ['review_version' => '2']);
        $this->assertRedirect();
        $this->assertArrayNotHasKey($shared, $this->contents);
        $this->assertSame('data', $this->contents[$published]);
        $this->get($index . 'shared');
        $this->assertResponseContains(__('No revisions to display.'));
        $this->get($index . 'published');
        $this->assertRevisionRows([$revision->id]);
        $this->post($withdraw . '/published', ['review_version' => '2', 'comment' => 'stale']);
        $this->assertSame('data', $this->contents[$published]);
        $this->post($withdraw . '/published', ['review_version' => '3', 'comment' => 'Incorrect dimensions']);
        $this->assertRedirect();
        $this->assertArrayNotHasKey($published, $this->contents);
        $this->assertSame('data', $this->contents['/Projects/Building/' . $revision->storage_path]);
        $this->assertNotNull($table->get($revision->id)->published_at);
        $this->assertNotNull($table->get($revision->id)->shared_at);
        $this->get('/reviews/review/' . $key);
        $this->assertResponseContains('Incorrect dimensions');
        $this->assertResponseNotContains($withdraw);
        $this->get($index . 'archive');
        $this->assertRevisionRows([$revision->id], true);
        $this->get('/previews/preview-revision/' . $key . '?from=archive');
        $this->assertResponseOk();
        $this->assertResponseContains(__('Publication revoked. Do not use this revision for construction.'));
        $this->assertResponseContains('tab=archive');
        $this->get($index . 'reviews');
        $this->assertResponseNotContains('Plan.pdf');
        $this->post($withdraw . '/published', ['review_version' => '4', 'comment' => 'duplicate']);
        $this->assertResponseCode(403);
        $this->login(USER_COMMON);
        $this->get('/previews/preview-revision/' . $key);
        $this->assertResponseCode(403);
        $this->get('/files/snapshot/' . $key);
        $this->assertResponseCode(403);
        $this->get($index . 'site');
        $this->assertResponseNotContains('Plan.pdf');
        $this->get('/revisions/check/' . $key);
        $this->assertResponseContains(__('Publication revoked. Do not use this revision for construction.'));
        $this->assertResponseNotContains('/review/');
        $this->get('/notifications/index/' . self::PROJECT . '?stage=PZI&tab=notifications');
        $this->assertResponseContains(__('Publication revoked'));
        $this->assertResponseNotContains('Incorrect dimensions');
        $this->assertResponseNotContains('/review/');
        $this->assertResponseNotContains(__('Withdrawn from Shared'));
        $this->assertSame(2, $this->fetchTable('Notifications')->find()->count());
        $this->assertNoMailSent();
        $base = Configure::read('App.fullBaseUrl');
        Configure::write('App.fullBaseUrl', 'https://portal.example.test');
        try {
            $worker = new NotifyCommand();
            $this->assertSame(0, $worker->execute(new Arguments([], [], []), $this->createStub(ConsoleIo::class)));
            $this->assertMailCount(1);
            $this->assertMailContainsText(__('Publication revoked'));
            $this->assertMailContainsText('tab=notifications');
            $this->assertMailContainsText('Plan.pdf');
        } finally {
            Configure::write('App.fullBaseUrl', $base);
        }
    }

    /**
     * An independent publication revocation must still take effect if the mirror has been edited on SMB.
     */
    public function testRevokeWithMismatchedMirror(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Plan.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $this->post('/revisions/submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum,
        ]);
        $table = $this->fetchTable('Revisions');
        $revision = $table->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $this->post('/revisions/release/' . $key . '/shared');
        $this->post('/revisions/release/' . $key . '/published');
        $published = '/Projects/Building/03_PZI/03_PUBLISHED/ARC/Plan.pdf';
        $this->contents[$published] = 'edit';
        $this->post('/revisions/withdraw/' . $key . '/published', [
            'review_version' => '2', 'comment' => 'Changed externally',
        ]);
        $this->assertRedirect();
        $doc = $this->fetchTable('Documents')->get($revision->document_id);
        $this->assertSame(1, $doc->shared);
        $this->assertSame(0, $doc->published);
        $this->assertSame('edit', $this->contents[$published]);
        $this->assertSame('data', $this->contents['/Projects/Building/03_PZI/02_SHARED/ARC/Plan.pdf']);
        $this->assertFlashMessage(__('Withdrawn in CDE. Check the copy in project storage immediately.'));
        $this->get('/reviews/review/' . $key);
        $this->assertResponseContains(__('Coordination only. Not for construction.'));
        $this->assertResponseNotContains(__('Authorize publication'));
        $this->get('/notifications/audit/' . self::PROJECT . '?stage=PZI&tab=audit');
        $this->assertResponseContains(__('Withdrawal from storage not confirmed'));
        $this->post('/revisions/submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'tender', 'checksum' => $entry->checksum, 'reissue' => $revision->id,
        ]);
        $second = $table->find()->where(['number' => 2])->firstOrFail();
        $approve = '/reviews/decide/' . self::PROJECT . '/' . $second->id;
        $this->post($approve, ['decision' => 'published']);
        $this->assertNull($table->get($second->id)->published_at);
        $this->assertSame('edit', $this->contents[$published]);
        $this->contents[$published] = 'data';
        $this->post($approve, ['decision' => 'published']);
        $this->assertNotNull($table->get($second->id)->published_at);
    }

    public function testSiteGroupsOnlyMatchingReleasesByDiscipline(): void
    {
        $this->link();
        $this->tree[self::ROOT]['General.pdf'] = 4;
        $this->tree[self::ROOT . '/STR']['Frame.pdf'] = 4;
        $this->tree[self::ROOT . '/ARC']['Roof.pdf'] = 4;
        foreach (['General.pdf', 'STR/Frame.pdf', 'ARC/Plan.pdf', 'ARC/Roof.pdf'] as $path) {
            $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
                'path' => $path, 'size' => '4', 'mtime' => '500', 'purpose' => 'construction',
            ]);
            $document = $this->fetchTable('Documents')->find()->where(['path' => $path])->firstOrFail();
            $revision = $this->fetchTable('Revisions')->find()
                ->where(['document_id' => $document->id])->firstOrFail();
            $this->post('/reviews/decide/' . self::PROJECT . '/' . $revision->id, [
                'decision' => 'published', 'construction' => '1',
            ]);
            $this->assertRedirect();
        }
        $url = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=site';
        $this->get($url);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $groups = $page->querySelectorAll('.site-discipline');
        $this->assertCount(3, $groups);
        $this->assertSame('ARC', $groups[0]->querySelector('h3')->textContent);
        $this->assertCount(2, $groups[0]->querySelectorAll('article'));
        $this->assertSame('STR', $groups[1]->querySelector('h3')->textContent);
        $this->assertSame('Frame', $groups[1]->querySelector('strong')->textContent);
        $this->assertSame(__('No discipline'), $groups[2]->querySelector('h3')->textContent);
        $this->assertSame('General', $groups[2]->querySelector('strong')->textContent);
        $this->get($url . '&q=Frame');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(1, $page->querySelectorAll('.site-discipline'));
        $this->assertSame('STR', $page->querySelector('.site-discipline h3')->textContent);
    }

    /**
     * Direct submission never registers other WIP files, even when the working file is overwritten.
     */
    public function testWorkingSubmissionAndTransfer(): void
    {
        $this->link();
        $base = self::URL . 'index/' . self::PROJECT . '?stage=PZI';
        $this->get($base . '&folder=ARC');
        $this->assertResponseOk();
        $this->assertResponseContains(__('Submit revision'));
        $this->assertResponseContains('name="purpose"');
        $this->assertResponseContains('name="reviewer_id"');
        $action = '/revisions/submit-working/' . self::PROJECT . '/PZI';
        $this->assertResponseContains($action);
        $data = ['path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'construction'];
        $this->post($action, ['mtime' => '499'] + $data);
        $this->assertRedirect($base . '&folder=ARC');
        $table = $this->fetchTable('Revisions');
        $this->assertSame(0, $table->find()->count());
        $this->post($action, $data);
        $first = $table->find()->firstOrFail();
        $review = '/reviews/review/' . self::PROJECT . '/';
        $this->assertRedirect($review . $first->id);
        $this->get($review . $first->id);
        $this->assertResponseOk();
        $this->assertResponseContains('data-direct-publish');
        $this->assertResponseContains('name="construction"');
        $this->assertSame(hash('sha256', 'data'), $first->checksum);
        $this->assertSame(0, $this->fetchTable('Entries')->find()->count());
        $this->assertSame(1, $this->fetchTable('Documents')->find()->count());
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'edit';
        $this->get('/files/snapshot/' . self::PROJECT . '/' . $first->id);
        $this->assertResponseEquals('data');
        $release = '/revisions/release/' . self::PROJECT . '/' . $first->id;
        $this->post($release . '/shared');
        $this->assertSame('data', $this->contents['/Projects/Building/03_PZI/02_SHARED/ARC/Plan.pdf']);
        $this->post($release . '/published', ['construction' => '1']);
        $this->get('/reviews/review/' . self::PROJECT . '/' . $first->id);
        $this->assertResponseOk();
        $this->assertResponseContains('data:image/svg+xml;base64,');
        $this->assertResponseContains('/check/' . self::PROJECT . '/' . $first->id);
        $this->get($base . '&tab=site');
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNull($page->querySelector('nav.primary'));
        $this->assertNotNull($page->querySelector('.site-search:not([open]) .site-filter'));
        $this->assertSame('ARC', $page->querySelector('.site-discipline h3')->textContent);
        $row = $page->querySelector('.site-discipline > article');
        $this->assertSame($review . $first->id, $row->querySelector('.drawing')->getAttribute('href'));
        $this->assertSame('Plan.pdf', $row->querySelector('.drawing')->getAttribute('title'));
        $this->assertSame('Plan', $row->querySelector('strong')->textContent);
        $this->assertSame('R01', $row->querySelector('b')->textContent);
        $this->assertStringContainsString('PDF', $row->querySelector('small')->textContent);
        $this->assertStringNotContainsString('Plan.pdf', $row->textContent);
        foreach (['snapshot', 'check'] as $siteAction) {
            $href = ($siteAction === 'snapshot' ? '/files/' : '/revisions/') . $siteAction . '/' . self::PROJECT . '/' . $first->id;
            $this->assertNotNull($row->querySelector('.site-actions a[href="' . $href . '"]'));
        }
        $filtered = $base . '&tab=site&q=Plan&discipline=ARC';
        $this->get($filtered);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('.site-search[open] input[value="Plan"]'));
        $this->assertCount(1, $page->querySelectorAll('.site-home article'));
        $refresh = $page->querySelector('.site-home > div[data-result] ~ p[data-result]:last-child a');
        $this->assertSame($filtered, $refresh->getAttribute('href'));
        $transfer = '/revisions/transfer/' . self::PROJECT . '/' . $first->id;
        $this->post($transfer, ['target' => 'PZI/copy/ARC']);
        $this->assertResponseCode(403);
        $this->post($transfer, ['target' => 'DGD/link']);
        $this->assertRedirect();
        $this->get('/projects/overview/' . self::PROJECT . '?stage=DGD');
        $this->assertResponseContains($first->id);
        $this->post($transfer, ['target' => 'DGD/copy/ARC']);
        $this->assertRedirect();
        $copy = $this->fetchTable('Documents')->find()->where(['stage' => 'DGD'])->firstOrFail();
        $this->assertSame($first->id, $copy->origin_revision_id);
        $this->assertNotSame($copy->id, $first->document_id);
        $this->assertSame(0, $copy->latest);
        $target = '/Projects/Building/02_DGD/01_WIP/ARC/Plan.pdf';
        $this->assertSame('data', $this->contents[$target]);
        $this->contents[$target] = 'test';
        $this->post($transfer, ['target' => 'DGD/copy/ARC']);
        $this->assertSame('test', $this->contents[$target]);
        $this->post($action, ['reissue' => $first->id] + $data);
        $second = $table->find()->where(['number' => 2])->firstOrFail();
        $this->assertRedirect($review . $second->id);
        $this->assertSame($first->document_id, $second->document_id);
        $this->assertSame('data', $this->contents['/Projects/Building/' . $first->storage_path]);
        $this->assertSame('edit', $this->contents['/Projects/Building/' . $second->storage_path]);
        $release = '/revisions/release/' . self::PROJECT . '/' . $second->id;
        $this->get($base . '&folder=ARC');
        $this->assertFileLinks([[$second, ['In review']]]);
        $this->assertResponseNotContains($review . $first->id);
        $this->post($release . '/shared');
        foreach (['&folder=ARC', '&all=1', '&q=Plan'] as $view) {
            $this->get($base . $view);
            $this->assertFileLinks([[$second, ['Shared']]]);
            $this->assertResponseNotContains($review . $first->id);
        }
        $this->get($base . '&tab=catalog');
        $this->assertFileLinks([[$second, ['Shared']], [$first, ['Published']]]);
        $this->post($release . '/published', ['construction' => '1']);
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'viewer', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get('/revisions/check/' . self::PROJECT . '/' . $first->id);
        $this->assertResponseOk();
        $this->assertResponseContains('R01');
        $this->assertResponseContains('R02');
        $this->assertResponseContains($second->id);
        $this->assertResponseNotContains('/snapshot/');
        $this->get('/files/snapshot/' . self::PROJECT . '/' . $first->id);
        $this->assertResponseCode(403);
        $this->post($action, $data);
        $this->assertResponseCode(403);
    }

    /**
     * The export opens the live viewer. Its submission must open the exact immutable revision.
     */
    public function testNonPdfRevisionViewer(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['House.ifc' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $this->get($index . 'catalog');
        $this->assertResponseContains('/preview/');
        $this->assertResponseContains('/submit/');
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $this->post('/revisions/submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum,
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $review = '/reviews/review/' . self::PROJECT . '/' . $revision->id;
        $this->get($index . 'activity');
        $this->assertResponseContains($review);
        $this->assertRevisionRows([$revision->id], true);
        $this->get('/previews/preview-revision/' . self::PROJECT . '/' . $revision->id);
        $this->assertResponseOk();
        $this->assertResponseContains('class="ifc-reader"');
        $this->assertResponseNotContains('class="review-panel"');
        $this->get($review);
        $this->assertResponseOk();
        $this->assertResponseContains('class="ifc-reader"');
        $this->assertReviewLayout('ifc');
        $this->assertResponseContains('ifc/viewer.js');
        $this->assertResponseContains('/snapshot/' . self::PROJECT . '/' . $revision->id);
        $this->assertResponseNotContains('data-pdf=');
        $this->assertResponseContains('name="decision"');
    }

    /**
     * Publishing a pending review takes the protected copy and leaves Shared independent.
     */
    public function testDirectPublication(): void
    {
        $this->link();
        $base = self::URL . 'index/' . self::PROJECT . '?stage=PZI';
        $submit = '/revisions/submit-working/' . self::PROJECT . '/PZI';
        $decide = '/reviews/decide/' . self::PROJECT . '/';
        $read = '/reviews/review/' . self::PROJECT . '/';
        $shared = '/Projects/Building/03_PZI/02_SHARED/ARC/Plan.pdf';
        $published = '/Projects/Building/03_PZI/03_PUBLISHED/ARC/Plan.pdf';
        $data = ['path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'construction'];
        $table = $this->fetchTable('Revisions');
        $this->post($submit, $data);
        $first = $table->find()->firstOrFail();
        $this->get($read . $first->id);
        $this->assertResponseOk();
        $this->assertReviewLayout('pdf');
        $this->assertResponseContains(__('Approve for publication'));
        $this->assertResponseContains('data-direct-publish');
        $this->assertResponseContains('name="construction"');
        $this->post($decide . $first->id, ['decision' => 'published']);
        $this->assertNull($table->get($first->id)->published_at);
        $publish = ['decision' => 'published', 'construction' => '1', 'comment' => 'Checked plan'];
        $this->post($decide . $first->id, ['review_version' => '1'] + $publish);
        $this->assertArrayNotHasKey($published, $this->contents);
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'next';
        $this->post($decide . $first->id, $publish);
        $this->assertRedirect();
        $this->assertSame('data', $this->contents[$published]);
        $this->assertArrayNotHasKey($shared, $this->contents);
        $this->get($base . '&tab=reviews');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Plan.pdf');
        $this->get($read . $first->id);
        $this->assertResponseNotContains('name="decision"');
        $this->assertResponseContains('Checked plan');
        $this->assertResponseContains('/check/' . self::PROJECT . '/' . $first->id);
        $this->post($decide . $first->id, $publish);
        $this->assertResponseCode(403);

        $this->post($submit, $data);
        $second = $table->find()->where(['number' => 2])->firstOrFail();
        $this->post($decide . $second->id, ['decision' => 'shared']);
        $this->assertSame('next', $this->contents[$shared]);
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'last';
        $this->post($submit, ['purpose' => 'tender'] + $data);
        $third = $table->find()->where(['number' => 3])->firstOrFail();
        $this->get($read . $third->id);
        $this->assertResponseNotContains('name="construction"');
        $this->post($decide . $third->id, ['decision' => 'published']);
        $third = $table->get($third->id, contain: ['Documents']);
        $this->assertSame(2, $third->document->shared);
        $this->assertSame(3, $third->document->published);
        $this->get(self::URL . 'document/' . self::PROJECT . '/' . $third->document_id);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $button = $page->querySelector('.document-links > a:first-child.published-download');
        $this->assertStringContainsString('R03', $button->textContent);
        $this->assertStringContainsString('snapshot/' . self::PROJECT . '/' . $third->id, $button->getAttribute('href'));
        $this->assertNotNull($page->querySelector('.document-links a[href*="/download/"]'));
        $this->assertNull($third->shared_at);
        $this->assertNull($third->shared_by);
        $this->assertSame(USER_ADMIN, $third->published_by);
        $this->assertSame('tender', $third->suitability);
        $this->assertSame('next', $this->contents[$shared]);
        $this->assertSame('last', $this->contents[$published]);
        $this->assertSame('data', $this->contents['/Projects/Building/' . $first->storage_path]);
        $this->get($base . '&folder=ARC');
        $page = $this->assertFileLinks([[$third, ['Published']]]);
        $this->assertResponseNotContains($read . $second->id);
        $this->assertNull($page->querySelector('td.state a[href*="/document/"]'));
        $this->get($base . '&tab=archive');
        $this->assertResponseContains($read . $first->id);
        $this->assertResponseNotContains($read . $second->id);
        $this->post('/revisions/release/' . self::PROJECT . '/' . $second->id . '/published', ['construction' => '1']);
        $this->assertSame('last', $this->contents[$published]);
    }

    /**
     * @return void
     */
    public function testSubmissionAndIndependentReleases(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $source = $folder . '/A101.pdf';
        $this->tree[$folder] = ['A101.pdf' => 4];
        $this->contents[$source] = 'data';
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $this->get($index . 'catalog');
        $this->assertResponseOk();
        $this->assertResponseContains($entry->checksum);
        $submit = '/revisions/submit/' . self::PROJECT . '/' . $entry->id;
        $data = ['purpose' => 'Coordination', 'checksum' => $entry->checksum];
        $this->contents[$source] = 'edit';
        $this->post($submit, $data);
        $this->assertRedirect($index . 'catalog');
        $revisions = $this->fetchTable('Revisions');
        $this->assertSame(0, $revisions->find()->count());
        $this->contents[$source] = 'data';
        $this->post($submit, $data);
        $first = $revisions->find()->firstOrFail();
        $this->assertRedirect('/reviews/review/' . self::PROJECT . '/' . $first->id);
        $this->assertSame('_CDE_STORAGE/PZI/ARC/A101/R01/A101.pdf', $first->storage_path);
        $this->assertSame(USER_ADMIN, $first->author_id);
        $this->assertSame(hash('sha256', 'data'), $first->checksum);
        $this->post($submit, $data);
        $this->assertSame(1, $revisions->find()->count());
        $this->contents[$source] = 'edit';
        $this->post('/projects/scan/' . self::PROJECT . '?stage=PZI');
        $this->assertTrue($this->fetchTable('Spaces')->get(self::PROJECT)->scan_requested);
        $args = new Arguments([self::PROJECT], [], ['project']);
        $this->assertSame(0, (new ScanCommand())->execute($args, $this->createStub(ConsoleIo::class)));
        $this->assertFalse($this->fetchTable('Spaces')->get(self::PROJECT)->scan_requested);
        $this->assertSame(hash('sha256', 'edit'), $this->fetchTable('Entries')->get($entry->id)->checksum);
        $this->get($index . 'activity');
        $this->assertResponseOk();
        $this->assertResponseContains(__('Coordination'));
        $release = '/revisions/release/' . self::PROJECT . '/';
        $shared = '/Projects/Building/03_PZI/02_SHARED/ARC/A101.pdf';
        $published = '/Projects/Building/03_PZI/03_PUBLISHED/ARC/A101.pdf';
        $this->tree[$folder]['A101.pdf'] = 5;
        $this->contents[$source] = 'draft';
        $this->post($release . $first->id . '/published');
        $this->assertArrayNotHasKey($published, $this->contents);
        $this->post($release . $first->id . '/shared');
        $this->assertRedirect();
        $this->assertSame('data', $this->contents[$shared]);
        $this->post($release . $first->id . '/published');
        $this->assertSame('data', $this->contents[$published]);
        $this->assertSame(0, $this->scan(1100));
        $this->assertSame(1, $this->scan(1160));
        $this->assertSame(1, $revisions->find()->count());
        $this->post($submit, $data);
        $this->assertSame(1, $revisions->find()->count());
        $data['checksum'] = hash('sha256', 'draft');
        $this->post($submit, $data);
        $second = $revisions->find()->where(['number' => 2])->firstOrFail();
        $this->assertSame($first->document_id, $second->document_id);
        $this->post($release . $second->id . '/shared');
        $this->assertSame('draft', $this->contents[$shared]);
        $this->assertSame('data', $this->contents[$published]);
        $this->get($index . 'published');
        $this->assertRevisionRows([$first->id]);
        $this->assertResponseContains('R01');
        $this->assertResponseNotContains('R02');
        $this->get($index . 'shared');
        $this->assertRevisionRows([$second->id]);
        $this->get($index . 'activity');
        $this->assertRevisionRows([$second->id, $first->id], true);
        $this->get($index . 'shared&discipline=STR');
        $this->assertResponseContains(__('No revisions to display.'));
        $this->post($release . $second->id . '/published');
        $this->post($release . $first->id . '/shared');
        $this->assertSame('draft', $this->contents[$shared]);
        $this->get($index . 'archive');
        $this->assertRevisionRows([$first->id], true);
        $this->assertResponseContains('R01');
        $this->assertResponseNotContains('R02');
        $this->assertSame(USER_ADMIN, $revisions->get($first->id)->published_by);
        unset($this->tree[$folder]['A101.pdf']);
        $this->scan(1220);
        $download = '/files/snapshot/' . self::PROJECT . '/' . $first->id;
        $this->get($download);
        $this->assertResponseEquals('data');
        $this->contents['/Projects/Building/' . $first->storage_path] = 'oops';
        $this->get($download);
        $this->assertRedirect();
    }

    public function testRegisterFilenameDefaultsAndManualChanges(): void
    {
        $this->linkLegacy();
        $stem = 'A.01.01 - Tloris pritličja';
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = [$stem . '.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $docs = $this->fetchTable('Documents');
        $doc = $docs->find()->firstOrFail();
        $this->assertSame('A.01.01', $doc->document_no);
        $this->assertSame('Tloris pritličja', $doc->title);

        // Simulate an untouched registration from before filename splitting was introduced.
        $docs->updateAll(['document_no' => $stem, 'title' => '', 'location' => 'North wing'], ['id' => $doc->id]);
        $url = self::URL . 'document/' . self::PROJECT . '/' . $doc->id;
        $this->get($url);
        $this->assertResponseContains('value="A.01.01"');
        $this->assertResponseContains('value="Tloris pritličja"');
        $this->assertResponseNotContains('North wing');
        $this->post($url, [
            'edit_version' => '0', 'document_no' => $stem, 'title' => '', 'document_type' => 'drawing',
        ]);
        $this->assertRedirect();
        $this->scan(1120);
        $current = DocumentMetadata::current($docs->get($doc->id));
        $this->assertSame($stem, $current['document_no']);
        $this->assertSame('', $current['title']);
        $this->assertArrayNotHasKey('location', $current);
    }

    public function testRegisterMetadataAndRelink(): void
    {
        $this->link();
        $register = self::URL . 'register/' . self::PROJECT . '/PZI';
        $catalog = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog';
        $this->get($catalog);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Plan.pdf');
        $this->post($register, ['path' => 'ARC/Plan.pdf']);
        $table = $this->fetchTable('Documents');
        $doc = $table->find()->firstOrFail();
        $url = self::URL . 'document/' . self::PROJECT . '/' . $doc->id;
        $this->assertRedirect($url);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&folder=ARC');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $link = $page->querySelector('td.state a');
        $this->assertSame(__('Registered'), $link->textContent);
        $this->assertStringContainsString($url, $link->getAttribute('href'));
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('name="document_no"');
        $this->assertResponseContains('value="Plan"');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('.metadata-fields label + input[name=document_no]'));
        $title = $page->querySelector('.metadata-fields input[name=title]');
        $this->assertFalse($title->hasAttribute('required'));
        $this->assertSame('', $title->getAttribute('value') ?? '');
        $this->assertSame('Plan', $page->querySelector('.document-card h1')->textContent);
        $thumbnail = $page->querySelector('.document-thumbnail');
        $this->assertStringContainsString('download/' . self::PROJECT . '/PZI', $thumbnail->getAttribute('data-pdf'));
        $this->assertStringContainsString('preview/' . self::PROJECT, $thumbnail->getAttribute('href'));
        $this->assertSame(__('WIP preview'), trim($thumbnail->querySelector('strong')->textContent));
        $this->assertNull($page->querySelector('details[open] .metadata'));
        $this->assertNull($page->querySelector('.published-download'));
        $this->assertNotNull($page->querySelector('.metadata-fields label + select[name=document_type]'));
        $this->assertNull($page->querySelector('[name=location]'));
        $this->assertCount(3, $page->querySelectorAll('fieldset > .metadata-fields > .input'));
        $this->assertNotNull($page->querySelector('fieldset > details:not([open]) select[name=responsible_id]'));
        $data = [
            'edit_version' => '0', 'document_no' => 'A101', 'title' => 'Ground floor',
            'location' => 'North wing', 'responsible_id' => USER_ADMIN, 'document_type' => 'drawing',
        ];
        $this->post($url, $data + ['latest' => 80, 'project_id' => self::OTHER, 'stage' => 'DGD']);
        $this->assertRedirect();
        $saved = $table->get($doc->id);
        $this->assertSame(self::PROJECT, $saved->project_id);
        $this->assertSame(0, $saved->latest);
        $this->assertSame('PZI', $saved->stage);
        $this->assertSame(USER_ADMIN, $saved->responsible_id);
        $this->assertNull($saved->location);
        $this->get($catalog . '&q=ground&discipline=ARC&type=drawing&state=wip');
        $this->assertResponseOk();
        $this->assertResponseContains('Ground floor');
        $this->get($catalog . '&q=A101&discipline=STR');
        $this->assertResponseNotContains('Ground floor');
        $this->get($catalog . '&state=published');
        $this->assertResponseNotContains('Ground floor');
        $this->post($url, ['title' => 'Stale'] + $data);
        $this->assertSame('Ground floor', $table->get($doc->id)->title);
        $data['edit_version'] = '1';
        foreach (
            [
            ['path' => 'ARC/Missing.pdf'], ['path' => 'STR/Other.pdf'], ['document_type' => 'invalid'],
            ['responsible_id' => self::OTHER], ['document_no' => ' '], ['reference_revision_id' => self::OTHER],
            ] as $invalid
        ) {
            $this->post($url, $invalid + $data);
            $this->assertResponseOk();
            $this->assertSame(1, $table->get($doc->id)->edit_version);
        }
        unset($this->tree[self::ROOT . '/ARC']['Plan.pdf']);
        $this->tree[self::ROOT . '/ARC']['Moved.pdf'] = 4;
        $this->post($url, ['path' => 'ARC/Moved.pdf', 'title' => ''] + $data);
        $this->assertRedirect();
        $this->assertSame('', $table->get($doc->id)->title);
        $this->post($register, ['path' => 'ARC/Moved.pdf']);
        $this->assertRedirect($url);
        $this->assertSame(1, $table->find()->count());
        $this->assertSame('ARC/Moved.pdf', $table->get($doc->id)->path);
        $this->get('/files/download/' . self::PROJECT . '/PZI?path=ARC/Moved.pdf');
        $this->assertResponseEquals('data');
        $this->assertSame(0, $this->fetchTable('Revisions')->find()->count());
        $this->get(self::URL . 'document/' . self::OTHER . '/' . $doc->id);
        $this->assertResponseCode(404);
    }

    /**
     * Snapshot labels, release paths and private sources stay independent of subsequent draft edits.
     */
    public function testSourceLinksAndRevisionMetadata(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC']['Design.pln'] = 4;
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Plan.pdf' => 4];
        $register = self::URL . 'register/' . self::PROJECT . '/PZI';
        $base = self::URL . 'document/' . self::PROJECT . '/';
        $table = $this->fetchTable('Documents');
        $this->post($register, ['path' => 'ARC/Design.pln']);
        $source = $table->find()->firstOrFail();
        $this->post($register, ['path' => 'ARC/05_EXPORT/Plan.pdf']);
        $doc = $table->find()->where(['path' => 'ARC/05_EXPORT/Plan.pdf'])->firstOrFail();
        $data = [
            'edit_version' => '0', 'document_no' => 'A101', 'title' => 'Issued title',
            'source_document_id' => $source->id, 'document_type' => 'drawing',
        ];
        $this->post($base . $doc->id, ['source_document_id' => $doc->id] + $data);
        $this->assertResponseOk();
        $this->post($base . $doc->id, $data);
        $this->assertRedirect();
        $this->get($base . $source->id);
        $this->assertResponseContains('Issued title');
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $this->post('/revisions/submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'Tender', 'checksum' => $entry->checksum,
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->assertSame('Issued title', $revision->document_metadata['title']);
        $this->assertArrayNotHasKey('location', $revision->document_metadata);
        $this->assertSame($source->id, $revision->document_metadata['source_document_id']);
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Renamed.pdf' => 4];
        $this->post($base . $doc->id, [
            'edit_version' => '1', 'title' => 'Draft title', 'path' => 'ARC/05_EXPORT/Renamed.pdf',
        ] + $data);
        $this->assertRedirect();
        $this->get($base . $doc->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Draft title');
        $this->assertResponseContains('Issued title');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $thumbnail = $page->querySelector('.document-thumbnail');
        $this->assertStringContainsString('snapshot/' . self::PROJECT . '/' . $revision->id, $thumbnail->getAttribute('data-pdf'));
        $this->assertStringContainsString('review/' . self::PROJECT . '/' . $revision->id, $thumbnail->getAttribute('href'));
        $this->assertSame(__('Review {0}', 'R01'), trim($thumbnail->querySelector('strong')->textContent));
        $this->post('/revisions/release/' . self::PROJECT . '/' . $revision->id . '/shared');
        $this->assertSame('data', $this->contents['/Projects/Building/03_PZI/02_SHARED/ARC/Plan.pdf']);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog&state=shared');
        $this->assertResponseContains('Issued title');
        $this->assertResponseNotContains('Draft title');
        $this->post(self::URL . 'register/' . self::PROJECT . '/DGD', ['path' => 'Other.pdf']);
        $other = $table->find()->where(['stage' => 'DGD'])->firstOrFail();
        $this->post($base . $other->id, [
            'source_document_id' => '', 'reference_revision_id' => $revision->id,
        ] + $data);
        $this->assertRedirect();
        $this->assertSame($revision->id, $table->get($other->id)->reference_revision_id);
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog');
        $this->assertResponseOk();
        $this->assertResponseContains('Issued title');
        $this->assertResponseNotContains('Draft title');
        $this->assertResponseNotContains('Design.pln');
        $this->assertResponseNotContains('/preview/');
        $this->assertResponseNotContains('/submit/');
        $this->assertResponseNotContains('/download/');
        $this->get($base . $doc->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Issued title');
        $this->assertResponseNotContains('Renamed.pdf');
        $this->assertResponseNotContains('name="document_no"');
        $this->get($base . $source->id);
        $this->assertResponseCode(403);
        $this->post($base . $doc->id, $data);
        $this->assertResponseCode(403);
    }

    public function testRecoveryAndRepeatedReview(): void
    {
        $this->link();
        $url = '/revisions/submit-working/' . self::PROJECT . '/PZI';
        $data = ['path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review'];
        $copy = '/Projects/Building/_CDE_STORAGE/PZI/ARC/Plan/R01/Plan.pdf';
        $this->contents[$copy] = 'oops';
        $table = $this->fetchTable('Revisions');
        // Documented for uploads (1805) and as the common File Station code (414).
        foreach ([414, 1805] as $code) {
            $this->existsCode = $code;
            $this->enableRetainFlashMessages();
            $this->post($url, $data);
            $this->assertFlashMessage(__(
                'Existing file could not be verified. Ask an administrator to reconcile {0} before retrying.',
                substr($copy, strlen('/Projects/Building/')),
            ));
            $this->assertSame(0, $table->find()->count());
            $this->assertSame('oops', $this->contents[$copy]);
        }
        $this->contents[$copy] = 'data';
        $this->post($url, $data);
        $first = $table->find()->firstOrFail();
        $key = self::PROJECT . '/' . $first->id;
        $this->post('/revisions/release/' . $key . '/shared');
        $this->post($url, $data);
        $this->assertSame(1, $table->find()->count());
        $this->post('/revisions/withdraw/' . $key . '/shared', ['review_version' => '1']);
        $this->post($url, $data);
        foreach (['returned', 'rejected'] as $index => $decision) {
            $last = $table->find()->where(['number' => $index + 2])->firstOrFail();
            $this->post('/reviews/decide/' . self::PROJECT . '/' . $last->id, [
                'decision' => $decision, 'comment' => 'Review again',
            ]);
            $this->post($url, $data + ['reissue' => $last->id]);
        }
        $this->assertSame(4, $table->find()->count());
        $this->assertSame('data', $this->contents[$copy]);
        $this->httpErrors = [$copy];
        $this->verify();
        $report = $this->fetchTable('Spaces')->get(self::PROJECT)->integrity_report;
        $this->assertSame(3, $report['checked']);
        $this->assertContains(['unreadable', $first->storage_path], $report['issues']);
    }

    public function testOlderPublicationAndIndependentReview(): void
    {
        $this->link();
        $spaces = $this->fetchTable('Spaces');
        $layout = $spaces->get(self::PROJECT)->stages;
        $this->post('/projects/setup/' . self::PROJECT, [
            'version' => hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR)),
            'stages' => ['PZI', 'DGD'], 'independent_review' => '1',
            'disciplines' => ['PZI' => ['ARC'], 'DGD' => ['ARC']],
        ]);
        $this->assertTrue($spaces->get(self::PROJECT)->independent_review);
        $url = '/revisions/submit-working/' . self::PROJECT . '/PZI';
        $data = ['path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'construction'];
        $this->post($url, $data);
        $table = $this->fetchTable('Revisions');
        $first = $table->find()->firstOrFail();
        $key = self::PROJECT . '/' . $first->id;
        $release = '/revisions/release/' . $key;
        $this->post($release . '/shared');
        $this->assertResponseCode(403);
        $this->post('/reviews/decide/' . $key, ['decision' => 'published', 'construction' => '1']);
        $this->assertResponseCode(403);
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'manager', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->post($release . '/shared');
        $this->assertNotNull($table->get($first->id)->shared_at);
        $this->login(USER_ADMIN);
        $this->post($release . '/published', ['construction' => '1']);
        $this->assertResponseCode(403);
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'next';
        $this->post($url, $data);
        $second = $table->find()->where(['number' => 2])->firstOrFail();
        $this->login(USER_COMMON);
        $secondKey = self::PROJECT . '/' . $second->id;
        $this->post('/reviews/decide/' . $secondKey, ['decision' => 'published', 'construction' => '1']);
        $this->post('/revisions/withdraw/' . $secondKey . '/published', [
            'review_version' => '1', 'comment' => 'Incorrect',
        ]);
        $this->get('/reviews/review/' . $key);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $box = $page->querySelector('input[type=checkbox][name=confirm_older]');
        $this->assertSame('2', $box->getAttribute('value'));
        $this->assertFalse($box->hasAttribute('checked'));
        $this->post($release . '/published', ['construction' => '1']);
        $this->assertNull($table->get($first->id)->published_at);
        $this->post($release . '/published', ['confirm_older' => '2']);
        $this->assertNull($table->get($first->id)->published_at);
        $this->post($release . '/published', ['construction' => '1', 'confirm_older' => '2']);
        $this->assertNotNull($table->get($first->id)->published_at);
    }
}
