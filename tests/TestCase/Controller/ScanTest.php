<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Command\ScanCommand;
use App\Lib\StorageException;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Dom\HTMLDocument;

/** The export index, automatic registration and storage reconciliation. */
class ScanTest extends CdeTestCase
{
    public function testAutomaticRegistrationAndCatalogStates(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $this->tree[$folder] = ['Plan.PDF' => 4, 'Model.ifc' => 4, 'More' => null, 'Notes.txt' => 4];
        $this->tree[$folder . '/More'] = ['Other.IFCZIP' => 4, 'Details.dwg' => 4];
        $catalog = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog';
        $docs = $this->fetchTable('Documents');
        $revisions = $this->fetchTable('Revisions');
        $this->scan(1000);
        $this->assertSame(0, $docs->find()->count());
        $this->scan(1060);
        $this->scan(1120);
        $this->assertSame(4, $docs->find()->count());
        $this->assertSame(0, $revisions->find()->count());
        $this->assertSame(4, $this->fetchTable('ActivityLogs')->find()->where(['action' => 'registered'])->count());
        $this->assertSame(0, $this->fetchTable('Notifications')->find()->count());
        $path = 'ARC/05_EXPORT/Plan.PDF';
        $doc = $docs->find()->where(['path' => $path])->firstOrFail();
        $this->get($catalog . '&state=wip');
        $this->assertResponseOk();
        $this->assertResponseNotContains('tab=exports');
        $this->assertResponseNotContains('Notes.txt');
        $this->assertResponseContains('Details.dwg');
        $this->assertResponseContains('Other.IFCZIP');
        $this->assertResponseContains('Model.ifc');
        $this->assertResponseContains($path);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('#file-actions[popover=auto]'));
        $this->assertCount(4, $page->querySelectorAll('table.document-register tbody a.file[href*="/preview/"]'));
        $this->assertCount(4, $page->querySelectorAll('td .row-tools button[data-row-actions]'));
        $this->assertCount(4, $page->querySelectorAll('.row-tools a[href*="/document/"]'));
        $this->assertCount(4, $page->querySelectorAll('td template'));
        foreach (['wip', 'changed', 'review', 'shared', 'published', 'missing'] as $state) {
            $this->assertNotNull($page->querySelector('select[name=state] option[value="' . $state . '"]'));
        }
        $entry = $this->fetchTable('Entries')->find()->where(['path' => $path])->firstOrFail();
        $this->post('/revisions/submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum,
        ]);
        $first = $revisions->find()->firstOrFail();
        $this->assertSame($doc->id, $first->document_id);
        $this->get($catalog . '&state=wip');
        $this->assertResponseNotContains($path);
        $this->get($catalog . '&state=review');
        $this->assertResponseContains($first->id);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $preview = $page->querySelector('td a.file')->getAttribute('href');
        $this->assertStringContainsString('/preview-revision/' . self::PROJECT . '/' . $first->id, $preview);
        $this->assertNotNull($page->querySelector('.revision-states button.revision-status.review'));
        $this->assertNull($page->querySelector('td a.file .open-label'));
        $this->assertResponseNotContains('/submit/');
        $this->get($preview);
        $this->assertResponseOk();
        $this->assertResponseContains('/snapshot/' . self::PROJECT . '/' . $first->id);
        $this->assertResponseContains('data-pdf=');
        $this->assertResponseNotContains('class="review-panel"');
        $this->assertResponseNotContains('/download/');
        $this->get($catalog . '&state=changed');
        $this->assertResponseNotContains($path);
        $this->contents[$folder . '/Plan.PDF'] = 'edit';
        $this->mtime++;
        $this->scan(1200);
        $this->get($catalog . '&state=changed');
        $this->assertResponseNotContains($path);
        $this->scan(1260);
        $this->get($catalog . '&state=changed');
        $this->assertResponseContains($path);
        $this->assertResponseContains(hash('sha256', 'edit'));
        $this->assertSame(1, $revisions->find()->count());
        unset($this->tree[$folder]['Plan.PDF']);
        $this->scan(1320);
        $this->get($catalog . '&state=missing');
        $this->assertResponseContains($doc->id);
        $this->assertResponseNotContains('/submit/');
        $this->assertResponseNotContains('/preview/');
        $this->assertResponseNotContains('/download/');
        $this->tree[$folder]['Plan.PDF'] = 4;
        $this->scan(1380);
        $this->scan(1440);
        $this->get($catalog . '&state=changed');
        $this->assertResponseContains($doc->id);
        $this->assertSame(4, $docs->find()->count());
        $this->assertSame(1, $docs->get($doc->id)->latest);
    }

    public function testExistingExportsRegisterOnlyInActiveStages(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['First.pdf' => 4, 'Second.pdf' => 4];
        $spaces = $this->fetchTable('Spaces');
        $documents = $this->fetchTable('Documents');
        $layout = $spaces->get(self::PROJECT)->stages;
        $layout['PZI']['status'] = 'hold';
        $spaces->updateAll(['stages' => $layout], ['project_id' => self::PROJECT]);
        $this->scan(1000);
        $this->scan(1060);
        $this->assertSame(0, $documents->find()->count());
        $layout = $spaces->get(self::PROJECT)->stages;
        $layout['PZI']['status'] = 'active';
        $spaces->updateAll(['stages' => $layout], ['project_id' => self::PROJECT]);
        $path = 'ARC/05_EXPORT/First.pdf';
        $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', ['path' => $path]);
        $first = $documents->find()->firstOrFail();
        $documents->updateAll(['title' => 'Manual title'], ['id' => $first->id]);
        $this->scan(1120);
        $this->assertSame(2, $documents->find()->count());
        $this->assertSame('Manual title', $documents->get($first->id)->title);
        $this->get('/notifications/audit/' . self::PROJECT . '?stage=PZI&tab=audit');
        $this->assertResponseOk();
        $this->assertResponseNotContains('00000000-0000-0000-0000-000000000000');
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Manual title');
        $this->assertResponseNotContains('Second.pdf');
        $this->assertResponseNotContains('/submit/');
    }

    public function testExportFolders(): void
    {
        $this->link();
        $root = self::ROOT . '/ARC';
        $this->tree[$root]['Plans'] = null;
        $this->tree[$root . '/Plans'] = ['PDF' => null, 'PDF-old' => null];
        $this->tree[$root . '/Plans/PDF'] = ['A.pdf' => 4];
        $this->tree[$root . '/Plans/PDF-old'] = ['B.pdf' => 4];
        $this->tree[$root . '/05_EXPORT'] = ['Ignored.pdf' => 4];
        $action = '/projects/export-folder/' . self::PROJECT . '/PZI';
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI';
        $path = 'ARC/Plans/PDF';
        $this->post($action, ['path' => 'ARC/../STR', 'enabled' => '1']);
        $this->assertResponseCode(403);
        $this->post($action, ['path' => 'ARC/Plan.pdf', 'enabled' => '1']);
        $this->assertRedirect();
        $this->post($action, ['path' => $path, 'enabled' => '1']);
        $this->assertRedirect();
        $this->get($index . '&folder=ARC/Plans');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $folder = $page->querySelector('a.file[title="ARC/Plans/PDF"]');
        $this->assertNotNull($folder->querySelector('use[href="#folder-export"]'));
        $this->assertSame(__('Export folder'), $folder->querySelector('small.export-folder')->textContent);
        $this->assertNotNull($page->querySelector('a.file[title="ARC/Plans/PDF-old"] use[href="#folder"]'));
        $this->assertNull($page->querySelector('.state .export-folder'));
        $this->assertResponseContains('export-folder/');
        $this->get($index . '&folder=' . $path);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('.folder-path > .export-folder use[href="#folder-export"]'));
        $this->scan(1000);
        $this->assertSame(1, $this->scan(1060));
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $this->assertSame($path . '/A.pdf', $entry->path);
        $this->get($index . '&tab=exports');
        $this->assertResponseContains('A.pdf');
        $this->assertResponseNotContains('B.pdf');
        $submit = '/revisions/submit/' . self::PROJECT . '/' . $entry->id;
        $data = ['purpose' => 'tender', 'checksum' => $entry->checksum];
        $this->post($submit, $data);
        $this->assertRedirect();
        $this->post($action, ['path' => 'ARC/Plans', 'enabled' => '1']);
        $this->scan(1120);
        $this->assertSame(2, $this->scan(1180));
        $this->post($action, ['path' => 'ARC/Plans', 'enabled' => '0']);
        $this->post($action, ['path' => $path, 'enabled' => '0']);
        $this->post($submit, $data);
        $this->assertResponseCode(403);
        $this->assertSame(0, $this->scan(1240));
        $this->assertSame(1, $this->fetchTable('Revisions')->find()->count());
        $this->assertSame([], $this->deleted);
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->post($action, ['path' => $path, 'enabled' => '1']);
        $this->assertResponseCode(403);
    }

    /**
     * @return void
     */
    public function testSetupAndStableScan(): void
    {
        $this->login(USER_ADMIN);
        $this->get('/projects/setup/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains('Building');
        $this->assertResponseNotContains('README.pdf');
        $this->linkLegacy();
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&folder=ARC');
        $this->assertResponseOk();
        $this->assertResponseContains('portal.css');
        $this->assertResponseContains('portal.js');
        $this->assertResponseContains('Plan.pdf');
        $this->assertResponseNotContains('Frame.ifc');
        $this->assertResponseNotContains('Other.pdf');
        $this->assertSame(0, $this->fetchTable('Entries')->find()->count());
        $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', ['path' => 'ARC/Plan.pdf']);
        $this->assertRedirect();
        $document = $this->fetchTable('Documents')->find()->firstOrFail();
        $this->assertSame(0, $document->latest);
        $this->tree[self::ROOT . '/ARC']['Plan.pdf'] = 7;
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&all=1');
        $this->assertResponseContains($document->id);
        $this->assertResponseContains('size=7');
        $this->assertResponseContains('Frame.ifc');
        $this->assertResponseNotContains('draft.tmp');
        $this->listed = [];
        $export = self::ROOT . '/ARC/05_EXPORT';
        $this->tree[$export] = ['A101.pdf' => 4, 'test.bak' => 5, 'more' => null];
        $this->tree[$export . '/more'] = ['Other.ifc' => 4];
        $this->assertSame(0, $this->scan(1000));
        $this->assertSame(0, $this->scan(1059));
        $this->assertSame(2, $this->scan(1060));
        $this->assertNotContains(self::ROOT . '/ARC/Models', $this->listed);
        $this->assertSame(2, $this->fetchTable('Entries')->find()->count());
        $this->assertSame(0, $this->fetchTable('Revisions')->find()->count());
        $this->assertSame('', $this->multipart);
        $io = $this->createMock(ConsoleIo::class);
        $io->expects($this->once())->method('out')->with(self::PROJECT . ': 2 stable exports');
        $args = new Arguments([self::PROJECT], [], ['project']);
        $this->assertSame(0, (new ScanCommand())->execute($args, $io));
        unset($this->tree[$export . '/more']);
        try {
            $this->scan(1220);
            $this->fail('Expected scan to fail.');
        } catch (StorageException) {
            $this->assertSame(2, $this->fetchTable('Entries')->find()->where(['ready' => true])->count());
        }
    }

    public function testScanSkipsBrokenFilesAndSuggestsMoves(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $this->tree[$folder] = ['Plan.pdf' => 4, 'Bad.pdf' => 4];
        $this->httpErrors = [$folder . '/Bad.pdf'];
        $this->mtime = 9000;
        $this->assertSame(0, $this->scan(1000));
        $this->assertSame(1, $this->scan(1060));
        $docs = $this->fetchTable('Documents');
        $doc = $docs->find()->firstOrFail();
        $catalog = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog';
        $this->get($catalog);
        $this->assertResponseContains('Bad.pdf');
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => $doc->path, 'size' => 4, 'mtime' => 9000, 'purpose' => 'review',
        ]);
        $this->assertSame(1, $docs->get($doc->id)->latest);
        $this->tree[$folder] = ['Sub' => null];
        $this->tree[$folder . '/Sub'] = ['Plan.pdf' => 4];
        $this->scan(1100);
        $this->scan(1160);
        $this->assertSame(1, $docs->find()->count());
        $path = 'ARC/05_EXPORT/Sub/Plan.pdf';
        $this->get($catalog);
        $this->assertResponseContains($path);
        $url = self::URL . 'document/' . self::PROJECT . '/' . $doc->id;
        $this->get($url . '?relink=' . rawurlencode($path));
        $this->assertResponseContains('value="' . $path . '"');
        $this->contents[$folder . '/Sub/Plan.pdf'] = 'edit';
        $this->mtime++;
        $this->scan(1200);
        $this->scan(1260);
        $this->assertSame(2, $docs->find()->count());
        $this->post($url, [
            'edit_version' => '0', 'document_no' => 'A', 'document_type' => 'drawing', 'path' => $path,
        ]);
        $this->assertRedirect();
        $this->assertSame(1, $docs->find()->count());
        $this->assertSame($path, $docs->get($doc->id)->path);
        $this->assertSame(1, $docs->get($doc->id)->latest);
        $this->tree[$folder]['Plan.pdf'] = 4;
        $this->scan(1300);
        $this->scan(1360);
        $this->get($catalog);
        $this->assertResponseContains(__('Release name also used by {0}', $path));
    }

    public function testScanStopsDuringOutage(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $names = ['A.pdf', 'B.pdf', 'C.pdf', 'D.pdf', 'E.pdf'];
        $this->tree[$folder] = array_fill_keys($names, 4);
        $paths = array_map(fn($name) => $folder . '/' . $name, $names);
        $this->scan(1000);
        $entries = $this->fetchTable('Entries');
        $spaces = $this->fetchTable('Spaces');
        $spaces->updateAll(['scan_requested' => true], ['project_id' => self::PROJECT]);
        $generation = $spaces->get(self::PROJECT)->generation;
        $this->outages = $paths;
        $before = $this->downloads;
        try {
            $this->scan(1060);
            $this->fail('An outage must stop the scan.');
        } catch (StorageException $e) {
            $this->assertSame(__('File Station is unavailable. Try again later.'), $e->getMessage());
        }
        $this->assertSame(3, $this->downloads - $before);
        $this->assertSame($generation, $spaces->get(self::PROJECT)->generation);
        $this->assertTrue($spaces->get(self::PROJECT)->scan_requested);
        $this->assertSame(0, $entries->find()->where(['read_failed' => true])->count());

        // Two interrupted downloads, or any number of refused files, do not block the other exports.
        $this->outages = array_slice($paths, 0, 2);
        $this->httpErrors = [];
        $this->assertSame(3, $this->scan(1120));
        $this->outages = [];
        $this->httpErrors = array_slice($paths, 0, 4);
        $entries->updateAll(['checksum' => null], ['project_id' => self::PROJECT]);
        $this->assertSame(1, $this->scan(1180));
        $this->assertSame(4, $entries->find()->where(['read_failed' => true])->count());
    }

    public function testUnlistedMetadataAndNumericPaths(): void
    {
        $this->link();
        $this->tree[self::ROOT]['12345'] = 4;
        foreach (['tab=models', 'q=12345'] as $query) {
            $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&' . $query);
            $this->assertResponseOk();
        }
        $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', ['path' => 'ARC/Plan.pdf']);
        $docs = $this->fetchTable('Documents');
        $doc = $docs->find()->firstOrFail();
        $keys = ['source_document_id', 'reference_revision_id', 'responsible_id'];
        $docs->updateAll(array_fill_keys($keys, self::OTHER), ['id' => $doc->id]);
        $url = self::URL . 'document/' . self::PROJECT . '/' . $doc->id;
        $this->get($url);
        $this->assertResponseContains(__('Keep current value (no longer available)'));
        $values = ['document_no' => 'B', 'document_type' => 'drawing', 'title' => 'New'];
        $this->post($url, $values + ['edit_version' => '0', 'reference_revision_id' => self::OTHER]);
        $this->assertRedirect();
        foreach ($keys as $key) {
            $this->assertSame(self::OTHER, $docs->get($doc->id)->get($key));
        }
        $this->post($url, $values + ['edit_version' => '1'] + array_fill_keys($keys, ''));
        foreach ($keys as $key) {
            $this->assertNull($docs->get($doc->id)->get($key));
        }
    }

    /**
     * Check both directions of the storage reconciliation and prevent changes in paused stages.
     */
    public function testReadOnlyStageAndIntegrity(): void
    {
        $this->link();
        $action = '/revisions/submit-working/' . self::PROJECT . '/PZI';
        $data = ['path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'review'];
        $this->post($action, $data);
        $first = $this->fetchTable('Revisions')->find()->firstOrFail();
        $root = '/Projects/Building/';
        $this->tree[$root . '_CDE_STORAGE'] = ['PZI' => null, '_TRASH' => null];
        $this->tree[$root . '_CDE_STORAGE/PZI'] = ['ARC' => null];
        $this->tree[$root . '_CDE_STORAGE/PZI/ARC'] = ['Plan' => null];
        $this->tree[$root . '_CDE_STORAGE/PZI/ARC/Plan'] = ['R01' => null];
        foreach (['02_DGD', '03_PZI'] as $folder) {
            $this->tree[$root . $folder . '/02_SHARED'] = [];
            $this->tree[$root . $folder . '/03_PUBLISHED'] = [];
        }
        $spaces = $this->fetchTable('Spaces');
        $this->verify();
        $report = $spaces->get(self::PROJECT)->integrity_report;
        $this->assertSame(1, $report['checked'], json_encode($report));
        $this->assertSame(0, $report['count']);
        $this->contents[$root . $first->storage_path] = 'oops';
        $this->tree[$root . '_CDE_STORAGE/PZI']['unknown.pdf'] = 4;
        $this->verify();
        $this->assertSame(2, $spaces->get(self::PROJECT)->integrity_report['count']);
        $this->assertSame('oops', $this->contents[$root . $first->storage_path]);
        $space = $spaces->get(self::PROJECT);
        $this->post('/projects/setup/' . self::PROJECT, [
            'version' => hash('sha256', json_encode($space->stages, JSON_THROW_ON_ERROR)),
            'stages' => ['PZI' => 'PZI', 'DGD' => 'DGD'], 'status' => ['PZI' => 'hold'],
            'disciplines' => array_map(static fn($stage) => $stage['disciplines'], $space->stages),
        ]);
        $this->assertSame('hold', $spaces->get(self::PROJECT)->stages['PZI']['status']);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&folder=ARC');
        $this->assertResponseContains('Plan.pdf');
        $this->assertResponseNotContains('submit-working');
        $this->post($action, $data);
        $this->assertResponseCode(403);
        $this->post('/revisions/release/' . self::PROJECT . '/' . $first->id . '/shared');
        $this->assertResponseCode(403);
    }
}
