<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use App\Lib\Storage\DropboxStorage;
use App\Lib\Storage\FileExistsException;
use App\Lib\Storage\PathNotFoundException;
use App\Lib\Storage\StorageInterface;
use App\Lib\Storage\StorageItem;
use App\Lib\Storage\StorageProvider;
use App\Lib\Storage\StorageSettings;
use App\Lib\StorageException;
use Cake\TestSuite\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Dropbox requests and answers that the simulated project server does not cover. */
class DropboxStorageTest extends TestCase
{
    private StorageSettings $settings;
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = new StorageSettings('dropbox', '', 'testappkey', 'never-log-this', '42');
    }

    public function testSettings(): void
    {
        $this->assertInstanceOf(DropboxStorage::class, StorageProvider::create($this->settings));
        $this->assertSame('https://www.dropbox.com/42', $this->settings->server());
        foreach ([['', 'token', '42'], ['app/key', 'token', '42'], ['testappkey', '', '42'], ['testappkey', 'token', '']] as $set) {
            try {
                StorageProvider::create(new StorageSettings('dropbox', '', ...$set));
                $this->fail('Incomplete settings must be refused.');
            } catch (StorageException $e) {
                $this->assertSame(__('Connect the Dropbox account in the storage settings.'), $e->getMessage());
            }
        }
    }

    /**
     * A later page can remove or replace an entry of an earlier one. The header holds only ASCII characters.
     */
    public function testListingAppliesEveryPageInOrder(): void
    {
        $page = static fn(array $entries, bool $more) => [
            'entries' => $entries, 'cursor' => 'c' . count($entries), 'has_more' => $more,
        ];
        $items = $this->dropbox([
            $page([$this->file('A.pdf'), $this->file('B.pdf'), $this->file('.hidden')], true),
            $page([['.tag' => 'deleted', 'name' => 'a.PDF'], $this->file('B.pdf', 7)], true),
            $page([['.tag' => 'folder', 'name' => '2026'], ['is_downloadable' => false] + $this->file('Doc.paper')], false),
        ], static fn(StorageInterface $fs) => iterator_to_array($fs->listing('/Načrti'), false));
        $this->assertEquals([
            new StorageItem('B.pdf', '/Načrti/B.pdf', false, 7, 500), new StorageItem('2026', '/Načrti/2026', true),
        ], $items);
        $this->assertSame('{"path":"/Na\u010drti","limit":2000}', $this->requests[1][2]['body']);
    }

    /**
     * A scan must fail instead of taking a broken response for deleted files.
     */
    public function testBrokenListingIsRefused(): void
    {
        $end = ['cursor' => 'c', 'has_more' => false];
        $answers = [
            'no list' => [$end],
            'no end' => [['entries' => [], 'cursor' => 'c']],
            'repeated page' => [
                ['entries' => [], 'cursor' => 'c', 'has_more' => true],
                ['entries' => [], 'cursor' => 'c', 'has_more' => true],
            ],
            'path as name' => [['entries' => [$this->file('B/A.pdf')]] + $end],
            'no entry' => [['entries' => ['A.pdf']] + $end],
            'no type' => [['entries' => [['name' => 'A.pdf']]] + $end],
        ];
        foreach ($answers as $name => $pages) {
            try {
                $this->dropbox($pages, static fn($fs) => iterator_to_array($fs->listing('/P'), false));
                $this->fail('Accepted: ' . $name);
            } catch (StorageException $e) {
                $this->assertStringContainsString('Dropbox', $e->getMessage(), $name);
            }
        }
    }

    public function testRefusalsHaveCommonExceptions(): void
    {
        $error = static fn(array $error) => new MockResponse(
            json_encode(['error' => $error, 'error_summary' => 'x'], JSON_THROW_ON_ERROR),
            ['http_code' => 409],
        );
        $path = static fn(string $reason) => $error(['.tag' => 'path', 'path' => ['.tag' => $reason]]);
        $cases = [
            [$path('not_found'), PathNotFoundException::class],
            [$path('conflict'), FileExistsException::class],
            [$path('insufficient_space'), StorageException::class],
            [$path('malformed_path'), StorageException::class],
            // An expired upload session or cursor is not a missing path.
            [$error(['.tag' => 'not_found']), StorageException::class],
            [$error(['.tag' => 'lookup_failed', 'lookup_failed' => ['.tag' => 'not_found']]), StorageException::class],
            [new MockResponse('not json', ['http_code' => 409]), StorageException::class],
        ];
        foreach ([400, 401, 403, 422, 429, 500] as $status) {
            $cases[] = [new MockResponse('never-show-this', ['http_code' => $status]), StorageException::class];
        }
        foreach ($cases as $i => [$answer, $class]) {
            try {
                // Only a throttled request needs more than one answer.
                $answers = [$answer, clone $answer, clone $answer];
                $this->dropbox($answers, static fn(StorageInterface $fs) => $fs->metadata('/P/A.pdf'));
                $this->fail('Accepted case ' . $i);
            } catch (StorageException $e) {
                $this->assertSame($class, $e::class, (string)$i);
                $this->assertStringNotContainsString('never-', $e->getMessage());
            }
        }
        $http = new MockHttpClient(new MockResponse('{"error":"invalid_grant"}', ['http_code' => 400]));
        $this->expectExceptionMessage(__('Dropbox sign-in failed. Connect the account again.'));
        (new DropboxStorage($this->settings, $http))->run(static fn($fs) => $fs->metadata('/P/A.pdf'));
    }

    /**
     * The file must appear only after the last part, and never under another name.
     */
    public function testLargeUploadIsSentInParts(): void
    {
        $part = 8 * 1024 * 1024;
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, str_repeat('a', $part) . str_repeat('b', $part) . 'end');
        $upload = static function (StorageInterface $fs) use ($stream): void {
            rewind($stream);
            $fs->uploadStream('/P', 'Č.ifc', $stream);
        };
        $missing = new MockResponse('{"error":{".tag":"path","path":{".tag":"not_found"}}}', ['http_code' => 409]);
        $folder = ['.tag' => 'folder', 'name' => 'P'];
        $answers = [$folder, $missing, ['session_id' => 's1'], [], [], $this->file('Č.ifc', 2 * $part + 3)];
        $this->dropbox($answers, $upload);
        $sent = array_map(static fn(array $request): array => [
            substr($request[1], strrpos($request[1], '/') + 1), strlen($request[2]['body']),
            json_decode(substr($request[2]['normalized_headers']['dropbox-api-arg'][0], 17), true),
        ], array_slice($this->requests, 3));
        $cursor = static fn(int $offset) => ['session_id' => 's1', 'offset' => $offset];
        $this->assertSame([
            ['start', $part, ['close' => false]],
            ['append_v2', $part, ['cursor' => $cursor($part), 'close' => false]],
            ['append_v2', 3, ['cursor' => $cursor(2 * $part), 'close' => true]],
            ['finish', 0, ['cursor' => $cursor(2 * $part + 3), 'commit' => [
                'path' => '/P/Č.ifc', 'mode' => 'add', 'autorename' => false, 'strict_conflict' => true,
            ]]],
        ], $sent);
        $answers[1] = clone $missing;
        $answers[5] = $this->file('Č (1).ifc', 2 * $part + 3);
        $this->expectExceptionMessage(__('Dropbox did not confirm the upload. Refresh and check the file.'));
        $this->dropbox($answers, $upload);
    }

    private function file(string $name, int $size = 4): array
    {
        return ['.tag' => 'file', 'name' => $name, 'size' => $size, 'server_modified' => '1970-01-01T00:08:20Z'];
    }

    /**
     * Answer the sign-in and then every request in order.
     */
    private function dropbox(array $answers, callable $operation): mixed
    {
        $this->requests = [];
        array_unshift($answers, ['access_token' => 'token', 'expires_in' => 14400]);
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->requests[] = [$method, $url, $options];
            $answer = array_shift($answers) ?? $this->fail('Unexpected request: ' . $url);

            return $answer instanceof MockResponse ? $answer
                : new MockResponse(json_encode($answer, JSON_THROW_ON_ERROR));
        });
        $result = (new DropboxStorage($this->settings, $http))->run($operation);
        $this->assertSame([], $answers);

        return $result;
    }
}
