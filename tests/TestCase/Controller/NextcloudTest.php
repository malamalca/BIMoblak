<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Command\RelocateCommand;
use App\Lib\Storage\StorageProvider;
use App\Lib\StorageException;
use App\Lib\SyncPlan;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;

/** The main project operations on a simulated Nextcloud. No test connects to a server. */
class NextcloudTest extends CdeTestCase
{
    protected string $provider = 'nextcloud';

    public function testSubmissionReleaseWithdrawalAndIntegrity(): void
    {
        $this->link();
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $copy = '/Projects/Building/' . $revision->storage_path;
        $this->assertSame('data', $this->contents[$copy]);
        $this->assertSame([], preg_grep('~/_STAGING/.~', array_keys($this->tree + $this->contents)));
        $key = self::PROJECT . '/' . $revision->id;
        $shared = '/Projects/Building/03_PZI/02_SHARED/ARC/Plan.pdf';
        $this->post('/revisions/release/' . $key . '/shared');
        $this->assertSame('data', $this->contents[$shared]);
        $this->verify();
        $report = $this->fetchTable('Spaces')->get(self::PROJECT)->integrity_report;
        $this->assertSame([2, 0], [$report['checked'], $report['count']]);
        $this->post('/revisions/withdraw/' . $key . '/shared', ['review_version' => '1', 'comment' => 'Wrong plan']);
        $this->assertArrayNotHasKey($shared, $this->contents);
        $withdrawn = '/Projects/Building/_CDE_STORAGE/_WITHDRAWN/' . $revision->id . '/shared/Plan.pdf';
        $this->assertSame('data', $this->contents[$withdrawn]);
        $this->assertSame('data', $this->contents[$copy]);
    }

    public function testUploadTrashAndRestore(): void
    {
        $this->link();
        $name = 'Načrt 100% #2.pdf';
        foreach (['data', 'edit'] as $content) {
            $stream = new Stream('php://temp', 'w+b');
            $stream->write($content);
            $stream->rewind();
            $file = new UploadedFile($stream, 4, UPLOAD_ERR_OK, $name);
            $this->_request = [];
            $this->configRequest(['files' => ['file' => $file]]);
            $this->post('/files/upload/' . self::PROJECT . '/PZI', ['folder' => 'ARC', 'file' => $file]);
            $this->assertRedirect();
            // The second upload must not replace the first one.
            $this->assertSame('data', $this->contents[self::ROOT . '/ARC/' . $name]);
        }
        $this->_request = [];
        $url = '/files/recycle/' . self::PROJECT . '/PZI/';
        $data = ['path' => 'ARC/' . $name, 'size' => 4, 'mtime' => 500];
        $this->post($url . 'trash', $data);
        $this->assertArrayNotHasKey($name, $this->tree[self::ROOT . '/ARC']);
        $this->assertSame('data', $this->contents[self::TRASH . '/ARC/' . $name]);
        $this->post($url . 'restore', $data);
        $this->assertSame('data', $this->contents[self::ROOT . '/ARC/' . $name]);
    }

    public function testScanRegistersStableExports(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['A101.pdf' => 4];
        $this->assertSame(0, $this->scan(1000));
        $this->assertSame(1, $this->scan(1060));
        $this->assertSame(1, $this->fetchTable('Documents')->find()->where(['path' => 'ARC/05_EXPORT/A101.pdf'])->count());
    }

    public function testSmbPermissionsAreNotOffered(): void
    {
        $this->link();
        $page = '/projects/permissions/' . self::PROJECT;
        foreach ([self::URL . 'index/', '/projects/view/', '/projects/storage/'] as $url) {
            $this->get($url . self::PROJECT);
            $this->assertResponseOk();
            $this->assertResponseNotContains($page);
            $this->assertResponseNotContains(__('Protected folder permissions'));
        }
        $this->get($page);
        $this->assertRedirect(['controller' => 'Documents', 'action' => 'index', self::PROJECT]);
        $this->assertFlashMessage(__('SMB permission sync works only with Synology.'));
        $this->denied('get_cde_permissions', []);
        // The agent on a former NAS must keep its state instead of receiving a plan for another server.
        $this->expectException(StorageException::class);
        (new SyncPlan())->company(COMPANY_FIRST);
    }

    public function testRelocationFromSynologyKeepsRevisions(): void
    {
        $this->link();
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
        ]);
        $spaces = $this->fetchTable('Spaces');
        $key = $spaces->get(self::PROJECT)->location_key;
        $url = Configure::read('Cde.url');
        Configure::write('Cde.provider', 'synology');
        Configure::write('Cde.url', 'https://old-nas.example.test:5001');
        $old = StorageProvider::server() . '/Projects/Building';
        Configure::write('Cde.url', $url);
        $spaces->updateAll(['location_key' => hash('sha256', mb_strtolower($old))], ['project_id' => self::PROJECT]);
        Configure::write('Cde.provider', $this->provider);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI');
        $this->assertResponseContains(__('Check the project folder configuration.'));
        $args = new Arguments([self::PROJECT, $old], ['apply' => true], ['project', 'previous']);
        $this->assertSame(0, (new RelocateCommand())->execute($args, $this->createStub(ConsoleIo::class)));
        $this->assertSame($key, $spaces->get(self::PROJECT)->location_key);
        $this->assertSame(1, $this->fetchTable('Revisions')->find()->count());
    }
}
