<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Command\RelocateCommand;
use App\Lib\Location;
use App\Lib\Register;
use App\Lib\StageLayout;
use App\Lib\Storage\StorageProvider;
use App\Lib\StorageException;
use App\Lib\SyncPlan;
use App\Test\TestCase\RenderedFormTrait;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\I18n\I18n;
use Dom\HTMLDocument;

/** Linking a project, stages, disciplines, folders and location recovery. */
class ProjectSetupTest extends CdeTestCase
{
    use RenderedFormTrait;

    public function testLegacyExportsAreDetectedOnce(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/EXPORT'] = ['Top.pdf' => 4];
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = [];
        $this->scan(1000);
        $spaces = $this->fetchTable('Spaces');
        $this->assertSame(['EXPORT', 'ARC/05_EXPORT'], $spaces->get(self::PROJECT)->stages['PZI']['exports']);
        $this->post('/projects/export-folder/' . self::PROJECT . '/PZI', ['path' => 'EXPORT', 'enabled' => '0']);
        $this->assertRedirect();
        $this->assertSame(0, $this->scan(1060));
        $this->assertSame(['ARC/05_EXPORT'], $spaces->get(self::PROJECT)->stages['PZI']['exports']);
        $this->assertSame(['Top.pdf' => 4], $this->tree[self::ROOT . '/EXPORT']);
    }

