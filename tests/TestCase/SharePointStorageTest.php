<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use App\Lib\Storage\FileExistsException;
use App\Lib\Storage\PathNotFoundException;
use App\Lib\Storage\SharePointStorage;
use App\Lib\Storage\StorageInterface;
use App\Lib\Storage\StorageItem;
use App\Lib\Storage\StorageProvider;
use App\Lib\Storage\StorageSettings;
use App\Lib\StorageException;
use Cake\TestSuite\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/** Microsoft Graph requests, temporary addresses and refused responses. */
class SharePointStorageTest extends TestCase
{
    private const string GRAPH = 'https://graph.microsoft.com/v1.0';

    private const string UPLOAD = 'https://transfer.example.test/up?tempauth=never-log-this';

    private StorageSettings $settings;
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = new StorageSettings(
            'sharepoint',
            'https://firma.sharepoint.com/sites/Projekti%202026/',
            'app-id',
            'never-log-this',
            'firma.onmicrosoft.com',
        );
    }

    public function testSettings(): void
    {
        $this->assertInstanceOf(SharePointStorage::class, StorageProvider::create($this->settings));
        $this->assertSame('https://firma.sharepoint.com/sites/Projekti%202026', $this->settings->server());
        $incomplete = [
            new StorageSettings('sharepoint', 'https://firma.sharepoint.com', 'app-id', 'secret', 'firma/../other'),
            new StorageSettings('sharepoint', 'https://firma.sharepoint.com', '', 'secret', 'tenant'),
            new StorageSettings('sharepoint', 'http://firma.sharepoint.com', 'app-id', 'secret', 'tenant'),
        ];
        foreach ($incomplete as $settings) {
            try {
                StorageProvider::create($settings);
                $this->fail('Incomplete settings must be refused.');
            } catch (StorageException $e) {
                $this->assertSame(__('Check the SharePoint site URL, tenant, application ID and secret.'), $e->getMessage());
            }
        }
    }

    public function testListingReadsEveryPageAndEncodesPaths(): void
    {
        $next = self::GRAPH . '/drives/b!1/root:/Faza%201%20%23%25:/children?$skiptoken=x';
        $items = $this->graph([
            ['value' => [$this->file('A.pdf'), ['package' => ['type' => 'oneNote']] + $this->folder('Zvezek')],
                '@odata.nextLink' => $next],
            ['value' => [$this->folder('2026'), $this->file('.hidden')]],
        ], static fn(StorageInterface $fs) => iterator_to_array($fs->listing('/Dokumenti/Faza 1 #%'), false));
        $this->assertEquals([
            new StorageItem('A.pdf', '/Dokumenti/Faza 1 #%/A.pdf', false, 4, 500),
            new StorageItem('2026', '/Dokumenti/Faza 1 #%/2026', true, null, 500),
        ], $items);
        $this->assertSame(self::GRAPH . '/sites/firma.sharepoint.com:/sites/Projekti%202026', $this->requests[1][1]);
        $path = '/drives/b!1/root:/Faza%201%20%23%25:/children?';
        $this->assertStringStartsWith(self::GRAPH . $path, $this->requests[3][1]);
        $this->assertSame($next, $this->requests[4][1]);
    }

    /**
     * A scan must fail instead of taking a broken response for deleted files.
     */
    public function testBrokenListingIsRefused(): void
    {
        $answers = [
            'no list' => [['error' => 'x']],
            'foreign next page' => [['value' => [], '@odata.nextLink' => 'https://evil.example.test/v1.0/x']],
            'repeated page' => [
                ['value' => [], '@odata.nextLink' => self::GRAPH . '/x'],
                ['value' => [], '@odata.nextLink' => self::GRAPH . '/x'],
            ],
            'repeated name' => [['value' => [$this->file('A.pdf'), $this->file('A.pdf')]]],
            'path as name' => [['value' => [$this->file('B/A.pdf')]]],
            'no entry' => [['value' => ['A.pdf']]],
            'no type' => [['value' => [['id' => '1', 'name' => 'A.pdf']]]],
        ];
        foreach ($answers as $name => $pages) {
            try {
                $this->graph($pages, fn($fs) => iterator_to_array($fs->listing('/Dokumenti/P'), false));
                $this->fail('Accepted: ' . $name);
            } catch (StorageException $e) {
                $this->assertStringContainsString('SharePoint', $e->getMessage(), $name);
            }
        }
        // A renamed library is a wrong setting, not an empty folder.
        try {
            $this->graph([], static fn($fs) => iterator_to_array($fs->listing('/Other/P'), false));
            $this->fail('Accepted a missing library.');
        } catch (StorageException $e) {
            $this->assertNotInstanceOf(PathNotFoundException::class, $e);
        }
    }

    public function testRefusalsHaveCommonExceptions(): void
    {
        $cases = [
            [404, PathNotFoundException::class], [401, StorageException::class], [403, StorageException::class],
            [412, StorageException::class], [423, StorageException::class], [507, StorageException::class],
            [500, StorageException::class], [409, StorageException::class], [429, StorageException::class],
        ];
        foreach ($cases as [$status, $class]) {
            try {
                // A throttled request is repeated twice.
                $answers = array_fill(0, $status === 429 ? 3 : 1, $status);
                $this->graph($answers, static fn(StorageInterface $fs) => $fs->metadata('/Dokumenti/A.pdf'));
                $this->fail('Accepted status ' . $status);
            } catch (StorageException $e) {
                $this->assertSame($class, $e::class, (string)$status);
                $this->assertStringNotContainsString('never-log-this', (string)$e);
            }
        }
        $this->requests = [];
        $http = new MockHttpClient(new MockResponse('{"error":"invalid_client"}', ['http_code' => 401]));
        try {
            (new SharePointStorage($this->settings, $http))->run(static fn($fs) => $fs->metadata('/Dokumenti/A.pdf'));
            $this->fail('Accepted a refused sign-in.');
        } catch (StorageException $e) {
            $message = __('SharePoint sign-in failed. Check the tenant, application ID and secret.');
            $this->assertSame($message, $e->getMessage());
        }
    }

    public function testShortPauseIsRespected(): void
    {
        $pause = new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After: 0']]);
        $read = static fn(StorageInterface $fs) => $fs->metadata('/Dokumenti/A.pdf');
        $this->assertSame([4, 500], $this->graph([$pause, clone $pause, $this->file('A.pdf')], $read));
        $long = new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After: 120']]);
        $this->expectException(StorageException::class);
        $this->graph([$long], $read);
    }

    public function testLargeUploadIsSentInParts(): void
    {
        $size = 32 * 327680 + 5;
        $this->graph([
            $this->folder('P'), 404, ['uploadUrl' => self::UPLOAD], 202, 201,
        ], fn(StorageInterface $fs) => $this->upload($fs, $size));
        [$session, $first, $last] = array_slice($this->requests, -3);
        $this->assertStringEndsWith('/drives/b!1/items/ID-P:/A.pdf:/createUploadSession', $session[1]);
        $this->assertSame('{"item":{"@microsoft.graph.conflictBehavior":"fail"}}', $session[2]['body']);
        $ranges = array_map(fn($request) => $request[2]['normalized_headers']['content-range'][0], [$first, $last]);
        $this->assertSame([
            'Content-Range: bytes 0-10485759/10485765', 'Content-Range: bytes 10485760-10485764/10485765',
        ], $ranges);
    }

    /**
     * Another user can take the name during the transfer. Graph reports it after the last part.
     */
    public function testLateConflictCancelsUpload(): void
    {
        try {
            $this->graph([
                $this->folder('P'), 404, ['uploadUrl' => self::UPLOAD], 409, 204,
            ], fn(StorageInterface $fs) => $this->upload($fs, 4));
            $this->fail('Accepted a taken name.');
        } catch (FileExistsException) {
            $this->assertSame(['DELETE', self::UPLOAD], array_slice(end($this->requests), 0, 2));
        }
        $this->expectException(FileExistsException::class);
        $this->graph([$this->folder('P'), $this->file('A.pdf')], fn($fs) => $this->upload($fs, 4));
    }

    /**
     * The temporary addresses work as a password, so they must not reach a log or the screen.
     */
    public function testTemporaryAddressStaysSecret(): void
    {
        $redirect = fn(string $url) => new MockResponse('', [
            'http_code' => 302, 'response_headers' => ['Location: ' . $url],
        ]);
        $download = static function (StorageInterface $fs): void {
            try {
                $fs->download('/Dokumenti/A.pdf', 4, null);
            } catch (TransportExceptionInterface $e) {
                self::assertStringNotContainsString('never-log-this', (string)$e);

                throw $e;
            }
        };
        $failures = [
            [$redirect(self::UPLOAD), new MockResponse('', ['error' => 'Timeout for ' . self::UPLOAD])],
            [$redirect(self::UPLOAD), 503, 503, 503], [$redirect(self::UPLOAD), 403],
            [$redirect(self::UPLOAD), new MockResponse('dat')], [$redirect('http://transfer.example.test/x')],
            [new MockResponse('data')],
        ];
        foreach ($failures as $index => $answers) {
            try {
                $this->graph([$this->file('A.pdf'), ...$answers], $download);
                $this->fail('Accepted failure ' . $index);
            } catch (StorageException $e) {
                $this->assertStringNotContainsString('never-log-this', (string)$e);
            }
        }
    }

    public function testFilesStayInTheirLibraryAndFoldersKeepContent(): void
    {
        // The folder check finds a notebook, which a listing leaves out.
        $notebook = ['package' => ['type' => 'oneNote']] + $this->folder('Zvezek');
        $remove = static fn(StorageInterface $fs) => $fs->removeEmptyFolder('/Dokumenti/P');
        $this->graph([$this->folder('P'), ['value' => [$notebook]]], $remove);
        $this->graph([$this->file('P')], $remove);
        $this->graph([404], $remove);
        $this->graph([$this->folder('P'), ['value' => []], 204], $remove);
        $this->assertSame(['DELETE', self::GRAPH . '/drives/b!1/items/ID-P'], array_slice(end($this->requests), 0, 2));
        $this->expectExceptionMessage(__('SharePoint cannot move files between libraries.'));
        $this->graph(
            [$this->file('A.pdf'), $this->folder('P')],
            static fn(StorageInterface $fs) => $fs->moveFile('/Dokumenti/A.pdf', '/Arhiv/P', 4, 500),
        );
    }

    private function upload(StorageInterface $fs, int $size): void
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, str_repeat('x', $size));
        rewind($stream);
        $fs->uploadStream('/Dokumenti/P', 'A.pdf', $stream);
        fclose($stream);
    }

    private function file(string $name): array
    {
        return ['id' => 'ID-1', 'name' => $name, 'size' => 4, 'file' => [], 'lastModifiedDateTime' => '1970-01-01T00:08:20Z'];
    }

    private function folder(string $name): array
    {
        return ['id' => 'ID-' . $name, 'name' => $name, 'folder' => [], 'lastModifiedDateTime' => '1970-01-01T00:08:20Z'];
    }

    /**
     * Sign in, find the site and its libraries, then answer in order with a status, data or a prepared response.
     */
    private function graph(array $answers, callable $operation): mixed
    {
        $this->requests = [];
        array_unshift(
            $answers,
            ['access_token' => 'token', 'expires_in' => 3599],
            ['id' => 'firma.sharepoint.com,1,2'],
            ['value' => [['id' => 'b!1', 'name' => 'Dokumenti'], ['id' => 'b!2', 'name' => 'Arhiv']]],
        );
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->requests[] = [$method, $url, $options];
            $token = str_starts_with($url, self::GRAPH) ? ['Authorization: Bearer token'] : null;
            $this->assertSame($token, $options['normalized_headers']['authorization'] ?? null);
            $answer = array_shift($answers) ?? $this->fail('Unexpected request: ' . $method . ' ' . $url);

            return match (true) {
                $answer instanceof MockResponse => $answer,
                is_int($answer) => new MockResponse('{}', ['http_code' => $answer]),
                default => new MockResponse(json_encode($answer, JSON_THROW_ON_ERROR)),
            };
        });
        $result = (new SharePointStorage($this->settings, $http))->run($operation);
        $this->assertSame([], $answers);

        return $result;
    }
}
