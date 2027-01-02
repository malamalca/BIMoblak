<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Command\VerifyCommand;
use App\Lib\Location;
use App\Lib\Register;
use App\Lib\Storage\StorageProvider;
use App\Lib\Storage\StorageSettings;
use App\Mcp\Exception\ToolException;
use App\Mcp\McpContext;
use App\Mcp\ToolRegistry;
use Cake\Cache\Cache;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\TestSuite\EmailTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Dom\HTMLDocument;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use ZipArchive;

/** A linked project on a simulated File Station. No test connects to a NAS. */
abstract class CdeTestCase extends TestCase
{
    use DropboxServerTrait;
    use EmailTrait;
    use GoogleDriveServerTrait;
    use IntegrationTestTrait;
    use NextcloudServerTrait;
    use S3ServerTrait;
    use SharePointServerTrait;

    protected const PROJECT = '4dd53305-9715-4be4-b169-20defe113d2b';
    protected const OTHER = '4dd53305-9715-4be4-b169-20defe113d2a';
    protected const ROOT = '/Projects/Building/03_PZI/01_WIP';
    protected const TRASH = '/Projects/Building/_CDE_STORAGE/_TRASH/03_PZI';
    protected const URL = '/documents/';

    protected array $fixtures = ['app.Companies', 'app.Users', 'app.Projects', 'app.ProjectsUsers'];
    protected array $tree = [];
    protected array $created = [];
    protected array $deleted = [];
    protected array $config;
    protected array $contents = [];
    protected array $listed = [];
    protected int $downloads = 0;
    protected array $httpErrors = [];
    protected array $outages = [];
    protected int $existsCode = 1805;
    protected int $mtime = 500;
    protected array $modified = [];
    protected string $multipart = '';
    protected string $provider = 'synology';
    protected ?string $image = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::clear('cde_index');
        $this->config = (array)Configure::read('Cde');
        Configure::write('Cde', [
            'stableSeconds' => 60, 'extensions' => ['pdf'], 'maxUploadBytes' => 1024, 'retryDelay' => 0,
        ]);
        Configure::write('GoogleDrive', ['clientId' => 'drive-client', 'clientSecret' => 'drive-secret']);
        $this->storage(['provider' => $this->provider]);
        $this->tree = [
            '/Projects' => ['Building' => null, 'README.pdf' => 10],
            '/Projects/Building' => [],
            self::ROOT => ['ARC' => null, 'STR' => null, 'draft.tmp' => 5, '~pending.pdf' => 8],
            self::ROOT . '/ARC' => ['Plan.pdf' => 4, 'Models' => null],
            self::ROOT . '/ARC/Models' => ['House.ifc' => 4],
            self::ROOT . '/STR' => ['Frame.ifc' => 4],
            '/Projects/Building/02_DGD/01_WIP' => ['Other.pdf' => 4],
            '/Projects/Building/02_DGD/02_SHARED' => [],
            '/Projects/Building/03_PZI/02_SHARED' => [],
        ];
        $this->enableSecurityToken();
        $this->enableCsrfToken('bimoblak_csrf');
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        $this->fetchTable('Handovers')->deleteAll(['project_id' => self::PROJECT]);
        $this->fetchTable('StageLinks')->deleteAll(['project_id' => self::PROJECT]);
        $this->fetchTable('Notifications')->deleteAll(['id >' => 0]);
        $this->fetchTable('ActivityLogs')->deleteAll(['id >' => 0]);
        $this->fetchTable('ReviewEvents')->deleteAll(['id >' => 0]);
        $this->fetchTable('Revisions')->deleteAll(['number >' => 0]);
        $this->fetchTable('Documents')->deleteAll(['project_id' => self::PROJECT]);
        $this->fetchTable('Entries')->deleteAll(['project_id' => self::PROJECT]);
        $this->fetchTable('SynologyAccounts')->deleteAll(['company_id' => COMPANY_FIRST]);
        $this->fetchTable('Spaces')->deleteAll(['project_id IN' => [self::PROJECT, self::OTHER]]);
        $this->fetchTable('CompanyStorages')->deleteAll(['company_id IN' => [COMPANY_FIRST, self::OTHER]]);
        Configure::write('Cde', $this->config);
        parent::tearDown();
    }

    /**
     * Save the storage settings of a company. A provider also selects the simulated server.
     */
    protected function storage(array $changes = [], string $company = COMPANY_FIRST): StorageSettings
    {
        /** @var \App\Model\Table\CompanyStoragesTable $table */
        $table = $this->fetchTable('CompanyStorages');
        $provider = $changes['provider'] ?? null;
        $saved = $table->settings($company);
        $values = $saved && ($provider ?? $saved->provider) === $saved->provider ? [
            'provider' => $saved->provider, 'url' => $saved->url, 'account' => $saved->account,
            'password' => $saved->password, 'tenant' => $saved->tenant, 'root' => $saved->root,
        ] : self::defaults($provider ?? $this->provider);
        $settings = new StorageSettings(...array_merge($values, $changes));
        $table->store($company, $settings);
        if ($provider !== null) {
            Configure::write('Cde.http', new MockHttpClient($this->responder($provider)));
        }

        return $settings;
    }

    /**
     * @return array<string, string>
     */
    protected static function defaults(string $provider): array
    {
        if ($provider === 'googledrive') {
            return [
                'provider' => $provider, 'url' => '', 'tenant' => 'my/drive-root', 'account' => 'drive-client',
                'password' => 'drive-refresh', 'root' => '/Projects',
            ];
        }
        if ($provider === 's3') {
            return [
                'provider' => 's3', 'url' => 'https://s3.example.test:9000', 'tenant' => 'auto/bimoblak',
                'account' => 'test', 'password' => 's3-secret', 'root' => '/Projects',
            ];
        }
        $connection = $provider === 'dropbox'
            ? ['url' => '', 'account' => 'testappkey', 'password' => 'refresh-token', 'tenant' => '42']
            : ['url' => 'https://nas.example.test:5001', 'account' => 'test', 'password' => 'test'];

        $tenant = $provider === 'sharepoint' ? 'tenant-id' : '';

        return $connection + compact('provider', 'tenant') + ['root' => '/Projects'];
    }

    /**
     * The simulated servers share one file tree.
     */
    protected function responder(string $provider): callable
    {
        return match ($provider) {
            'nextcloud' => $this->respondDav(...),
            'sharepoint' => $this->respondGraph(...),
            'dropbox' => $this->respondDropbox(...),
            'googledrive' => $this->respondGoogleDrive(...),
            's3' => $this->respondS3(...),
            default => $this->respond(...),
        };
    }

    /**
     * Validate the actual HTTP body without connecting to a NAS.
     */
    protected function respond(string $method, string $url, array $options): MockResponse
    {
        $this->assertSame('POST', $method);
        $this->assertStringNotContainsString('?', $url);
        $body = $options['body'];
        if (is_callable($body)) {
            // DSM can reject multipart requests before reading the form fields.
            if (($options['normalized_headers']['cookie'] ?? []) !== ['Cookie: id=session-id']) {
                return new MockResponse('{"success":false,"error":{"code":119}}');
            }
            $this->multipart = '';
            while (($chunk = $body(8192)) !== '') {
                $this->multipart .= $chunk;
            }

            preg_match('/name="path"\r\n\r\n([^\r]+)/', $this->multipart, $folder);
            preg_match('/filename="([^"]+)"[^\r]*\r\n.*?\r\n\r\n(.*?)\r\n--/s', $this->multipart, $file);
            $path = $folder[1] . '/' . $file[1];
            if (isset($this->contents[$path]) && !str_contains($this->multipart, 'name="overwrite"')) {
                return new MockResponse('{"success":false,"error":{"code":' . $this->existsCode . '}}');
            }
            $this->contents[$path] = $file[2];
            $this->tree[$folder[1]][$file[1]] = strlen($file[2]);

            return new MockResponse('{"success":true}');
        }
        $this->assertArrayNotHasKey('cookie', $options['normalized_headers']);
        parse_str($body, $params);
        $data = [];
        if ($params['method'] !== 'login') {
            $this->assertSame('session-id', $params['_sid']);
        }
        switch ($params['method']) {
            case 'login':
                $data['sid'] = 'session-id';
                break;
            case 'create':
                foreach (json_decode($params['folder_path']) as $i => $folder) {
                    if ($folder === '/Projects') {
                        $this->assertSame('false', $params['force_parent']);
                        $this->tree[$folder . '/' . json_decode($params['name'])[$i]] = [];
                    }
                    $this->created[] = $folder . '/' . json_decode($params['name'])[$i];
                    if (preg_match('~/_CDE_(STORAGE|CHECK_)~', $folder)) {
                        $name = json_decode($params['name'])[$i];
                        $this->tree[$folder][$name] = null;
                        $this->tree[$folder . '/' . $name] ??= [];
                    }
                }
                break;
            case 'start':
                $this->assertSame('SYNO.FileStation.CopyMove', $params['api']);
                $this->assertSame('3', $params['version']);
                $this->assertSame('true', $params['remove_src']);
                $this->assertArrayNotHasKey('overwrite', $params);
                $source = json_decode($params['path'])[0];
                $destination = json_decode($params['dest_folder_path']);
                $name = basename($source);
                $this->assertArrayHasKey($destination, $this->tree);
                if (isset($this->contents[$destination . '/' . $name])) {
                    return new MockResponse('{"success":false,"error":{"code":' .
                        ($this->existsCode === 414 ? 414 : 1003) . '}}');
                }
                $this->assertArrayNotHasKey($name, $this->tree[$destination]);
                $this->tree[$destination][$name] = $this->tree[dirname($source)][$name];
                unset($this->tree[dirname($source)][$name]);
                if (isset($this->contents[$source])) {
                    $this->contents[$destination . '/' . $name] = $this->contents[$source];
                    unset($this->contents[$source]);
                }
                $data['taskid'] = 'move-task';
                break;
            case 'status':
                $this->assertSame('move-task', json_decode($params['taskid']));
                $data['finished'] = true;
                break;
            case 'delete':
                $this->assertSame('SYNO.FileStation.Delete', $params['api']);
                $this->assertSame('false', $params['recursive']);
                $paths = json_decode($params['path']);
                $this->assertCount(1, $paths);
                $path = $paths[0];
                if (isset($this->contents[$path])) {
                    $this->assertStringContainsString('/_CDE_STORAGE/_STAGING/', $path);
                } else {
                    $this->assertSame([], $this->tree[$path]);
                    if (!str_contains($path, '/_CDE_STORAGE/_STAGING/')) {
                        $this->deleted[] = $path;
                    }
                }
                unset($this->tree[$path], $this->tree[dirname($path)][basename($path)], $this->contents[$path]);
                break;
            case 'list':
            case 'getinfo':
                $path = isset($params['path']) ? json_decode($params['path'])[0] : null;
                $folder = $path ? dirname($path) : json_decode($params['folder_path']);
                $this->listed[] = $folder;
                if (!isset($this->tree[$folder])) {
                    return new MockResponse('{"success":false,"error":{"code":408}}');
                }
                $files = [];
                foreach ($this->tree[$folder] as $name => $size) {
                    if ($path && $path !== $folder . '/' . $name) {
                        continue;
                    }
                    $files[] = [
                        'name' => (string)$name, 'path' => $folder . '/' . $name, 'isdir' => $size === null,
                        'additional' => [
                            'size' => $size,
                            'time' => ['mtime' => $this->modified[$folder . '/' . $name] ?? $this->mtime],
                        ],
                    ];
                }
                $offset = (int)($params['offset'] ?? 0);
                $data = ['offset' => $offset, 'total' => count($files), 'files' => array_slice($files, $offset, 2)];
                break;
            case 'download':
                $this->downloads++;
                $path = json_decode($params['path'])[0];
                if (in_array($path, $this->outages, true)) {
                    return new MockResponse('', ['error' => 'Connection timed out']);
                }

                if (in_array($path, $this->httpErrors, true)) {
                    return new MockResponse('', ['http_code' => 503]);
                }

                return new MockResponse($this->contents[$path] ?? 'data', [
                    'response_headers' => ['Content-Disposition: attachment'],
                ]);
            case 'logout':
                break;
            default:
                $this->fail('Unexpected operation');
        }

        return new MockResponse(json_encode(['success' => true, 'data' => $data], JSON_THROW_ON_ERROR));
    }

    /**
     * @return void
     */
    protected function login(string $id): void
    {
        $this->session(['Auth' => $this->fetchTable('Users')->get($id)]);
    }

    /**
     * @return void
     */
    protected function link(): void
    {
        $this->login(USER_ADMIN);
        $this->post('/projects/setup/' . self::PROJECT, ['folder' => 'Building', 'stages' => ['PZI', 'DGD']]);
        $this->assertRedirect();
        if (in_array($this->provider, ['s3', 'googledrive'], true)) {
            // These providers check for an existing folder before attempting to create it.
            $this->assertArrayHasKey('Plan.pdf', $this->tree[self::ROOT . '/ARC']);
            $this->assertNotContains(self::ROOT . '/ARC', $this->created);
        } else {
            $this->assertContains(self::ROOT . '/ARC', $this->created);
        }
        $this->assertContains('/Projects/Building/_CDE_STORAGE', $this->created);
        $this->assertNotContains(self::ROOT . '/ARC/05_EXPORT', $this->created);
        $this->assertNotContains('/Projects/Building/02_DGD/04_ARCHIVE', $this->created);
    }

    /**
     * @return int
     */
    protected function scan(int $now): int
    {
        $space = $this->fetchTable('Spaces')->get(self::PROJECT);

        return StorageProvider::run(
            COMPANY_FIRST,
            fn($fs) => (new Register($fs, new Location(COMPANY_FIRST)))->scan($space, $now),
        );
    }

    /**
     * Queue a check in the portal and process the queue as the timer does.
     */
    protected function verify(): void
    {
        $this->post('/projects/verify/' . self::PROJECT);
        $this->assertRedirect();
        $spaces = $this->fetchTable('Spaces');
        $this->assertTrue($spaces->get(self::PROJECT)->verify_requested);
        $args = new Arguments([], ['requested' => true], ['project']);
        (new VerifyCommand())->execute($args, $this->createStub(ConsoleIo::class));
        $this->assertFalse($spaces->get(self::PROJECT)->verify_requested);
    }

    protected function linkLegacy(): void
    {
        $this->link();
        $spaces = $this->fetchTable('Spaces');
        $stages = $spaces->get(self::PROJECT)->stages;
        foreach (array_keys($stages) as $code) {
            unset($stages[$code]['exports']);
        }
        $spaces->updateAll(['stages' => $stages], ['project_id' => self::PROJECT]);
    }

    protected function workingPage(string $url, array $expected): HTMLDocument
    {
        $this->get($url);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $paths = [];
        foreach ($page->querySelectorAll('table.working tbody a.file') as $link) {
            $paths[] = $link->getAttribute('title');
        }
        $this->assertSame($expected, $paths);

        return $page;
    }

    protected function assertFileLinks(array $expected): HTMLDocument
    {
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('td a.file[href*="/preview/"]'));
        $this->assertNull($page->querySelector('td a.file .open-label'));
        $this->assertCount(count($expected), $page->querySelectorAll('.revision-button > a'));
        foreach ($expected as [$revision, $states]) {
            $href = '/reviews/review/' . self::PROJECT . '/' . $revision->id;
            $link = $page->querySelector('.revision-button > a[href$="' . $href . '"]');
            $this->assertNotNull($link);
            $number = sprintf('R%02d', $revision->number);
            $this->assertNull($link->querySelector('svg use[href="#review"]'));
            $this->assertSame($number, trim($link->querySelector('.open-label')->textContent));
            $this->assertStringStartsWith(__('Review {0}', $number), $link->getAttribute('aria-label'));
            $status = $link->parentElement->querySelector('button.revision-status');
            $this->assertNotNull($status);
            $this->assertSame('', trim($status->textContent));
            $label = count($states) === 2 ? __('Shared and published') : __($states[0]);
            $this->assertFalse($status->hasAttribute('title'));
            $this->assertSame($number . ' · ' . $label, $status->getAttribute('aria-label'));
            $detail = $page->getElementById($status->getAttribute('popovertarget'));
            $this->assertNotNull($detail);
            $this->assertSame('auto', $detail->getAttribute('popover'));
            $this->assertSame($detail->id, $status->getAttribute('aria-describedby'));
            $this->assertSame($number . ' · ' . $label, $detail->querySelector('strong')->textContent);
            $this->assertSame($link->getAttribute('href'), $detail->querySelector('a')->getAttribute('href'));
            $this->assertStringContainsString(__('Submitted'), $detail->textContent);
            $this->assertNotNull($detail->querySelector('.revision-events time'));
            $this->assertStringContainsString($label, $link->getAttribute('aria-label'));
            $symbol = match ($states) {
                ['In review'] => '#lens',
                ['Shared'] => '#revision-shared',
                ['Published'] => '#revision-published',
                ['Shared', 'Published'] => '#revision-shared-published',
                ['Archived'] => '#revision-archive',
            };
            $this->assertSame($symbol, $status->querySelector('svg use')->getAttribute('href'));
            $this->assertCount(1, $link->parentElement->querySelectorAll('.handover-empty, .handover-icon'));
        }

        return $page;
    }

    protected function bcfFiles(string $url): array
    {
        $this->get($url);
        $this->assertResponseOk();
        $this->assertContentType('application/zip');
        $file = tempnam(TMP, 'bcf');
        $zip = new ZipArchive();
        try {
            file_put_contents($file, (string)$this->_response->getBody());
            $this->assertTrue($zip->open($file));
            $files = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
            }
            $zip->close();

            return $files;
        } finally {
            unlink($file);
        }
    }

    protected function assertRevisionRows(array $ids, bool $register = false): void
    {
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $rows = $page->querySelectorAll('table.document-register tbody tr');
        $this->assertCount(count($ids), $rows);
        $this->assertCount(1, $page->querySelectorAll('#file-actions[popover]'));
        foreach ($rows as $i => $row) {
            $review = '/review/' . self::PROJECT . '/' . $ids[$i];
            $target = $register ? '/preview-revision/' . self::PROJECT . '/' . $ids[$i] : $review;
            $href = $row->querySelector('a.file')->getAttribute('href');
            $this->assertStringEndsWith($target, parse_url($href, PHP_URL_PATH));
            $this->assertStringEndsWith($review, $row->querySelector('.revision-states a')->getAttribute('href'));
            $this->assertNotNull($row->querySelector('.row-tools a[href*="/document/"]'));
            $this->assertNotNull($row->querySelector('button[data-row-actions]'));
            $this->assertNotNull($row->querySelector('template'));
            $this->assertResponseContains('/snapshot/' . self::PROJECT . '/' . $ids[$i]);
        }
        $this->assertResponseNotContains('/preview/');
        $this->assertResponseNotContains('/submit/');
    }

    protected function assertReviewLayout(string $format): void
    {
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $grid = $page->querySelector('.file-preview > .review-grid:first-child');
        $this->assertNotNull($grid);
        $footer = $grid->querySelector(".review-preview:first-child > .$format-reader:first-child ~ .preview-footer");
        $this->assertNotNull($footer);
        $this->assertNotNull($footer->querySelector('a[href*="/snapshot/"]'));
        $this->assertNotNull($footer->querySelector('a[href*="/document/"]'));
        $this->assertNotNull($footer->querySelector('a[href*="tab=reviews"]'));
        $this->assertSame(
            __('Review {0}', 'R01'),
            trim($grid->querySelector('.review-panel h1 .open-label')->textContent),
        );
    }

    /**
     * Read the absolute link displayed by the portal, then request it on the test host.
     */
    protected function publicDownloadPath(string $document): string
    {
        $this->get($document);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $section = $page->querySelector('details.document-section#public-link');
        $this->assertNotNull($section);
        $this->assertFalse($section->hasAttribute('open'));
        $this->assertSame(__('Public link'), $section->querySelector('summary')->textContent);
        $url = $section->querySelector('#public-url')->getAttribute('value');
        $this->assertMatchesRegularExpression('~^https?://[^/]+/links/download/~', $url);

        return parse_url($url, PHP_URL_PATH);
    }

    protected function mcpContext(string $user = USER_ADMIN, string $scope = 'write'): McpContext
    {
        return new McpContext($this->fetchTable('Users')->get($user), $scope);
    }

    protected function cdeCall(string $name, array $args = [], string $user = USER_ADMIN, string $scope = 'write'): array
    {
        $context = $this->mcpContext($user, $scope);
        $tool = (new ToolRegistry())->get($name, $context);
        if (!in_array($name, ['list_cde_projects', 'create_cde_project'], true)) {
            $args += ['project_id' => self::PROJECT];
        }

        $content = $tool->run($args, $context);
        $this->image = $content[1]['data'] ?? null;

        return json_decode($content[0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }

    protected function denied(string $name, array $args, string $user = USER_ADMIN, string $scope = 'write'): void
    {
        try {
            $this->cdeCall($name, $args, $user, $scope);
            $this->fail("Expected refusal for $name");
        } catch (ToolException $e) {
            $this->assertNull($e->getPrevious(), $e->getPrevious()?->getMessage() ?? '');
        }
    }
}