    public function testTopLevelExportFolderAndStageSettings(): void
    {
        $this->link();
        $this->tree[self::ROOT]['Final plans'] = null;
        $this->tree[self::ROOT . '/Final plans'] = ['Plan.pdf' => 4];
        $action = '/projects/export-folder/' . self::PROJECT . '/PZI';
        $this->post($action, ['path' => 'Final plans', 'enabled' => '1']);
        $this->assertRedirect();
        $this->scan(1000);
        $this->assertSame(1, $this->scan(1060));
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $this->post('/revisions/submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'tender', 'checksum' => $entry->checksum,
        ]);
        $doc = $this->fetchTable('Documents')->find()->firstOrFail();
        $this->assertSame('Plan.pdf', $doc->release_path);
        $spaces = $this->fetchTable('Spaces');
        $layout = $spaces->get(self::PROJECT)->stages;
        $this->post('/projects/setup/' . self::PROJECT, [
            'version' => hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR)),
            'stages' => ['PZI' => 'PZI', 'DGD' => 'DGD'],
            'disciplines' => array_map(static fn($stage) => $stage['disciplines'], $layout),
            'status' => ['PZI' => 'hold'],
        ]);
        $this->assertSame(['Final plans'], $spaces->get(self::PROJECT)->stages['PZI']['exports']);
        $this->post($action, ['path' => 'Final plans', 'enabled' => '0']);
        $this->assertResponseCode(403);
    }

    /**
     * @return void
     */
    public function testCreateFromProjectAndFilterSelector(): void
    {
        $this->login(USER_ADMIN);
        $projects = $this->fetchTable('Projects');
        $projects->updateAll(['no' => '2026-01/A', 'title' => 'Hiša Čebelica – Žužemberk'], ['id' => self::PROJECT]);
        $this->get('/documents');
        $this->assertResponseOk();
        $this->assertResponseNotContains('First Project Title');
        $this->get('/projects/view/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains('/projects/create/' . self::PROJECT);
        $this->assertResponseContains('/projects/setup/' . self::PROJECT);
        $this->post('/projects/create/' . self::PROJECT, ['folder' => '../other']);
        $this->assertRedirect(['controller' => 'Projects', 'action' => 'setup', self::PROJECT]);
        $space = $this->fetchTable('Spaces')->get(self::PROJECT);
        $this->assertSame('2026-01_A_Hisa_Cebelica_Zuzemberk', $space->folder);
        $this->assertSame('/Projects/' . $space->folder, $this->created[0]);
        $this->assertContains('/Projects/' . $space->folder . '/00_PROJECT', $this->created);
        $this->assertSame([], $space->stages);
        $this->get('/projects/view/' . self::PROJECT);
        $this->assertResponseNotContains('/projects/create/' . self::PROJECT);
        $this->assertResponseContains(self::URL . 'index/' . self::PROJECT);
        $this->created = [];
        $this->post('/projects/create/' . self::PROJECT);
        $this->assertEmpty($this->created);
        $this->get(self::URL . 'index/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseNotContains('First Project Title');
        $this->assertResponseContains('/projects/setup/' . self::PROJECT);
        $this->post('/projects/setup/' . self::PROJECT, [
            'version' => hash('sha256', '[]'), 'stages' => ['PZI'], 'disciplines' => ['PZI' => ['ARC']],
        ]);
        $this->assertContains('/Projects/' . $space->folder . '/03_PZI/01_WIP/ARC', $this->created);
        $this->post('/projects/create/' . self::OTHER);
        $this->get(self::URL . 'index/' . self::PROJECT);
        $this->assertResponseContains('First Project Title');
        $projects->updateAll(['active' => false], ['id' => self::OTHER]);
        $this->get(self::URL . 'index/' . self::PROJECT);
        $this->assertResponseNotContains('First Project Title');
        $this->get('/documents');
        $this->assertRedirect(['controller' => 'Documents', 'action' => 'index', self::PROJECT]);
    }

    /**
     * @return void
     */
    public function testCreateRejectsUnauthorizedInactiveAndConflictingNames(): void
    {
        $this->login(USER_COMMON);
        $url = '/projects/create/' . self::PROJECT;
        $this->post($url);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $projects = $this->fetchTable('Projects');
        $projects->updateAll(['active' => false], ['id' => self::PROJECT]);
        $this->post($url);
        $this->assertResponseCode(403);
        $projects->updateAll(['active' => true], ['id' => self::PROJECT]);
        $this->tree['/Projects']['2022-02_second_project_title'] = null;
        $this->post($url);
        $this->assertRedirect(['controller' => 'Documents', 'action' => 'index', self::PROJECT]);
        $this->assertEmpty($this->created);
        $this->assertFalse($this->fetchTable('Spaces')->exists(['project_id' => self::PROJECT]));
        $this->assertSame(255, strlen(Location::projectSlug('A-2', str_repeat('Č', 300))));
    }

    /**
     * @return void
     */
    public function testSetupReportsMissingShareAndAcceptsBareHost(): void
    {
        $settings = $this->storage(['url' => 'nas.example.test:5001', 'root' => 'Projects/Absent/']);
        $this->assertSame('https://nas.example.test:5001', $settings->server());
        $this->login(USER_ADMIN);
        $this->get('/projects/setup/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains('role="alert"');
        $this->assertResponseContains('(408)');
        $this->assertResponseContains('/Projects/Absent');
        $this->assertResponseNotContains(__('No available project folders.'));
    }

    public function testYearFolderChoicesAndLink(): void
    {
        $this->login(USER_ADMIN);
        $url = '/projects/setup/';
        $this->tree['/Projects'] += ['2025' => null, '_p2026' => null, '_p26' => null];
        $this->tree['/Projects/2025'] = ['House' => null, '#recycle' => null, 'Plan.pdf' => 3];
        $this->tree['/Projects/_p2026'] = ['House' => null, 'School' => null];
        $this->tree['/Projects/_p2026/House'] = [];
        $this->get($url . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains('value="Building"');
        $this->assertResponseContains('value="2025/House"');
        $this->assertResponseNotContains('value="2025"');
        $this->assertResponseNotContains('2025/Plan.pdf');
        $this->assertResponseNotContains('#recycle');
        $this->assertNotContains('/Projects/_p2026', $this->listed);
        $this->storage(['root' => '/Projects/_p{{year}}']);
        $this->get($url . self::PROJECT);
        $this->assertResponseContains('<optgroup label="_p2026"');
        $this->assertResponseContains('value="_p2026/House"');
        $this->assertResponseContains('value="2025/House"');
        $this->assertNotContains('/Projects/_p26', $this->listed);
        $this->assertNotContains('/Projects/_p2026/House', $this->listed);
        $this->listed = [];
        $this->post($url . self::PROJECT, ['folder' => '_p2026/House', 'stages' => ['PID']]);
        $this->assertRedirect(['controller' => 'Documents', 'action' => 'index', self::PROJECT]);
        $this->assertNotContains('/Projects/2025', $this->listed);
        $this->assertContains('/Projects/_p2026/House/05_PID/01_WIP', $this->created);
        $space = $this->fetchTable('Spaces')->get(self::PROJECT);
        $this->assertSame('_p2026/House', $space->folder);
        $this->assertSame('_p2026/House', (new SyncPlan())->company(COMPANY_FIRST)['projects'][0]['folder']);
        $this->get($url . self::OTHER);
        $this->assertResponseNotContains('value="_p2026/House"');
        $this->assertResponseContains('value="_p2026/School"');
        $this->storage(['root' => '/Projects']);
        $this->assertSame('/Projects/_p2026/House', (new Location(COMPANY_FIRST))->project($space));
        $this->get($url . self::OTHER);
        $this->assertResponseNotContains('value="_p2026"');
    }

    public function testYearFolderLinkRejectsInvalidOrStaleSelection(): void
    {
        $this->login(USER_ADMIN);
        $this->tree['/Projects']['2025'] = null;
        $this->tree['/Projects/2025'] = ['House' => null, 'Plan.pdf' => 5];
        $this->tree['/Projects/Building'] = ['House' => null];
        foreach (['2025', '2025/Removed', '2025/Plan.pdf', '2025/House/Sub', '2025/..', 'Building/House'] as $folder) {
            $this->post('/projects/setup/' . self::PROJECT, ['folder' => $folder, 'stages' => ['PID']]);
            $this->assertRedirect(['controller' => 'Projects', 'action' => 'setup', self::PROJECT]);
        }
        $this->assertEmpty($this->created);
        $this->assertNotContains('/Projects/Building', $this->listed);
    }

    public function testExistingStageAndDisciplineFoldersArePreserved(): void
    {
        $this->login(USER_ADMIN);
        $url = '/projects/setup/' . self::PROJECT;
        $base = '/Projects/Building';
        $pid = $base . '/05_PID';
        $this->tree[$base] = ['05_PID' => null, '_CDE_STORAGE' => null];
        $this->tree[$pid] = ['01_WIP' => null, '03_PUBLISHED' => null];
        $this->tree[$pid . '/01_WIP'] = ['ARC' => null];
        $this->tree[$pid . '/01_WIP/ARC'] = [];
        $this->tree[$pid . '/03_PUBLISHED'] = [];
        $this->post($url, ['folder' => 'Building', 'stages' => ['PID'], 'disciplines' => ['PID' => ['ARC']]]);
        $this->assertRedirect(['controller' => 'Documents', 'action' => 'index', self::PROJECT]);
        $this->assertNotContains($base . '/_CDE_STORAGE', $this->created);
        $this->assertNotContains($pid, $this->created);
        $this->assertNotContains($pid . '/01_WIP', $this->created);
        $this->assertNotContains($pid . '/01_WIP/ARC', $this->created);
        $this->assertNotContains($pid . '/03_PUBLISHED', $this->created);
        $this->assertContains($pid . '/02_SHARED/ARC', $this->created);
        $this->tree[$pid . '/02_SHARED'] = ['ARC' => null];
        $this->tree[$pid . '/02_SHARED/ARC'] = [];
        $space = $this->fetchTable('Spaces')->get(self::PROJECT);
        $this->post($url, [
            'version' => hash('sha256', json_encode($space->stages, JSON_THROW_ON_ERROR)),
            'stages' => ['PID' => '0'],
        ]);
        $this->assertRedirect(['controller' => 'Documents', 'action' => 'index', self::PROJECT]);
        $this->assertSame([$pid . '/02_SHARED/ARC', $pid . '/02_SHARED'], $this->deleted);
    }

    public function testEmptyStageAndLegacyFoldersStayOnNas(): void
    {
        $this->login(USER_ADMIN);
        $url = '/projects/setup/' . self::PROJECT;
        $base = '/Projects/Building';
        $pid = $base . '/05_PID';
        $this->tree[$base] = ['05_PID' => null];
        $this->tree[$pid] = [];
        $this->post($url, ['folder' => 'Building', 'stages' => ['PID'], 'disciplines' => ['PID' => []]]);
        $this->assertRedirect(['controller' => 'Documents', 'action' => 'index', self::PROJECT]);
        $this->assertNotContains($pid, $this->created);
        $spaces = $this->fetchTable('Spaces');
        $space = $spaces->get(self::PROJECT);
        $this->tree[$base . '/02_DGD'] = [];
        $this->tree[$base . '/02_DGD/01_WIP'] = [];
        $layout = $space->stages + ['DGD' => ['folder' => '02_DGD', 'disciplines' => []]];
        $spaces->updateAll(['stages' => $layout], ['project_id' => self::PROJECT]);
        $this->listed = [];
        $this->post($url, [
            'version' => hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR)),
            'stages' => ['PID' => '0', 'DGD' => '0'],
        ]);
        $this->assertRedirect(['controller' => 'Documents', 'action' => 'index', self::PROJECT]);
        $this->assertContains($pid . '/01_WIP', $this->listed);
        $this->assertNotContains($pid, $this->listed);
        $this->assertNotContains($base . '/02_DGD/01_WIP', $this->listed);
        $this->assertEmpty($this->deleted);
    }

    /**
     * @return void
     */
    public function testStageDisciplines(): void
    {
        $this->login(USER_ADMIN);
        $url = '/projects/setup/' . self::PROJECT;
        $this->post($url, [
            'folder' => 'Building',
            'stages' => ['PZI' => 'PZI', 'DGD' => 'DGD', 'DPP' => '0'],
            'disciplines' => ['PZI' => ['ARC', 'STR'], 'DGD' => ['ARC'], 'DPP' => ['ELE']],
        ]);
        $this->assertRedirect();
        $this->assertContains(self::ROOT . '/STR', $this->created);
        $this->assertNotContains('/Projects/Building/02_DGD/01_WIP/STR', $this->created);
        $this->assertNotContains('/Projects/Building/01_DPP/01_WIP/ELE', $this->created);
        $spaces = $this->fetchTable('Spaces');
        $before = $spaces->get(self::PROJECT);
        $this->assertSame(['ARC'], $before->stages['DGD']['disciplines']);
        $this->scan(1000);
        $this->scan(1060);
        $this->assertSame(0, $this->fetchTable('Entries')->find()->count());
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('name="disciplines[PZI][]"');
        $this->created = [];
        $post = [
            'version' => hash('sha256', json_encode($before->stages, JSON_THROW_ON_ERROR)),
            'stages' => ['PID' => 'PID'],
            'disciplines' => ['PZI' => ['ARC'], 'DGD' => ['ARC', 'STR'], 'PID' => ''],
        ];
        $this->post($url, $post);
        $this->assertRedirect(['controller' => 'Documents', 'action' => 'index', self::PROJECT]);
        $this->assertContains('/Projects/Building/02_DGD/02_SHARED/STR', $this->created);
        $this->assertContains('/Projects/Building/05_PID/01_WIP', $this->created);
        $this->assertNotContains(self::ROOT . '/ARC', $this->created);
        $after = $spaces->get(self::PROJECT);
        $this->assertSame(['ARC'], $after->stages['PZI']['disciplines']);
        $this->assertSame(['ARC', 'STR'], $after->stages['DGD']['disciplines']);
        $this->assertSame([], $after->stages['PID']['disciplines']);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Frame.ifc');
        $this->assertResponseNotContains('value="STR"');
        $this->get('/files/download/' . self::PROJECT . '/PZI?path=STR/Frame.ifc&size=4&mtime=500');
        $this->assertResponseCode(403);
        $this->post('/files/upload/' . self::PROJECT . '/PZI', ['folder' => 'STR']);
        $this->assertResponseCode(403);
        $this->tree['/Projects/Building/05_PID/01_WIP'] = [];
        unset($this->tree[self::ROOT . '/STR']);
        $this->assertSame(0, $this->scan(1120));
        $this->created = [];
        $this->post($url, $post);
        $this->assertRedirect(['controller' => 'Projects', 'action' => 'setup', self::PROJECT]);
        $this->assertEmpty($this->created);
        $this->login(USER_COMMON);
        $this->get($url);
        $this->assertResponseCode(403);
    }

    /**
     * @return void
     */
    public function testProjectOverviewScopeAndTasks(): void
    {
        $url = '/projects/overview/' . self::PROJECT;
        $this->login(USER_ADMIN);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('Projekt še nima povezane mape.');
        $this->link();
        $this->fetchTable('Users')->updateAll(['company_id' => self::OTHER], ['id' => USER_COMMON]);
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $this->assertRedirect();
        $submit = '/revisions/submit-working/' . self::PROJECT . '/PZI';
        $fields = ['size' => '4', 'mtime' => '500', 'purpose' => 'review'];
        $this->login(USER_COMMON);
        $this->post($submit, ['path' => 'ARC/Plan.pdf'] + $fields);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->login(USER_ADMIN);
        $this->post('/reviews/decide/' . self::PROJECT . '/' . $revision->id, [
            'decision' => 'comment', 'comment' => 'Check the plan',
        ]);
        $note = $this->fetchTable('ReviewEvents')->find()->where(['action' => 'comment'])->firstOrFail();
        $this->post($submit, ['path' => 'STR/Frame.ifc'] + $fields);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('/css/overview.css');
        $this->assertResponseNotContains('Pomoč pri registraciji dokumentov');
        $this->assertResponseContains('data-count="registered">2<');
        $this->assertResponseContains('data-count="reviews">2<');
        $this->assertResponseContains('data-count="notes">1<');
        $this->assertResponseContains('Partner');
        $this->assertResponseContains('Projektant · ARC');
        $this->assertResponseContains('Frame');
        $this->assertResponseNotContains('Sklici med fazami');
        $this->assertResponseNotContains('03_PZI');
        $this->assertResponseNotContains('02_DGD');
        $this->get($url . '?stage=DGD');
        $this->assertResponseOk();
        $this->assertResponseContains('data-count="registered">0<');
        $this->assertResponseNotContains('Regular User');
        $this->assertResponseNotContains('Frame');
        $this->login(USER_COMMON);
        $this->get($url . '?stage=DGD');
        $this->assertResponseCode(403);
        $this->get($url . '?stage[]=PZI');
        $this->assertResponseCode(403);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('data-count="registered">1<');
        $this->assertResponseContains('data-count="reviews">1<');
        $this->assertResponseContains('data-count="notes">1<');
        $this->assertResponseContains('/reviews/review/' . self::PROJECT . '/' . $revision->id . '?note=' . $note->id);
        $this->assertResponseNotContains('Admin User');
        $this->assertResponseNotContains('Frame');
        $this->assertResponseNotContains('stage=DGD');
        $this->post('/reviews/discuss/' . self::PROJECT . '/' . $revision->id . '/' . $note->id . '/resolve', [
            'review_version' => '1',
        ]);
        $this->get($url . '?stage=PZI');
        $this->assertResponseContains('data-count="notes">0<');
    }

    public function testProjectCardsLinkToScopedDocumentsAndRespectMembership(): void
    {
        $this->link();
        $view = '/projects/view/' . self::PROJECT;
        $overview = '/projects/overview/' . self::PROJECT;
        $this->get($view);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $phase = $page->querySelector('.project-documents a[href$="stage=PZI"]');
        $this->assertSame($overview . '?stage=PZI', $phase?->getAttribute('href'));
        $this->assertNotNull($page->querySelector('.project-config a[href*="/projects/setup/"]'));
        $this->assertNotNull($page->querySelector('.project-lifecycle .delete-project:not([open])'));
        $this->get($phase->getAttribute('href'));
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        foreach (['registered' => 'catalog', 'shared' => 'shared', 'published' => 'published'] as $key => $tab) {
            $link = $page->querySelector('.metrics a[href*="stage=PZI"][href*="tab=' . $tab . '"]');
            $this->assertNotNull($link?->querySelector('[data-count="' . $key . '"]'));
        }
        $this->get($overview);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(3, $page->querySelectorAll('.metrics [data-count]'));
        $this->assertNull($page->querySelector('.metrics a'));

        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $this->assertRedirect();
        $this->login(USER_COMMON);
        $this->get($view);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('.project-documents a[href*="/documents/index/"]'));
        $this->assertNull($page->querySelector('.project-config, .project-lifecycle, .project-documents nav'));
    }

    public function testProjectOverviewCountsReleasesPerDocument(): void
    {
        $this->link();
        $url = '/projects/overview/' . self::PROJECT . '?stage=PZI';
        $submit = '/revisions/submit-working/' . self::PROJECT . '/PZI';
        $fields = ['path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'construction'];
        $this->post($submit, $fields);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $release = '/revisions/release/' . self::PROJECT . '/' . $revision->id;
        $this->post($release . '/shared');
        $this->post($release . '/published', ['construction' => '1']);
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'edit';
        $this->post($submit, $fields);
        $this->assertSame(2, $this->fetchTable('Revisions')->find()->count());
        $this->get($url);
        $this->assertResponseOk();
        foreach (['registered', 'shared', 'published', 'reviews'] as $name) {
            $this->assertResponseContains('data-count="' . $name . '">1<');
        }
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'viewer', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('data-count="published">1<');
        $this->assertResponseNotContains('data-count="shared"');
        $this->assertResponseNotContains('data-count="reviews"');
        $this->assertResponseNotContains('R02');
    }

    public function testStageMenuAndDefaultStage(): void
    {
        $this->link();
        $spaces = $this->fetchTable('Spaces');
        $stages = $spaces->get(self::PROJECT)->stages;
        $stages['DGD']['status'] = 'completed';
        $stages['PID'] = ['folder' => '05_PID', 'disciplines' => [], 'status' => 'planned'];
        $spaces->updateAll(['stages' => $stages], ['project_id' => self::PROJECT]);

        $this->get('/projects/overview/' . self::PROJECT);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertSame('Vse faze', trim($page->querySelector('.stages summary')->textContent));
        $this->get($page->querySelector('.account a[href*="tab=documents"]')->getAttribute('href'));
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertSame('PZI', trim($page->querySelector('.stages summary')->textContent));
        $this->assertNotNull($page->querySelector('.stages a[aria-current] .active'));
        foreach (['DGD' => 'completed', 'PZI' => 'active', 'PID' => 'planned'] as $code => $status) {
            $label = $page->querySelector('.stages a[href*="stage=' . $code . '"] .phase-state.' . $status);
            $this->assertSame(StageLayout::statuses()[$status], $label?->textContent);
        }
        $this->get($page->querySelector('.stages a[href*="stage=DGD"]')->getAttribute('href'));
        $this->assertResponseOk();
        $this->assertResponseContains('<summary>DGD<');
        $this->assertResponseContains(__('This stage is read-only.'));

        $register = self::URL . 'index/' . self::PROJECT . '?tab=catalog';
        $this->get($register . '&stage=');
        $this->assertResponseOk();
        $this->assertResponseContains('<summary>PZI<');
        $stages['PZI']['status'] = 'hold';
        $spaces->updateAll(['stages' => $stages], ['project_id' => self::PROJECT]);
        $this->get($register);
        $this->assertResponseOk();
        $this->assertResponseContains('<summary>DGD<');
        $this->assertResponseContains('class="phase-state hold"');
    }

    public function testExistingLinksAndStageNavigation(): void
    {
        $this->link();
        $base = self::URL . 'index/' . self::PROJECT . '?stage=DGD&tab=';
        $this->get($base . 'overview');
        $this->assertRedirectContains('/projects/overview/' . self::PROJECT . '?stage=DGD');
        $this->get($this->_response->getHeaderLine('Location'));
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $back = $page->querySelector('.menu.account a[href*="tab=documents"]');
        $this->assertSame('/files/index/' . self::PROJECT . '?stage=DGD&tab=documents', $back?->getAttribute('href'));
        $this->get($back->getAttribute('href'));
        $this->assertResponseOk();
        $this->assertResponseContains('WIP');
        foreach (['notifications' => '/notifications/index/', 'audit' => '/notifications/audit/', 'annotations' => '/reviews/annotations/'] as $tab => $target) {
            $this->get($base . $tab);
            $this->assertRedirectContains($target . self::PROJECT . '?stage=DGD&tab=' . $tab);
            $this->get($this->_response->getHeaderLine('Location'));
            $this->assertResponseOk();
        }
        foreach (['/documents/', '/cde/documents/'] as $prefix) {
            $this->get($prefix . 'setup/' . self::PROJECT);
            $this->assertResponseOk();
            $this->get($prefix . 'permissions/' . self::PROJECT);
            $this->assertResponseOk();
            $this->get($prefix . 'preview/' . self::PROJECT . '/PZI?path=ARC/Plan.pdf');
            $this->assertResponseOk();
            $this->assertResponseContains('/files/download/' . self::PROJECT);
        }
    }

    public function testNavigationAndSettingsByRole(): void
    {
        $this->link();
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI';
        $this->get('/projects/storage/' . self::PROJECT . '?stage=PZI');
        $this->assertResponseOk();
        $this->assertResponseContains('/projects/scan/' . self::PROJECT);
        $this->assertResponseContains('/projects/permissions/' . self::PROJECT);
        $this->assertResponseContains(__('Waiting for first export scan'));
        $this->get($index . '&tab=exports');
        $this->assertResponseContains('Pomoč pri registraciji dokumentov');
        $this->assertResponseContains(__('Waiting for first export scan'));
        $this->assertResponseNotContains('/projects/scan/' . self::PROJECT);
        $this->assertResponseNotContains('class="dropzone"');
        $this->get($index . '&tab=activity');
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $home = $page->querySelector('.switches > a.project-home');
        $this->assertSame($index, $home->getAttribute('href'));
        $overview = $page->querySelector('.project-settings a[href*="/projects/overview/"]');
        $this->assertSame('/projects/overview/' . self::PROJECT, $overview?->getAttribute('href'));
        $back = $page->querySelector('.menu.account a[href*="tab=documents"]');
        $this->assertNotNull($back);
        $this->assertSame(__('Back to project'), trim($back->textContent));
        $this->assertSame('/files/index/' . self::PROJECT . '?stage=PZI&tab=documents', $back->getAttribute('href'));
        $this->assertNotEmpty(trim($home->textContent));
        $this->assertStringContainsString('BIMoblak', $page->querySelector('header')->textContent);
        $this->assertSame('BIMoblak · ' . trim($home->textContent), $page->querySelector('title')->textContent);
        $this->assertNotNull($page->querySelector(
            'header > .project-home + .projects + .stages + .notices + .project-settings + .site-link + .account',
        ));
        $current = $page->querySelector('header .projects a[aria-current="true"]');
        $this->assertStringContainsString(trim($home->textContent), $current->textContent);
        $this->assertSame(self::URL . 'index/' . self::PROJECT, $current->getAttribute('href'));
        $site = $page->querySelector('header > .site-link');
        $this->assertSame(__('Construction site'), $site->getAttribute('aria-label'));
        $this->assertSame('', trim($site->textContent));
        $this->assertNotNull($site->querySelector('svg'));
        $this->assertSame($index . '&tab=site', $site->getAttribute('href'));
        $this->assertSame('Register', $page->querySelector('.primary [aria-current]')->textContent);
        $this->assertSame(__('Revision history'), $page->querySelector('.views [aria-current]')->textContent);
        $this->assertCount(5, $page->querySelectorAll('.views a'));
        $this->assertSame('BIMquants', $page->querySelector('.views a:last-child')->textContent);
        $this->assertSame('Registriraj', I18n::getTranslator(locale: 'sl_SI')->translate('Register file'));
        $this->assertSame('Register', I18n::getTranslator(locale: 'sl_SI')->translate('Register'));

        $all = ['documents', 'catalog', 'annotations', 'reviews', 'shared', 'published', 'handovers'];
        $roles = [
            'administrator' => $all,
            'manager' => $all,
            'contributor' => ['documents', 'catalog', 'annotations', 'shared', 'published', 'handovers'],
            'reviewer' => ['catalog', 'annotations', 'reviews', 'shared', 'published', 'handovers'],
            'viewer' => [],
        ];
        foreach ($roles as $role => $expected) {
            $this->login(USER_ADMIN);
            $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
                'cde_role' => $role, 'cde_discipline' => $role === 'contributor' ? 'ARC' : '', 'cde_stages' => ['PZI'],
            ]);
            $this->assertRedirect();
            $this->login(USER_COMMON);
            $this->get($index);
            $this->assertResponseOk();
            $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
            $actual = [];
            foreach ($page->querySelectorAll('.primary a') as $link) {
                parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $params);
                $actual[] = $params['tab'];
            }
            $this->assertSame($expected, $actual, $role);
            $this->assertSame($index, $page->querySelector('.switches > a.project-home')->getAttribute('href'));
            $this->assertSame($role !== 'viewer', $page->querySelector('.switches .site-link') !== null);
            $this->assertNotNull($page->querySelector('header a[href*="tab=notifications"]'));
            $this->assertNull($page->querySelector('.stats'));
            $this->assertResponseNotContains('/projects/permissions/' . self::PROJECT);
            $this->assertResponseNotContains('/projects/storage/');
            $this->assertResponseNotContains(__('Waiting for first export scan'));
            if ($role === 'viewer') {
                $this->assertNull($page->querySelector('nav'));
                $this->assertNotNull($page->querySelector('.site-filter input[type=search]'));
                $this->assertResponseContains(__('Authorized for construction'));
            } else {
                $active = $page->querySelector('.primary [aria-current]')->getAttribute('href');
                $this->assertStringContainsString($role === 'reviewer' ? 'tab=reviews' : 'tab=documents', $active);
            }
            $manages = in_array($role, ['administrator', 'manager'], true);
            $this->assertSame($manages, $page->querySelector('.project-settings .audit') !== null);
            $this->get('/notifications/audit/' . self::PROJECT . '?stage=PZI&tab=audit');
            $this->assertResponseCode($manages ? 200 : 403);
            $wip = '/files/index/' . self::PROJECT . '?stage=PZI&tab=documents';
            $this->get($wip);
            $canWork = in_array('documents', $expected, true);
            $this->assertResponseCode($canWork ? 200 : 403);
            $back = $page->querySelector('.menu.account a[href*="tab=documents"]')->getAttribute('href');
            $this->assertSame($canWork ? $wip : $index . '&tab=documents', $back);
            if (!$canWork) {
                $this->get($back);
                $this->assertResponseOk();
                $this->assertResponseNotContains('class="working"');
            }
            $this->get('/projects/storage/' . self::PROJECT . '?stage=PZI');
            $this->assertResponseCode(403);
        }
    }

    public function testStageCardsSaveStatusAndDisciplinesIndependently(): void
    {
        $this->link();
        $url = '/projects/setup/' . self::PROJECT;
        $this->get($url);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(2, $page->querySelectorAll('.stage-picker input[checked]'));
        $codes = [];
        foreach ($page->querySelectorAll('.stage-picker input[type="checkbox"]') as $toggle) {
            $code = $toggle->getAttribute('value');
            $codes[] = $code;
            $card = $page->getElementById($toggle->getAttribute('aria-controls'));
            $this->assertNotNull($card);
            $this->assertNotNull($card->querySelector('select[name="status[' . $code . ']"]'));
            $this->assertNotNull($card->querySelector('input[name="disciplines[' . $code . '][]"]'));
        }
        $this->submitRenderedForm('form.setup', [
            'stages' => ['PZI' => 'PZI', 'DGD' => 'DGD'] + array_fill_keys($codes, '0'),
            'disciplines' => ['PZI' => ['ARC', 'GEO']] + array_fill_keys($codes, ['ARC', 'STR']),
            'status' => ['DGD' => 'hold'] + array_fill_keys($codes, 'active'),
            'additional' => array_fill_keys($codes, ''),
            'number_fields' => '', 'number_separator' => '-', 'classification_system' => '',
        ]);
        $this->assertRedirect(['controller' => 'Documents', 'action' => 'index', self::PROJECT]);
        $this->get($url);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('#phase-PZI input[value="GEO"][checked]'));
        $this->assertNull($page->querySelector('#phase-DGD input[value="GEO"][checked]'));
        $this->assertNotNull($page->querySelector('#phase-DGD option[value="hold"][selected]'));
        $this->assertNotNull($page->querySelector('#phase-PZI option[value="active"][selected]'));
    }

    /**
     * @return void
     */
    public function testProjectSettingsAndCustomDiscipline(): void
    {
        $this->link();
        $this->get('/projects/overview/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains('class="menu project-settings"');
        $this->assertSame(1, substr_count((string)$this->_response->getBody(), '/projects/setup/' . self::PROJECT));
        $this->get('/projects/setup/' . self::PROJECT);
        $this->assertResponseContains('<details class="add-discipline">');
        $this->assertResponseContains('name="additional[PZI]"');
        $this->assertResponseContains('portal.js?');
        $this->assertResponseContains('04_CONSTRUCTION');
        $this->assertResponseContains('06_HANDOVER');
        $layout = $this->fetchTable('Spaces')->get(self::PROJECT)->stages;
        $this->created = [];
        $this->post('/projects/setup/' . self::PROJECT, [
            'version' => hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR)),
            'stages' => ['PZI' => 'PZI', 'DGD' => 'DGD'],
            'disciplines' => ['PZI' => ['ARC'], 'DGD' => ['ARC']],
            'additional' => ['PZI' => 'geo', 'DGD' => ''],
        ]);
        $this->assertRedirect(['controller' => 'Documents', 'action' => 'index', self::PROJECT]);
        $this->assertSame([
            self::ROOT . '/GEO', '/Projects/Building/03_PZI/02_SHARED/GEO',
        ], $this->created);
        $this->get('/projects/user/' . self::PROJECT . '/' . USER_COMMON);
        $this->assertResponseContains('value="GEO"');
        $this->get('/projects/user/' . self::OTHER);
        $this->assertResponseNotContains('value="GEO"');
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'GEO', 'cde_stages' => ['PZI', 'DGD'],
        ]);
        $this->assertRedirect();
        $this->login(USER_COMMON);
        $this->get(self::URL . 'index/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseNotContains('class="menu project-settings"');
        $this->assertResponseContains('class="message upload-notice"');
        $this->tree[self::ROOT . '/GEO'] = [];
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI');
        $this->assertResponseContains('value="GEO"');
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=DGD');
        $this->assertResponseCode(403);
    }

    /**
     * @return void
     */
    public function testCleanupOnlyRemovesEmptyManagedFolders(): void
    {
        $this->link();
        $layout = $this->fetchTable('Spaces')->get(self::PROJECT)->stages;
        $dgd = '/Projects/Building/02_DGD';
        $pzi = '/Projects/Building/03_PZI';
        $this->tree[$dgd] = ['01_WIP' => null, '02_SHARED' => null, '03_PUBLISHED' => null, '04_ARCHIVE' => null];
        $this->tree[$dgd . '/01_WIP'] = ['ARC' => null];
        $this->tree[$dgd . '/01_WIP/ARC'] = [];
        $this->tree[$dgd . '/02_SHARED'] = [];
        $this->tree[$dgd . '/03_PUBLISHED'] = [];
        $this->tree[$dgd . '/04_ARCHIVE'] = [];
        $this->tree[$pzi . '/02_SHARED/STR'] = [];
        $this->tree[$pzi . '/02_SHARED/MEC'] = ['.hidden' => 1];
        $this->tree[$pzi . '/02_SHARED/ELE'] = ['Custom' => null];
        $this->post('/projects/setup/' . self::PROJECT, [
            'version' => hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR)),
            'stages' => ['PZI' => 'PZI', 'DGD' => '0'],
            'disciplines' => ['PZI' => ['ARC'], 'DGD' => ['ARC']],
        ]);
        $this->assertRedirect(['controller' => 'Documents', 'action' => 'index', self::PROJECT]);
        $this->assertSame([
            $dgd . '/01_WIP/ARC', $dgd . '/01_WIP', $dgd . '/02_SHARED',
            $dgd . '/03_PUBLISHED', $pzi . '/02_SHARED/STR',
        ], $this->deleted);
        $this->assertSame(['Frame.ifc' => 4], $this->tree[self::ROOT . '/STR']);
        $this->assertSame(['PZI'], array_keys($this->fetchTable('Spaces')->get(self::PROJECT)->stages));
    }

    /**
     * @return void
     */
    public function testLegacyLayoutAndInvalidSelection(): void
    {
        $old = StageLayout::read(['DGD' => '02_DGD']);
        $this->assertSame(['ARC', 'STR', 'MEC', 'ELE'], $old['DGD']['disciplines']);
        $this->expectException(StorageException::class);
        StageLayout::select($old, [], ['DGD' => ['../ARC']]);
    }

    public function testStageSettingsSurviveDisabling(): void
    {
        $this->link();
        $spaces = $this->fetchTable('Spaces');
        $space = $spaces->get(self::PROJECT);
        $layout = $space->stages;
        $layout['PZI']['exports'] = ['ARC/05_EXPORT'];
        $layout['PZI']['excluded'] = ['GEO'];
        $spaces->updateAll(['stages' => $layout], ['project_id' => self::PROJECT]);
        $selection = array_column($layout, 'disciplines');
        $disciplines = array_combine(array_keys($layout), $selection);
        StorageProvider::run(COMPANY_FIRST, function ($fs) use ($spaces, $disciplines, $layout): void {
            $register = new Register($fs, new Location(COMPANY_FIRST));
            $register->updateStages($spaces->get(self::PROJECT), ['PZI' => '0'], $disciplines);
            $this->assertArrayNotHasKey('PZI', $spaces->get(self::PROJECT)->stages);
            $register->updateStages($spaces->get(self::PROJECT), ['PZI' => 'PZI'], $disciplines);
            $this->assertEquals($layout['PZI'], $spaces->get(self::PROJECT)->stages['PZI']);
        });
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->post('/revisions/release/' . self::PROJECT . '/' . $revision->id . '/shared');
        $this->post('/projects/setup/' . self::PROJECT, [
            'version' => hash('sha256', json_encode($spaces->get(self::PROJECT)->stages, JSON_THROW_ON_ERROR)),
            'stages' => ['PZI' => '0'], 'disciplines' => $disciplines,
        ]);
        $this->assertArrayHasKey('PZI', $spaces->get(self::PROJECT)->stages);
    }

    public function testLocationRecoveryAndInvalidPlan(): void
    {
        $this->link();
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $old = (new Location(COMPANY_FIRST))->server() . '/Projects/Building';
        $spaces = $this->fetchTable('Spaces');
        $key = $spaces->get(self::PROJECT)->location_key;
        $this->storage(['root' => '/New']);
        $this->tree['/New/Building/_CDE_STORAGE'] = [];
        $this->tree['/New/Building/03_PZI/01_WIP'] = [];
        $this->tree['/New/Building/02_DGD/01_WIP'] = [];
        // No project matches the new root, so existing grants must stay untouched.
        try {
            (new SyncPlan())->company(COMPANY_FIRST);
            $this->fail('A company-wide mismatch must not produce a plan.');
        } catch (StorageException $e) {
            $this->assertSame(__('Check the project folder configuration.'), $e->getMessage());
        }
        // With another valid project, only the mismatched one loses its grants.
        $other = $spaces->newEmptyEntity();
        $other->patch([
            'project_id' => self::OTHER, 'folder' => 'Other', 'stages' => $spaces->get(self::PROJECT)->stages,
            'location_key' => (new Location(COMPANY_FIRST))->key('Other'),
        ]);
        $spaces->saveOrFail($other);
        $plan = array_column((new SyncPlan())->company(COMPANY_FIRST)['projects'], null, 'id');
        $this->assertArrayNotHasKey('invalid', $plan[self::OTHER]);
        $project = $plan[self::PROJECT];
        $this->assertFalse($project['enabled']);
        $this->assertTrue($project['invalid']);
        $this->assertSame([], (array)$project['groups']);
        $command = new RelocateCommand();
        $io = $this->createStub(ConsoleIo::class);
        $names = ['project', 'previous'];
        $this->assertSame(1, $command->execute(new Arguments([self::PROJECT, 'bad'], [], $names), $io));
        $this->assertSame(0, $command->execute(new Arguments([self::PROJECT, $old], [], $names), $io));
        $this->assertSame($key, $spaces->get(self::PROJECT)->location_key);
        $args = new Arguments([self::PROJECT, $old], ['apply' => true], $names);
        $new = '/New/Building/' . $revision->storage_path;
        $this->contents[$new] = 'oops';
        $this->assertSame(1, $command->execute($args, $io));
        $this->assertSame($key, $spaces->get(self::PROJECT)->location_key);
        $this->contents[$new] = 'data';
        $this->assertSame(0, $command->execute($args, $io));
        $space = $spaces->get(self::PROJECT);
        $this->assertSame('/New/Building', (new Location(COMPANY_FIRST))->project($space));
        $this->assertFalse($space->smb_sync);
        $this->assertTrue($space->scan_requested);
    }

    public function testCompanyRootsMustBeDisjoint(): void
    {
        $this->storage(['root' => '/projects-partner'], self::OTHER);
        $this->assertSame('/Projects', (new Location(COMPANY_FIRST))->root);
        $this->storage(['root' => '/projects/Partner/_p{{year}}'], self::OTHER);
        try {
            new Location(COMPANY_FIRST);
            $this->fail('A nested folder on the same server must be refused.');
        } catch (StorageException) {
            // The same path on another server is another folder.
            $this->storage(['url' => 'https://partner.example.test'], self::OTHER);
        }
        $this->assertSame('/Projects', (new Location(COMPANY_FIRST))->root);
    }
}
