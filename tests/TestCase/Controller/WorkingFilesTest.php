<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Command\ScanCommand;
use App\Lib\Storage\FileTransfer;
use App\Lib\Storage\StorageInterface;
use App\Lib\Storage\StorageProvider;
use App\Lib\Storage\SynologyStorage;
use App\Lib\StorageException;
use Cake\Cache\Cache;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\I18n\I18n;
use Dom\HTMLDocument;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Browsing, previewing, uploading and recycling working files. */
class WorkingFilesTest extends CdeTestCase
{
    /**
     * Exercise both delivery modes with an isolated cache and the real first-page renderer.
     */
    public function testPdfThumbnailCache(): void
    {
        $this->link();
        $source = self::ROOT . '/ARC/Plan.pdf';
        $bytes = $this->contents[$source] = file_get_contents(dirname(__DIR__, 2) . '/plan.pdf');
        $size = $this->tree[self::ROOT . '/ARC']['Plan.pdf'] = strlen($bytes);
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => $size, 'mtime' => 500, 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $snapshot = '/files/snapshot/' . self::PROJECT . '/' . $revision->id;
        $working = '/files/download/' . self::PROJECT . '/PZI?path=ARC%2FPlan.pdf';
        $this->get('/previews/preview/' . self::PROJECT . '/PZI?path=ARC%2FPlan.pdf');
        $this->assertResponseOk();
        $this->assertResponseContains('data-compare');
        $this->assertResponseContains($snapshot);
        $request = ['headers' => ['X-CDE-Preview' => 'thumbnail']];
        $config = Cache::getConfig('cde_thumbnails');
        Cache::drop('cde_thumbnails');
        Cache::setConfig('cde_thumbnails', [
            'className' => 'File', 'path' => CACHE . 'tests' . DS, 'prefix' => 'thumb_' . bin2hex(random_bytes(8)),
        ]);
        try {
            foreach ([$working, $snapshot] as $url) {
                $before = $this->downloads;
                $this->configRequest($request);
                $this->get($url);
                $this->assertResponseOk();
                $this->assertContentType('image/png');
                $this->assertHeader('Cache-Control', 'private, no-store');
                $png = (string)$this->_response->getBody();
                $this->assertSame(480, getimagesizefromstring($png)[1]);
                $this->configRequest($request);
                $this->get($url);
                $this->assertResponseEquals($png);
                $this->assertSame($before + 1, $this->downloads);
                $this->configRequest(['headers' => ['X-CDE-Preview' => 'pdf']]);
                $this->get($url);
                $this->assertResponseEquals($bytes);
            }

            $logs = $this->fetchTable('ActivityLogs');
            $this->assertSame(4, $logs->find()->where(['action' => 'thumbnail'])->count());
            $this->assertSame(2, $logs->find()->where(['action' => 'preview'])->count());

            // Stale query parameters cannot force a hit. Failed renders fall back to PDF.js.
            $this->mtime++;
            $this->contents[$source] = str_repeat('x', $size);
            $this->configRequest($request);
            $this->get($working . '&size=' . $size . '&mtime=500');
            $this->assertResponseEquals($this->contents[$source]);
            $this->contents[$source] = $bytes;
            $this->configRequest($request);
            $this->get($working);
            $this->assertContentType('image/png');

            $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
                'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
            ]);
            $this->login(USER_COMMON);
            foreach ([$working, $snapshot] as $url) {
                $this->configRequest($request);
                $this->get($url);
                $this->assertResponseCode(403);
            }
        } finally {
            Cache::clear('cde_thumbnails');
            Cache::drop('cde_thumbnails');
            Cache::setConfig('cde_thumbnails', $config);
        }
    }

    public function testWipOpensOnlyAccessibleTopLevelFolder(): void
    {
        $this->link();
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=documents';
        $this->get($index);
        $this->assertResponseContains('title="STR"');
        $this->assertResponseNotContains('title="ARC/Plan.pdf"');
        $this->tree[self::ROOT] = ['ARC' => null, 'Readme.pdf' => 4, '#recycle' => null];
        $this->get($index);
        $this->assertResponseOk();
        $this->assertResponseContains('title="ARC/Plan.pdf"');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('form#upload input[name=folder][value=ARC]'));
        $this->get($index . '&folder=ARC/Models');
        $this->assertResponseContains('title="ARC/Models/House.ifc"');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $home = $page->querySelector('.folder-path a[href*="tab=documents"]')->getAttribute('href');
        $this->get($home);
        $this->assertResponseContains('title="ARC/Plan.pdf"');
        $this->assertResponseNotContains('title="Readme.pdf"');
        $this->assertResponseNotContains('title="ARC/Models/House.ifc"');
        $this->get($index . '&all=1');
        $this->assertResponseContains('title="Readme.pdf"');
        $this->assertResponseContains('title="ARC/Models/House.ifc"');
        $this->tree[self::ROOT]['STR'] = null;
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->listed = [];
        $this->get($index);
        $this->assertResponseContains('title="ARC/Plan.pdf"');
        $this->assertNotContains(self::ROOT, $this->listed);
        $this->assertResponseNotContains('Readme.pdf');
        $this->get($index . '&folder=STR');
        $this->assertResponseCode(403);
    }

    public function testRasterAndModelThumbnailCache(): void
    {
        $this->link();
        $config = Cache::getConfig('cde_thumbnails');
        Cache::drop('cde_thumbnails');
        Cache::setConfig('cde_thumbnails', [
            'className' => 'File', 'path' => CACHE . 'tests' . DS, 'prefix' => 'thumb_' . bin2hex(random_bytes(8)),
        ]);
        try {
            $thumb = ['headers' => ['X-CDE-Preview' => 'thumbnail']];
            $base = '/files/download/' . self::PROJECT . '/PZI?path=';
            $image = imagecreatetruecolor(960, 640);
            foreach (['png', 'jpg'] as $extension) {
                ob_start();
                $extension === 'jpg' ? imagejpeg($image) : imagepng($image);
                $bytes = ob_get_clean();
                $name = 'Photo.' . $extension;
                $url = $base . 'ARC%2F' . $name;
                $this->tree[self::ROOT . '/ARC'][$name] = strlen($bytes);
                $this->contents[self::ROOT . '/ARC/' . $name] = $bytes;
                $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', ['path' => 'ARC/' . $name]);
                $doc = $this->fetchTable('Documents')->find()->where(['path' => 'ARC/' . $name])->firstOrFail();
                $this->get(self::URL . 'document/' . self::PROJECT . '/' . $doc->id);
                $this->assertResponseContains('data-media=');
                $this->get('/previews/preview/' . self::PROJECT . '/PZI?path=ARC%2F' . $name);
                $this->assertResponseContains('class="image-reader"');
                $this->assertResponseNotContains(__('Preview is not available for this file type.'));
                $before = $this->downloads;
                $this->configRequest($thumb);
                $this->get($url);
                $this->assertContentType('image/png');
                $png = (string)$this->_response->getBody();
                $this->assertSame([480, 320], array_slice(getimagesizefromstring($png), 0, 2));
                $this->configRequest($thumb);
                $this->get($url);
                $this->assertResponseEquals($png);
                $this->assertSame($before + 1, $this->downloads);
                $this->get($url);
                $this->assertResponseEquals($bytes);
            }

            $path = 'ARC%2FModels%2FHouse.ifc';
            $this->get('/previews/preview/' . self::PROJECT . '/PZI?path=' . $path);
            $this->assertResponseContains('data-capture=');
            $this->assertResponseContains('/capture/' . self::PROJECT);
            $before = $this->downloads;
            $log = $this->fetchTable('ActivityLogs');
            $events = $log->find()->count();
            $this->configRequest($thumb);
            $this->get($base . $path);
            $this->assertResponseCode(204);
            $this->assertSame($events, $log->find()->count());
            $this->assertSame($before, $this->downloads);
            $viewer = ['headers' => ['X-CDE-Preview' => 'ifc', 'X-CDE-Capture' => '1']];
            $this->configRequest($viewer);
            $this->get($base . $path);
            $this->assertResponseEquals('data');
            $ticket = $this->_response->getHeaderLine('X-CDE-Capture');
            $this->assertSame(48, strlen($ticket));
            $capture = '/previews/capture/' . self::PROJECT;
            foreach (['invalid', $png, $png] as $i => $contents) {
                $stream = new Stream('php://temp', 'w+b');
                $stream->write($contents);
                $stream->rewind();
                $file = new UploadedFile($stream, strlen($contents), UPLOAD_ERR_OK, 'thumbnail.png', 'image/png');
                $this->replaceRequest(['files' => ['image' => $file]]);
                $this->post($capture, compact('ticket') + ['image' => $file]);
                $this->assertResponseCode([400, 204, 403][$i]);
            }
            $this->replaceRequest([]);
            $this->configRequest($thumb);
            $this->get($base . $path);
            $this->assertContentType('image/png');
            $this->assertSame($before + 1, $this->downloads);
            $this->configRequest($viewer);
            $this->get($base . $path);
            $this->assertSame('', $this->_response->getHeaderLine('X-CDE-Capture'));
            $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
                'path' => 'ARC/Models/House.ifc', 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
            ]);
            $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
            $snapshot = '/files/snapshot/' . self::PROJECT . '/' . $revision->id;
            $this->get(self::URL . 'document/' . self::PROJECT . '/' . $revision->document_id);
            $this->assertResponseContains('data-media="' . $snapshot);
            $before = $this->downloads;
            $this->configRequest($thumb);
            $this->get($snapshot);
            $this->assertContentType('image/png');
            $this->assertSame($before, $this->downloads);
            $this->assertSame([480, 320], array_slice(getimagesizefromstring((string)$this->_response->getBody()), 0, 2));
            $this->mtime++;
            $this->configRequest($thumb);
            $this->get($base . $path . '&size=4&mtime=500');
            $this->assertResponseCode(204);
            $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
                'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
            ]);
            $this->login(USER_COMMON);
            $events = $log->find()->count();
            $this->configRequest($thumb);
            $this->get($snapshot);
            $this->assertResponseCode(204);
            $this->assertSame($events, $log->find()->count());
        } finally {
            Cache::clear('cde_thumbnails');
            Cache::drop('cde_thumbnails');
            Cache::setConfig('cde_thumbnails', $config);
        }
    }

    public function testWorkingFoldersBeforeFiles(): void
    {
        $this->link();
        $this->tree[self::ROOT . '/ARC'] = ['A10.pdf' => 4, 'Plans10' => null, 'a2.pdf' => 4, 'plans2' => null];
        $base = self::URL . 'index/' . self::PROJECT . '?stage=PZI&folder=ARC';
        $expected = ['ARC/plans2', 'ARC/Plans10', 'ARC/a2.pdf', 'ARC/A10.pdf'];
        $page = $this->workingPage($base, $expected);
        $this->assertNotNull($page->querySelector('th:first-child[aria-sort="ascending"]'));
        $this->workingPage($page->querySelector('table.working th a')->getAttribute('href'), [
            'ARC/Plans10', 'ARC/plans2', 'ARC/A10.pdf', 'ARC/a2.pdf',
        ]);
        $this->workingPage($base . '&sort[]=size&direction=desc', $expected);
    }

    public function testWorkingDateAndSizeSortLinks(): void
    {
        $this->link();
        $this->tree[self::ROOT . '/ARC'] = ['Plans' => null, 'A.pdf' => 10, 'B.pdf' => 2, 'C.pdf' => 100];
        $this->modified[self::ROOT . '/ARC/B.pdf'] = 900;
        $this->modified[self::ROOT . '/ARC/C.pdf'] = 100;
        $page = $this->workingPage(self::URL . 'index/' . self::PROJECT . '?stage=PZI&folder=ARC', [
            'ARC/Plans', 'ARC/A.pdf', 'ARC/B.pdf', 'ARC/C.pdf',
        ]);
        $cases = [
            [2, 'descending', 'B', 'A', 'C'],
            [2, 'ascending', 'C', 'A', 'B'],
            [3, 'descending', 'C', 'A', 'B'],
            [3, 'ascending', 'B', 'A', 'C'],
        ];
        foreach ($cases as [$column, $direction, $first, $second, $last]) {
            $header = "table.working th:nth-child($column)";
            $url = $page->querySelector("$header a")->getAttribute('href');
            $page = $this->workingPage($url, ['ARC/Plans', "ARC/$first.pdf", "ARC/$second.pdf", "ARC/$last.pdf"]);
            $this->assertSame($direction, $page->querySelector($header)->getAttribute('aria-sort'));
            $this->assertCount(1, $page->querySelectorAll('table.working th[aria-sort]'));
        }
        $this->assertNotNull($page->querySelector('a[title="ARC/Plans"][href*="sort=size"]'));
        $this->assertNotNull($page->querySelector('#file-search input[name="direction"][value="asc"]'));
    }

    public function testModelFileIcons(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/Models']['Site.IFCZIP'] = 4;
        $this->scan(1000);
        $this->scan(1060);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=documents&all=1');
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('symbol#cube path[d]'));
        foreach (['House.ifc', 'Site.IFCZIP'] as $name) {
            $selector = 'a.file[title="ARC/Models/' . $name . '"] svg use[href="#cube"]';
            $this->assertNotNull($page->querySelector($selector), $name);
        }
    }

    public function testWorkingSortWithSearchAndPreview(): void
    {
        $this->link();
        $base = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=documents&all=1&q=ifc';
        $paths = ['STR/Frame.ifc', 'ARC/Models/House.ifc'];
        $page = $this->workingPage($base, $paths);
        $page = $this->workingPage($page->querySelector('table.working th:nth-child(3) a')->getAttribute('href'), $paths);
        $this->get($page->querySelector('a[title="STR/Frame.ifc"]')->getAttribute('href'));
        $this->assertResponseOk();
        $preview = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $back = $preview->querySelector('.preview-footer a[href*="all=1"]')->getAttribute('href');
        $this->assertStringContainsString('q=ifc', $back);
        $this->assertStringContainsString('sort=size', $back);
        $this->assertStringContainsString('direction=desc', $back);
        $this->workingPage($back, $paths);
    }

    /**
     * Preview links must never skip file or stage authorization, even on a direct GET.
     */
    public function testWorkingFileViewer(): void
    {
        $this->link();
        $base = '/previews/preview/' . self::PROJECT . '/PZI?path=';
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&folder=ARC');
        $this->assertResponseContains('/preview/');
        $this->assertResponseContains('id="file-actions"');
        $this->assertResponseNotContains(__('View PDF'));
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(4, $page->querySelectorAll('table.working th'));
        $this->assertCount(4, $page->querySelectorAll('nav.views a'));
        $this->assertNull($page->querySelector('table.working button'));
        $this->assertNotNull($page->querySelector('#file-search[hidden] + button[aria-controls="file-search"]'));
        $this->assertResponseContains('/recycle/' . self::PROJECT . '/PZI/trash');
        $this->assertResponseContains('/register/' . self::PROJECT . '/PZI');
        $this->assertStringContainsString('/preview/', $page->querySelector('a[title="ARC/Plan.pdf"]')->getAttribute('href'));
        $this->assertStringContainsString('/index/', $page->querySelector('a[title="ARC/Models"]')->getAttribute('href'));
        $this->get($base . 'ARC%2FPlan.pdf&size=4&mtime=500');
        $this->assertResponseOk();
        $this->assertResponseContains('data-pdf="');
        $this->assertResponseContains('pdf.worker.min.mjs');
        $this->assertResponseContains('size=4&amp;mtime=500');
        $this->assertResponseContains('/submit-working/' . self::PROJECT . '/PZI');
        $this->assertResponseContains('/download/' . self::PROJECT . '/PZI');
        $this->assertResponseNotContains('nas.example.test');
        $this->assertResponseNotContains('← WIP');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('.file-preview > h1 + .pdf-reader ~ .preview-footer'));
        $this->assertNotNull($page->querySelector('.pdf-tools button[data-fit]'));
        $this->assertNotNull($page->querySelector('.pdf-tools button[data-fit-page]'));
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=models&q=House');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $link = $page->querySelector('a[title="ARC/Models/House.ifc"]')->getAttribute('href');
        $this->assertStringContainsString('/preview/', $link);
        $this->get($link);
        $this->assertResponseOk();
        $this->assertResponseNotContains('data-pdf=');
        $this->assertResponseNotContains('pdf.worker.min.mjs');
        $this->assertResponseContains('tab=models');
        $this->assertResponseContains('q=House');
        $this->assertResponseContains(__('Download file'));
        $this->assertResponseContains('size=4&amp;mtime=500');
        $this->assertResponseContains('/download/' . self::PROJECT . '/PZI');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $footer = $page->querySelector('.file-preview > h1 + .ifc-reader ~ .preview-footer');
        $panel = $page->querySelector('.ifc-workspace > .ifc-view + .ifc-tools');
        $this->assertNotNull($panel->querySelector('.ifc-navigation > button[data-orbit][aria-pressed="true"]'));
        $this->assertNotNull($panel->querySelector('button[data-fit]:last-child'));
        $this->assertNotNull($panel->querySelector('button[data-walk][aria-pressed="false"][aria-keyshortcuts="R"]'));
        $this->assertNull($panel->querySelector('[data-ground]'));
        $this->assertNotNull($panel->querySelector('[data-edges][checked]'));
        $this->assertNull($panel->querySelector('[data-vivid]'));
        $this->assertNotNull($panel->querySelector('button[data-measure="distance"]'));
        $this->assertNotNull($panel->querySelector('button[data-measure="area"]'));
        foreach (['undo' => 'Undo', 'finish' => 'Finish', 'clear-measures' => 'Clear'] as $action => $label) {
            $button = $panel->querySelector(".measure-actions button[data-$action]");
            $this->assertNotNull($button->querySelector('svg[aria-hidden="true"] path'));
            $this->assertSame('', trim($button->textContent));
            $this->assertSame(__($label), $button->getAttribute('aria-label'));
            $this->assertSame(__($label), $button->getAttribute('title'));
        }
        $this->assertNull($panel->querySelector('[data-snap]'));
        $this->assertNotNull($panel->querySelector('[data-result]'));
        $this->assertNotNull($panel->querySelector('[data-transparent]:not([checked])'));
        $this->assertCount(4, $panel->querySelectorAll('input[name="ifc-axis"]'));
        $this->assertNotNull($panel->querySelector('[data-cut][disabled]'));
        $this->assertCount(6, $page->querySelectorAll('.walk-pad[hidden] [data-move]'));
        $this->assertStringContainsString(__('Working copy. This file may change.'), $footer->textContent);
        $this->assertSame(__('Download file'), $footer->querySelector('a')->textContent);
        $heading = $page->querySelector('.file-preview > h1');
        $this->assertSame(
            __('WIP preview') . ' ARC / Models / House.ifc',
            preg_replace('/\s+/', ' ', trim($heading->textContent)),
        );
        $folders = $heading->querySelectorAll('a');
        $this->assertCount(2, $folders);
        foreach (['ARC', 'ARC/Models'] as $index => $folder) {
            $href = $folders[$index]->getAttribute('href');
            parse_str(parse_url($href, PHP_URL_QUERY), $query);
            $this->assertSame(['stage' => 'PZI', 'tab' => 'documents', 'folder' => $folder], $query);
            $this->get($href);
            $this->assertResponseOk();
            $this->assertResponseContains('title="ARC/Models' . ($index ? '/House.ifc' : '') . '"');
        }
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get($base . 'ARC%2FPlan.pdf');
        $this->assertResponseCode(403);
        $this->get($link);
        $this->assertResponseCode(403);
    }

    public function testIfcLayerIdentityUsesLiveContents(): void
    {
        $this->link();
        $path = 'ARC/Models/House.ifc';
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => $path, 'size' => '4', 'mtime' => '500', 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->post('/revisions/release/' . self::PROJECT . '/' . $revision->id . '/shared');
        $url = '/' . self::PROJECT . '/PZI?path=' . rawurlencode($path) . '&size=4&mtime=500';
        $this->get('/previews/preview' . $url);
        $this->assertResponseOk();
        $this->assertResponseContains('data-checksum="' . $revision->checksum . '"');
        $this->assertResponseContains('R01 · ' . __('Shared'));
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $primary = $page->querySelector('.ifc-info input[checked]');
        $this->assertSame($path . ' · ' . __('Working copy'), $primary->getAttribute('data-name'));
        $this->assertSame(
            __('Content matches revision {0} ({1}).', 'R01', __('Shared')),
            $page->querySelector('.ifc-info input[data-checksum] + .ifc-match[hidden]')->textContent,
        );
        $this->assertSame('Delovna kopija', I18n::getTranslator(locale: 'sl_SI')->translate('Working copy'));
        $this->get('/reviews/review/' . self::PROJECT . '/' . $revision->id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('data-checksum=');

        // The NAS can report the same size and timestamp after replacing a file.
        foreach (['data', 'edit'] as $content) {
            $this->contents[self::ROOT . '/' . $path] = $content;
            $before = $this->downloads;
            $this->configRequest(['headers' => ['X-CDE-Preview' => 'ifc']]);
            $this->get('/files/download' . $url);
            $this->assertResponseEquals($content);
            $this->assertHeader('X-CDE-Checksum', hash('sha256', $content));
            $this->assertSame($before + 1, $this->downloads);
        }
    }

    /**
     * @return void
     */
    public function testTrashRestorationAndPermissions(): void
    {
        $this->link();
        $base = '/files/recycle/' . self::PROJECT . '/PZI/';
        $list = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=trash';
        $data = ['path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500'];
        $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', ['path' => $data['path']]);
        $doc = $this->fetchTable('Documents')->find()->firstOrFail();
        $this->get($base . 'trash');
        $this->assertResponseCode(405);
        $this->post($base . 'trash', ['mtime' => '400'] + $data);
        $this->assertArrayHasKey('Plan.pdf', $this->tree[self::ROOT . '/ARC']);
        $this->post($base . 'trash', ['path' => 'ARC/Models'] + $data);
        $this->assertArrayHasKey('Models', $this->tree[self::ROOT . '/ARC']);
        $this->post($base . 'trash', $data);
        $this->assertRedirect();
        $this->assertArrayNotHasKey('Plan.pdf', $this->tree[self::ROOT . '/ARC']);
        $this->assertSame(4, $this->tree[self::TRASH . '/ARC']['Plan.pdf']);
        $this->get($list);
        $this->assertResponseOk();
        $this->assertResponseContains('Plan.pdf');
        $this->assertResponseContains($base . 'restore');
        $this->assertResponseNotContains('aria-controls="upload"');
        $this->assertResponseNotContains($base . 'trash');
        $this->assertResponseNotContains('/register/');
        $this->get('/previews/preview/' . self::PROJECT . '/PZI?path=ARC%2FPlan.pdf&from=trash');
        $this->assertResponseContains('trash=1');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertStringContainsString('tab=trash', $page->querySelector('h1 a')->getAttribute('href'));
        $this->tree[self::ROOT . '/ARC']['Plan.pdf'] = 7;
        $this->post($base . 'restore', ['from' => 'trash'] + $data);
        $this->assertSame(7, $this->tree[self::ROOT . '/ARC']['Plan.pdf']);
        $this->assertSame(4, $this->tree[self::TRASH . '/ARC']['Plan.pdf']);
        unset($this->tree[self::ROOT . '/ARC']['Plan.pdf']);
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get($list);
        $this->assertResponseNotContains('Plan.pdf');
        foreach (['trash', 'restore'] as $action) {
            $this->post($base . $action, $data);
            $this->assertResponseCode(403);
        }
        $this->login(USER_ADMIN);
        $this->post($base . 'restore', ['from' => 'trash'] + $data);
        $this->assertRedirect();
        $this->assertSame(4, $this->tree[self::ROOT . '/ARC']['Plan.pdf']);
        $this->assertArrayNotHasKey('Plan.pdf', $this->tree[self::TRASH . '/ARC']);
        $this->assertSame($data['path'], $this->fetchTable('Documents')->get($doc->id)->path);
        $events = $this->fetchTable('ActivityLogs')->find()->where(['document_id' => $doc->id])->orderByAsc('id');
        $this->assertSame(['registered', 'trashed', 'restored'], $events->all()->extract('action')->toList());
    }

    /**
     * @return void
     */
    public function testUploadCardAndDestination(): void
    {
        $this->link();
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI';
        $this->get($index);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('button[aria-controls="upload"][aria-expanded="false"]'));
        $this->assertNotNull($page->querySelector('#upload.upload-notice[hidden]'));
        $this->assertNull($page->querySelector('form#upload'));
        $this->assertResponseContains(__('You cannot upload directly to WIP. Open a subfolder first.'));
        $this->post('/files/upload/' . self::PROJECT . '/PZI', ['folder' => '']);
        $this->assertResponseCode(403);
        $this->get($index . '&all=1');
        $this->assertResponseNotContains('class="dropzone"');
        $this->assertResponseContains('class="message upload-notice"');
        $this->get($index . '&folder=ARC/Models');
        $this->assertResponseContains('WIP / ARC / Models');
        $this->assertResponseContains('value="ARC/Models"');
        $this->get($index . '&folder=ARC');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('form#upload[hidden] .dropzone[data-accept=".pdf"]'));
        $this->assertNull($page->querySelector('input[type="file"]'));
        $this->assertNull($page->querySelector('#upload select'));
        $this->assertNotNull($page->querySelector('#upload input[type=hidden][name=folder][value=ARC]'));
        $stream = new Stream('php://temp', 'w+b');
        $stream->write('data');
        $stream->rewind();
        $file = new UploadedFile($stream, 4, UPLOAD_ERR_OK, 'New.pdf');
        $this->configRequest(['files' => ['file' => $file]]);
        $this->post('/files/upload/' . self::PROJECT . '/PZI', ['folder' => 'ARC', 'file' => $file]);
        $this->assertRedirect(['controller' => 'Files', 'action' => 'index', self::PROJECT, '?' => ['stage' => 'PZI', 'folder' => 'ARC']]);
        $this->assertSame('data', $this->contents[self::ROOT . '/ARC/New.pdf']);
    }

    /**
     * @return void
     */
    public function testFileStationRenewsOnlyRejectedRequest(): void
    {
        $calls = [];
        $logins = 0;
        $http = new MockHttpClient(function ($method, $url, $options) use (&$calls, &$logins) {
            $this->assertStringNotContainsString('?', $url);
            $body = $options['body'];
            if (is_callable($body)) {
                $this->assertSame(['Cookie: id=s' . $logins], $options['normalized_headers']['cookie']);
                $parts = '';
                while (($chunk = $body(8192)) !== '') {
                    $parts .= $chunk;
                }
                $this->assertStringContainsString('test content', $parts);
                $action = 'upload';
            } else {
                parse_str($body, $params);
                $action = $params['method'];
                if ($action === 'login') {
                    $this->assertArrayNotHasKey('_sid', $params);
                    $logins++;
                } else {
                    $this->assertSame('s' . $logins, $params['_sid']);
                }
            }
            $calls[] = $action;
            if (in_array($action, ['upload', 'download', 'list'], true) && array_count_values($calls)[$action] === 1) {
                return new MockResponse('{"success":false,"error":{"code":119}}');
            }
            if ($action === 'download') {
                return new MockResponse('data', ['response_headers' => ['Content-Disposition: attachment']]);
            }
            $data = match ($action) {
                'login' => ['sid' => 's' . $logins],
                'list' => ['total' => 0, 'offset' => 0, 'files' => []],
                default => [],
            };

            return new MockResponse(json_encode(['success' => true, 'data' => $data], JSON_THROW_ON_ERROR));
        });
        (new SynologyStorage($this->storage(), $http))->run(function (StorageInterface $fs): void {
            $this->assertSame([], iterator_to_array($fs->listing('/Folder')));
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, 'test content');
            rewind($stream);
            $fs->uploadStream('/Folder', 'Test.pdf', $stream);
            fclose($stream);
            $download = $fs->download('/Folder/File.pdf', 4, null);
            $this->assertSame('data', stream_get_contents($download));
            fclose($download);
        });
        $this->assertSame([
            'login', 'list', 'login', 'list', 'upload', 'login', 'upload', 'download', 'login', 'download', 'logout',
        ], $calls);
    }

    public function testFileStationLimitsSessionRetry(): void
    {
        $login = '{"success":true,"data":{"sid":"session"}}';
        $missing = '{"success":false,"error":{"code":119}}';
        $http = new MockHttpClient([
            new MockResponse($login), new MockResponse($missing),
            new MockResponse($login), new MockResponse($missing), new MockResponse('{"success":true}'),
        ]);
        $this->expectException(StorageException::class);
        $this->expectExceptionCode(119);
        (new SynologyStorage($this->storage(), $http))->run(fn($fs) => $fs->metadata('/Folder/Test.pdf'));
    }

    public function testMultipartUpload(): void
    {
        $stream = new Stream('php://temp', 'w+b');
        $stream->write('data');
        $stream->rewind();
        $file = new UploadedFile($stream, 4, UPLOAD_ERR_OK, 'Plan.pdf');
        StorageProvider::run(COMPANY_FIRST, fn($fs) => FileTransfer::upload($fs, self::ROOT . '/ARC', $file));
        $this->assertStringContainsString('filename="Plan.pdf"', $this->multipart);
        $this->assertStringNotContainsString('session-id', $this->multipart);
        $this->assertStringNotContainsString('name="_sid"', $this->multipart);
        $this->assertStringContainsString(self::ROOT . '/ARC', $this->multipart);
        $this->assertStringNotContainsString('name="overwrite"', $this->multipart);
        foreach ([414, 1805] as $code) {
            $this->existsCode = $code;
            $stream = new Stream('php://temp', 'w+b');
            $stream->write('edit');
            $stream->rewind();
            $file = new UploadedFile($stream, 4, UPLOAD_ERR_OK, 'Plan.pdf');
            try {
                StorageProvider::run(COMPANY_FIRST, fn($fs) => FileTransfer::upload($fs, self::ROOT . '/ARC', $file));
                $this->fail('An existing file must not be overwritten.');
            } catch (StorageException $e) {
                $this->assertSame(414, $e->getCode());
                $this->assertSame(__('A file already exists at the destination.'), $e->getMessage());
            }
            $this->assertSame('data', $this->contents[self::ROOT . '/ARC/Plan.pdf']);
        }
    }

    public function testInactiveProjectAndRepeatedTrash(): void
    {
        $this->link();
        $url = '/files/recycle/' . self::PROJECT . '/PZI/';
        $data = ['path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500];
        $this->post($url . 'trash', $data);
        $this->tree[self::ROOT . '/ARC']['Plan.pdf'] = 5;
        $this->post($url . 'trash', ['size' => 5] + $data);
        $folder = array_key_last($this->tree[self::TRASH . '/ARC']);
        $this->assertStringStartsWith('_CDE_TRASH_', $folder);
        $this->post($url . 'restore', ['path' => 'ARC/' . $folder . '/Plan.pdf', 'size' => 5] + $data);
        $this->assertSame(5, $this->tree[self::ROOT . '/ARC']['Plan.pdf']);
        $this->assertSame(4, $this->tree[self::TRASH . '/ARC']['Plan.pdf']);
        $this->fetchTable('Projects')->updateAll(['active' => false], ['id' => self::PROJECT]);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI');
        $this->assertResponseOk();
        $this->assertResponseNotContains($url . 'trash');
        $this->post($url . 'trash', $data);
        $this->assertResponseCode(403);
        $this->post('/projects/scan/' . self::PROJECT);
        $this->assertResponseCode(403);
        $args = new Arguments([self::PROJECT], [], ['project']);
        $io = $this->createMock(ConsoleIo::class);
        $io->expects($this->never())->method('out');
        (new ScanCommand())->execute($args, $io);
    }

    public function testFolderPathMarksTheOpenFolder(): void
    {
        $this->link();
        $url = '/files/index/' . self::PROJECT . '?tab=documents&stage=PZI';
        foreach (['' => ['WIP'], '&folder=ARC/Models' => ['WIP', 'ARC', 'Models']] as $query => $names) {
            $this->get($url . $query);
            $this->assertResponseOk();
            $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
            $links = iterator_to_array($page->querySelectorAll('.folder-path a'));
            $this->assertSame($names, array_map(static fn($link) => trim($link->textContent), $links));
            $current = $page->querySelectorAll('.folder-path [aria-current]');
            $this->assertCount(1, $current);
            $this->assertSame(end($links), $current->item(0));
        }
    }

    public function testFlashMessagesFloatAndCanBeClosed(): void
    {
        $this->login(USER_ADMIN);
        $this->session(['Flash' => ['flash' => [
            ['message' => '<b>Napaka</b>', 'key' => 'flash', 'element' => 'flash/error', 'params' => []],
        ]]]);
        $this->get('/projects');
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $flash = $page->querySelector('.flashes > .flash.failure[role="alert"]');
        $this->assertSame('<b>Napaka</b>', $flash?->querySelector('p')->textContent);
        $this->assertSame(__('Close'), $flash->querySelector('button')->getAttribute('aria-label'));
    }
}
