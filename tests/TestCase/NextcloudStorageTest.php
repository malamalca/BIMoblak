<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use App\Lib\Storage\FileExistsException;
use App\Lib\Storage\NextcloudStorage;
use App\Lib\Storage\PathNotFoundException;
use App\Lib\Storage\StorageInterface;
use App\Lib\Storage\StorageItem;
use App\Lib\Storage\StorageProvider;
use App\Lib\StorageException;
use Cake\Core\Configure;
use Cake\TestSuite\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** WebDAV requests and refused responses. */
class NextcloudStorageTest extends TestCase
{
    private array $config;
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = (array)Configure::read('Cde');
        Configure::write('Cde', [
            'provider' => 'nextcloud', 'url' => 'https://cloud.example.test/nextcloud/', 'account' => 'cde service',
            'password' => 'never-log-this',
        ]);
    }

    protected function tearDown(): void
    {
        Configure::write('Cde', $this->config);
        parent::tearDown();
    }

    public function testServerIdentifiesTheAccount(): void
    {
        $this->assertInstanceOf(NextcloudStorage::class, StorageProvider::create());
        $this->assertFalse(StorageProvider::supportsSmb());
        $server = 'https://cloud.example.test/nextcloud/remote.php/dav/files/cde%20service';
        $this->assertSame($server, StorageProvider::server());
        foreach (['url' => 'http://cloud.example.test', 'account' => '', 'password' => null] as $name => $value) {
            $saved = Configure::read('Cde.' . $name);
            Configure::write('Cde.' . $name, $value);
            try {
                StorageProvider::create();
                $this->fail('Incomplete settings must be refused.');
            } catch (StorageException $e) {
                $message = __('Check the Nextcloud HTTPS URL, account and app password.');
                $this->assertSame($message, $e->getMessage());
            }
            Configure::write('Cde.' . $name, $saved);
        }
    }

    public function testListingDecodesNamesAndSkipsHiddenEntries(): void
    {
        $xml = $this->xml([
            ['/P/Faza%201/', null], ['/P/Faza%201/Na%c4%8drt%20%231.pdf', 4], ['/P/Faza%201/ARC/', null],
            ['/P/Faza%201/.hidden', 1],
        ]);
        $items = $this->dav([$xml, $xml], static fn(StorageInterface $fs) => [
            iterator_to_array($fs->listing('/P/Faza 1'), false),
            iterator_to_array($fs->listing('/P/Faza 1', true), false),
        ]);
        $folder = new StorageItem('ARC', '/P/Faza 1/ARC', true, null, 500);
        $file = new StorageItem('Načrt #1.pdf', '/P/Faza 1/Načrt #1.pdf', false, 4, 500);
        $this->assertEquals([[$file, $folder], [$folder]], $items);
        $this->assertStringEndsWith('/cde%20service/P/Faza%201', $this->requests[0][1]);
    }

    /**
     * A scan must fail instead of taking a broken response for deleted files.
     */
    public function testBrokenListingIsRefused(): void
    {
        $responses = [
            'login page' => '<!DOCTYPE html><html><body>Login</body></html>',
            'cut' => substr($this->xml([['/P/', null], ['/P/A.pdf', 4]]), 0, -30),
            'empty' => $this->xml([]),
            'file' => $this->xml([['/P', 4]]),
            'other folder' => $this->xml([['/Q/', null]]),
            'foreign child' => $this->xml([['/P/', null], ['/Q/A.pdf', 4]]),
            'nested child' => $this->xml([['/P/', null], ['/P/A/B.pdf', 4]]),
            'repeated child' => $this->xml([['/P/', null], ['/P/A.pdf', 4], ['/P/A.pdf', 4]]),
            'no type' => str_replace('<d:resourcetype/>', '', $this->xml([['/P/', null], ['/P/A.pdf', 4]])),
        ];
        foreach ($responses as $name => $xml) {
            try {
                $this->dav([$xml], static fn(StorageInterface $fs) => iterator_to_array($fs->listing('/P'), false));
                $this->fail('Accepted: ' . $name);
            } catch (StorageException $e) {
                $this->assertStringContainsString('Nextcloud', $e->getMessage(), $name);
            }
        }
    }

    public function testRefusalsHaveCommonExceptions(): void
    {
        $cases = [
            [404, PathNotFoundException::class], [409, PathNotFoundException::class],
            [412, FileExistsException::class], [401, StorageException::class], [302, StorageException::class],
            [423, StorageException::class], [507, StorageException::class], [503, StorageException::class],
        ];
        foreach ($cases as [$status, $class]) {
            try {
                $this->dav([$status], static fn(StorageInterface $fs) => $fs->metadata('/P/A.pdf'));
                $this->fail('Accepted status ' . $status);
            } catch (StorageException $e) {
                $this->assertSame($class, $e::class, (string)$status);
                $this->assertStringNotContainsString('never-log-this', $e->getMessage());
            }
        }
    }

    public function testUploadNeverReplacesByDefault(): void
    {
        $upload = static function (StorageInterface $fs, bool $replace): void {
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, 'skipdata');
            fseek($stream, 4);
            $fs->uploadStream('/P', 'A.pdf', $stream, false, $replace);
            fclose($stream);
        };
        $this->dav([201, 204], static function (StorageInterface $fs) use ($upload): void {
            $upload($fs, false);
            $upload($fs, true);
        });
        [[, , $first], [, , $second]] = $this->requests;
        $this->assertSame(['If-None-Match: *'], $first['normalized_headers']['if-none-match']);
        $this->assertArrayNotHasKey('if-none-match', $second['normalized_headers']);
        $this->assertSame(['Content-Length: 4'], $first['normalized_headers']['content-length']);
        $this->expectException(FileExistsException::class);
        $this->dav([412], static fn(StorageInterface $fs) => $upload($fs, false));
    }

    public function testMissingParentsAreCreated(): void
    {
        $this->dav([409, 201, 201], static fn(StorageInterface $fs) => $fs->createFolders(['/P/A/B']));
        $paths = array_map(static fn($request) => substr($request[1], -6), $this->requests);
        $this->assertSame(['/P/A/B', 'ce/P/A', '/P/A/B'], $paths);
        try {
            $this->dav([409, 409], static fn(StorageInterface $fs) => $fs->createFolders(['/P/A/B']));
            $this->fail('A missing top folder must not be created.');
        } catch (PathNotFoundException) {
            $this->assertCount(2, $this->requests);
        }
        $this->dav([405, $this->xml([['/P/', null]])], static fn(StorageInterface $fs) => $fs->createFolders(['/P']));
        $this->expectException(FileExistsException::class);
        $this->dav([405, $this->xml([['/P', 4]])], static fn(StorageInterface $fs) => $fs->createFolders(['/P']));
    }

    public function testOnlyEmptyFoldersAreRemoved(): void
    {
        $full = $this->xml([['/P/', null], ['/P/.hidden', 1]]);
        $this->dav([$full, 404], static function (StorageInterface $fs): void {
            $fs->removeEmptyFolder('/P');
            $fs->removeEmptyFolder('/P');
        });
        $this->assertSame(['PROPFIND', 'PROPFIND'], array_column($this->requests, 0));
        $this->dav([$this->xml([['/P/', null]]), 204], static fn(StorageInterface $fs) => $fs->removeEmptyFolder('/P'));
        $this->assertSame(['PROPFIND', 'DELETE'], array_column($this->requests, 0));
        $this->expectException(StorageException::class);
        $this->dav([], static fn(StorageInterface $fs) => $fs->discardStaged('/P/A.pdf'));
    }

    public function testDownloadRefusesAnotherSize(): void
    {
        foreach (['dat', 'data!'] as $content) {
            try {
                $this->dav([$content], static fn(StorageInterface $fs) => $fs->download('/P/A.pdf', 4, null));
                $this->fail('Accepted a cut or longer file.');
            } catch (StorageException $e) {
                $this->assertSame(__('Download interrupted.'), $e->getMessage());
            }
        }
    }

    /**
     * Answer the requests in order with a status or a successful body.
     */
    private function dav(array $answers, callable $operation): mixed
    {
        $this->requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->requests[] = [$method, $url, $options];
            $this->assertSame(
                ['Authorization: Basic ' . base64_encode('cde service:never-log-this')],
                $options['normalized_headers']['authorization'],
            );
            $answer = array_shift($answers) ?? $this->fail('Unexpected request: ' . $method);

            return is_int($answer) ? new MockResponse('', ['http_code' => $answer])
                : new MockResponse($answer, ['http_code' => $method === 'PROPFIND' ? 207 : 200]);
        });
        $result = (new NextcloudStorage($http))->run($operation);
        $this->assertSame([], $answers);

        return $result;
    }

    /**
     * @param list<array{string, int|null}> $entries Encoded paths and sizes, null for a folder.
     */
    private function xml(array $entries): string
    {
        $body = '';
        foreach ($entries as [$href, $size]) {
            $type = $size === null ? '<d:resourcetype><d:collection/></d:resourcetype>'
                : '<d:resourcetype/><d:getcontentlength>' . $size . '</d:getcontentlength>';
            $body .= '<d:response><d:href>/nextcloud/remote.php/dav/files/CDE%20service' . $href .
                '</d:href><d:propstat><d:prop>' . $type .
                '<d:getlastmodified>Thu, 01 Jan 1970 00:08:20 GMT</d:getlastmodified></d:prop>' .
                '<d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>';
        }

        return '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:">' . $body . '</d:multistatus>';
    }
}
