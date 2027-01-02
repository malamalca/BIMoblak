<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Lib\Storage\GoogleDriveSignIn;
use App\Lib\Storage\GoogleDriveStorage;
use App\Lib\Storage\StorageProvider;
use App\Lib\Storage\StorageSettings;
use App\Lib\StorageException;
use Cake\Core\Configure;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/** The same project operations on a simulated Google Drive. */
class GoogleDriveTest extends NextcloudTest
{
    protected string $provider = 'googledrive';

    public function testDriveIdentitySurvivesReconnectionAndPreservesCase(): void
    {
        $original = StorageProvider::settings(COMPANY_FIRST);
        $other = new StorageSettings('googledrive', '', 'drive-client', 'token', 'my/Drive-Root');
        $this->assertSame($original->serverKey(), $original->with('new-token')->serverKey());
        $this->assertNotSame($original->serverKey(), $other->serverKey());
        $this->expectException(StorageException::class);
        StorageProvider::create($original->with(''));
    }

    public function testExpiredGrantDoesNotExposeTheReply(): void
    {
        $http = new MockHttpClient(new MockResponse('private error', ['http_code' => 400]));
        $storage = new GoogleDriveStorage(StorageProvider::settings(COMPANY_FIRST), $http);
        $this->expectExceptionMessage(__('Google Drive sign-in failed. Connect the account again.'));
        $storage->run(fn($drive) => $drive->metadata('/Projects/file.pdf'));
    }

    public function testSharedDriveAndLargeUpload(): void
    {
        $settings = (new GoogleDriveSignIn())->finish('approved', str_repeat('a', 64), 'team-root', '/Projects');
        $this->assertSame('https://drive.google.com/drive/folders/team-root', $settings->server());
        $storage = StorageProvider::create($settings);
        $name = "O'Brien #1.ifc";
        $bytes = str_repeat('a', 8 * 1024 * 1024) . 'end';
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $bytes);
        rewind($stream);
        $storage->uploadStream('/Projects', $name, $stream);
        fclose($stream);
        $this->assertSame($bytes, $this->contents['/Projects/' . $name]);
        $this->assertSame([strlen($bytes), 500], $storage->metadata('/Projects/' . $name));
    }

    public function testIncompleteAndAmbiguousListingsNeverYieldEntries(): void
    {
        $item = ['id' => 'a', 'name' => 'Plan.pdf', 'mimeType' => 'application/pdf'];
        $first = ['files' => [$item], 'nextPageToken' => 'more'];
        $pages = [
            ['files' => [], 'incompleteSearch' => true],
            ['files' => [], 'nextPageToken' => 'more'],
            ['files' => [['id' => 'b'] + $item]],
            ['files' => [['name' => 'broken']]],
            [],
        ];
        foreach ($pages as $last) {
            $storage = $this->driveWith([$first, $last]);
            try {
                foreach ($storage->listing('/') as $entry) {
                    $this->fail('A partial listing reached the caller.');
                }
                $this->fail('Incomplete listing was reported as empty.');
            } catch (StorageException $e) {
                $this->assertStringContainsString('Google Drive', $e->getMessage());
            }
        }
    }

    public function testNativeAndHiddenItemsPreventRemoval(): void
    {
        $folder = ['id' => 'p', 'name' => 'P', 'mimeType' => 'application/vnd.google-apps.folder'];
        $items = ['files' => [
            ['id' => 'a', 'name' => 'Link', 'mimeType' => 'application/vnd.google-apps.shortcut'],
            ['id' => 'b', 'name' => 'Doc', 'mimeType' => 'application/vnd.google-apps.document'],
            ['id' => 'c', 'name' => '.hidden', 'mimeType' => 'application/pdf'],
        ]];
        $path = ['files' => [$folder]];
        $storage = $this->driveWith([$path, $items, $path, $items]);
        $this->assertSame([], iterator_to_array($storage->listing('/P')));
        $storage->removeEmptyFolder('/P');
        $this->expectException(StorageException::class);
        $storage->discardStaged('/P/Doc');
    }

    public function testConcurrentEditWithSameSizeAndTimeIsRejected(): void
    {
        $file = [
            'id' => 'a', 'name' => 'A.pdf', 'mimeType' => 'application/pdf',
            'size' => '4', 'modifiedTime' => '1970-01-01T00:08:20Z',
        ];
        $storage = $this->driveWith([
            ['files' => [$file + ['headRevisionId' => 'r1']]], new MockResponse('data'),
            ['files' => [$file + ['headRevisionId' => 'r2']]],
        ]);
        $this->expectExceptionMessage(__('The working file changed. Refresh and try again.'));
        $storage->download('/A.pdf', 4, 500);
    }

    /** Drive counts its own internal changes in the version field. They do not change the content. */
    public function testInternalDriveChangesDoNotBlockFiles(): void
    {
        $version = 0;
        Configure::write('Cde.http', new MockHttpClient(function ($method, $url, $options) use (&$version) {
            $response = $this->respondGoogleDrive($method, $url, $options);
            if (!str_contains($url, 'nextPageToken')) {
                return $response;
            }
            $page = (new MockHttpClient($response))->request('GET', 'https://example.test/')->toArray();
            foreach ($page['files'] as $i => $file) {
                $page['files'][$i]['version'] = (string)++$version;
            }

            return new JsonMockResponse($page);
        }));
        $storage = StorageProvider::create(StorageProvider::settings(COMPANY_FIRST));
        $this->tree['/Projects/Target'] = [];
        $this->tree['/Projects'] = ['Target' => null, 'A.pdf' => 4];
        fclose($storage->download('/Projects/A.pdf', 4, 500));
        $storage->moveFile('/Projects/A.pdf', '/Projects/Target', 4, 500);
        $this->assertSame(['A.pdf' => 4], $this->tree['/Projects/Target']);
        $this->assertGreaterThan(5, $version);
    }

    public function testRateLimitIsRepeatedAndThenStops(): void
    {
        $limit = fn() => new JsonMockResponse(
            ['error' => ['errors' => [['reason' => 'userRateLimitExceeded']]]],
            ['http_code' => 403],
        );
        $file = ['id' => 'a', 'name' => 'A.pdf', 'mimeType' => 'application/pdf', 'size' => '4',
            'modifiedTime' => '1970-01-01T00:08:20Z'];
        $storage = $this->driveWith([$limit(), $limit(), ['files' => [$file]]]);
        $this->assertSame([4, 500], $storage->metadata('/A.pdf'));
        $storage = $this->driveWith([$limit(), $limit(), $limit(), ['files' => [$file]]]);
        $this->expectException(TransportExceptionInterface::class);
        $storage->metadata('/A.pdf');
    }

    public function testUploadSessionCannotRedirectDataOrToken(): void
    {
        $storage = $this->driveWith([
            ['files' => []],
            new MockResponse('', ['response_headers' => ['Location: https://example.test/secret']]),
        ]);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'data');
        rewind($stream);
        $this->expectExceptionMessage(__('Unexpected Google Drive entry.'));
        $storage->uploadStream('/', 'A.pdf', $stream);
    }

    private function driveWith(array $responses): GoogleDriveStorage
    {
        $http = new MockHttpClient([
            new JsonMockResponse(['access_token' => 'token', 'expires_in' => 3600]),
            ...array_map(fn($r) => is_array($r) ? new JsonMockResponse($r) : $r, $responses),
        ]);

        return new GoogleDriveStorage(StorageProvider::settings(COMPANY_FIRST), $http);
    }
}
