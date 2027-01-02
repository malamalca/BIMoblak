<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Lib\Location;
use App\Lib\Storage\FileExistsException;
use App\Lib\Storage\PathNotFoundException;
use App\Lib\Storage\S3Storage;
use App\Lib\Storage\StorageProvider;
use App\Lib\StorageException;
use Cake\Core\Configure;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The main project operations on a simulated S3 bucket. */
class S3Test extends NextcloudTest
{
    protected string $provider = 's3';

    public function testBucketAndCaseArePartOfLocation(): void
    {
        $key = (new Location(COMPANY_FIRST))->key('Building');
        $this->storage(['account' => 'new', 'tenant' => 'eu-west-1/bimoblak/virtual']);
        $this->assertSame($key, (new Location(COMPANY_FIRST))->key('Building'));
        $this->assertNotSame($key, (new Location(COMPANY_FIRST))->key('building'));
        $this->storage(['tenant' => 'auto/another']);
        $this->assertNotSame($key, (new Location(COMPANY_FIRST))->key('Building'));
    }

    public function testConcurrentUploadCannotReplaceFile(): void
    {
        $http = new MockHttpClient(function ($method, $url, $options) {
            if ($method === 'PUT') {
                $this->tree['/Projects']['New.pdf'] = 5;
                $this->contents['/Projects/New.pdf'] = 'other';
            }

            return $this->respondS3($method, $url, $options);
        });
        $fs = new S3Storage(StorageProvider::settings(COMPANY_FIRST), $http);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'data');
        $this->expectException(FileExistsException::class);
        try {
            $fs->uploadStream('/Projects', 'New.pdf', $stream);
        } finally {
            fclose($stream);
            $this->assertSame('other', $this->contents['/Projects/New.pdf']);
        }
    }

    public function testMoveKeepsSourceIfDestinationIsCorrupt(): void
    {
        $http = new MockHttpClient(function ($method, $url, $options) {
            if ($method === 'GET' && str_ends_with($url, '/Projects/Plan.pdf')) {
                return new MockResponse('edit');
            }

            return $this->respondS3($method, $url, $options);
        });
        $fs = new S3Storage(StorageProvider::settings(COMPANY_FIRST), $http);
        $this->expectException(StorageException::class);
        $this->expectExceptionMessage(__('Move not confirmed. Refresh WIP and Trash.'));
        try {
            $fs->moveFile(self::ROOT . '/ARC/Plan.pdf', '/Projects', 4, 500);
        } finally {
            $this->assertSame([], $this->deleted);
        }
    }

    /** A submission holds a database lock while it moves the staged copy, so the move must not transfer the file. */
    public function testSubmissionTransfersNothingUnderTheLock(): void
    {
        $this->link();
        $locked = $copies = 0;
        $db = $this->fetchTable('Revisions')->getConnection();
        Configure::write('Cde.http', new MockHttpClient(
            function ($method, $url, $options) use ($db, &$locked, &$copies) {
                $file = str_ends_with($url, '.pdf');
                $copy = isset($options['normalized_headers']['x-amz-copy-source']);
                $copies += (int)$copy;
                if ($db->inTransaction() && $file && !$copy && in_array($method, ['GET', 'PUT'], true)) {
                    $locked++;
                }

                return $this->respondS3($method, $url, $options);
            },
        ));
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->assertSame([0, 1], [$locked, $copies]);
        $this->assertSame('data', $this->contents['/Projects/Building/' . $revision->storage_path]);
    }

    public function testServerCopyKeepsBothFilesOnConflictAndFallsBack(): void
    {
        $source = self::ROOT . '/ARC/Plan.pdf';
        $target = '/Projects/Building/_CDE_STORAGE/_TRASH';
        $this->tree[$target] = [];
        $answer = null;
        $fs = new S3Storage(
            StorageProvider::settings(COMPANY_FIRST),
            new MockHttpClient(function ($method, $url, $options) use (&$answer) {
                return isset($options['normalized_headers']['x-amz-copy-source']) && $answer
                    ? $answer() : $this->respondS3($method, $url, $options);
            }),
        );
        $answers = [
            // The service reports a late failure with status 200.
            [fn() => new MockResponse('<Error><Code>InternalError</Code></Error>'), StorageException::class],
            // The source changed.
            [fn() => new MockResponse('', ['http_code' => 412]), StorageException::class],
            // Another copy took the name.
            [function () use ($target) {
                $this->contents[$target . '/Plan.pdf'] = 'other';
                $this->tree[$target]['Plan.pdf'] = 5;

                return new MockResponse('', ['http_code' => 412]);
            }, FileExistsException::class],
        ];
        foreach ($answers as $i => [$answer, $class]) {
            try {
                $fs->moveFile($source, $target, 4, 500);
                $this->fail('Accepted answer ' . $i);
            } catch (StorageException $e) {
                $this->assertSame($class, $e::class, (string)$i);
            }
            $this->assertSame([], $this->deleted);
        }
        $this->assertSame('other', $this->contents[$target . '/Plan.pdf']);
        unset($this->contents[$target . '/Plan.pdf'], $this->tree[$target]['Plan.pdf']);
        $answer = fn() => new MockResponse('', ['http_code' => 501]);
        $fs->moveFile($source, $target, 4, 500);
        $this->assertSame('data', $this->contents[$target . '/Plan.pdf']);
        $this->assertSame([$source], $this->deleted);
    }

    public function testKeyWithDoubleSlashDoesNotHideTheFolder(): void
    {
        $file = '<Contents><Key>Projects/A.pdf</Key><LastModified>1970-01-01T00:08:20Z</LastModified>' .
            '<Size>4</Size></Contents>';
        $xml = static fn(string $content) => new MockResponse('<ListBucketResult><Prefix>Projects/</Prefix>' .
            '<IsTruncated>false</IsTruncated>' . $content .
            '<CommonPrefixes><Prefix>Projects//</Prefix></CommonPrefixes></ListBucketResult>');
        $fs = new S3Storage(StorageProvider::settings(COMPANY_FIRST), new MockHttpClient([$xml($file), $xml('')]));
        $this->assertSame(['A.pdf'], array_column(iterator_to_array($fs->listing('/Projects'), false), 'name'));
        // It is still content, so the folder is not empty. A delete request would exceed the prepared answers.
        $fs->removeEmptyFolder('/Projects');
    }

    public function testInvalidSecondPageCannotReturnPartialListing(): void
    {
        $http = new MockHttpClient(function ($method, $url, $options) {
            return str_contains($url, 'continuation-token') ? new MockResponse('<ListBucketResult/>')
                : $this->respondS3($method, $url, $options);
        });
        $fs = new S3Storage(StorageProvider::settings(COMPANY_FIRST), $http);
        $this->expectException(StorageException::class);
        foreach ($fs->listing('/Projects') as $item) {
            $this->fail('A partial listing reached the caller.');
        }
    }

    public function testMoveCannotDeleteAConcurrentEdit(): void
    {
        $source = self::ROOT . '/ARC/Plan.pdf';
        $http = new MockHttpClient(function ($method, $url, $options) use ($source) {
            if ($method === 'DELETE') {
                $this->contents[$source] = 'edit';
            }

            return $this->respondS3($method, $url, $options);
        });
        $fs = new S3Storage(StorageProvider::settings(COMPANY_FIRST), $http);
        $this->expectException(StorageException::class);
        $this->expectExceptionCode(412);
        try {
            $fs->moveFile($source, '/Projects', 4, 500);
        } finally {
            $this->assertSame('edit', $this->contents[$source]);
            $this->assertSame('data', $this->contents['/Projects/Plan.pdf']);
        }
    }

    public function testHiddenContentPreventsFolderRemoval(): void
    {
        $this->tree['/Projects/Test'] = ['.hidden' => 3];
        $fs = StorageProvider::create(StorageProvider::settings(COMPANY_FIRST));
        $this->assertSame([], iterator_to_array($fs->listing('/Projects/Test')));
        $fs->removeEmptyFolder('/Projects/Test');
        $this->assertSame([], $this->deleted);
    }

    public function testLostCompanyRootIsNotRecreated(): void
    {
        $fs = StorageProvider::create($this->storage(['root' => '/Projects/Lost/_p{{year}}']));
        $this->expectException(PathNotFoundException::class);
        try {
            $fs->createFolders(['/Projects/Lost/Building/WIP']);
        } finally {
            $this->assertSame([], $this->created);
        }
    }

    public function testDiscardCannotLeaveStaging(): void
    {
        $fs = StorageProvider::create(StorageProvider::settings(COMPANY_FIRST));
        $this->expectException(StorageException::class);
        $fs->discardStaged(self::ROOT . '/ARC/Plan.pdf');
    }
}
