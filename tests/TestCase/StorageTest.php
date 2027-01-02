<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use App\Lib\Connector\DeviceKey;
use App\Lib\Location;
use App\Lib\Storage\ConnectorStorage;
use App\Lib\Storage\FileExistsException;
use App\Lib\Storage\PathNotFoundException;
use App\Lib\Storage\StorageInterface;
use App\Lib\Storage\StorageItem;
use App\Lib\Storage\StorageProvider;
use App\Lib\Storage\StorageSettings;
use App\Lib\Storage\SynologyStorage;
use App\Lib\StorageException;
use Cake\TestSuite\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Provider selection and the common results that the rest of the application relies on. */
class StorageTest extends TestCase
{
    private const COMPANY = '8155426d-2302-4fa5-97de-e33cefb9d704';

    private StorageSettings $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = new StorageSettings('synology', 'nas.example.test:5001', 'test', 'test', '', '/Projects');
    }

    public function testUnknownProviderIsRefused(): void
    {
        $this->assertInstanceOf(SynologyStorage::class, StorageProvider::create($this->settings));
        foreach (['unknown', '', 'Synology'] as $name) {
            foreach ([StorageProvider::create(...), StorageProvider::server(...)] as $call) {
                try {
                    $call(new StorageSettings($name, 'nas.example.test', 'test', 'test'));
                    $this->fail('An unknown provider must not fall back to Synology.');
                } catch (StorageException $e) {
                    $this->assertSame(__('Unknown storage provider.'), $e->getMessage());
                }
            }
        }
    }

    public function testDebugOutputHidesThePassword(): void
    {
        $settings = new StorageSettings('synology', 'nas.example.test', 'test', 'never-print-this');
        $this->assertStringNotContainsString('never-print-this', print_r($settings, true));
    }

    public function testConnectorRefusesEscapesAndDiscardOutsideStaging(): void
    {
        $id = bin2hex(random_bytes(16));
        $key = DeviceKey::issue(self::COMPANY, $id);
        $settings = new StorageSettings('connector', '', $id, $key, self::COMPANY, '/Projekti');
        $fs = StorageProvider::create($settings);
        $this->assertInstanceOf(ConnectorStorage::class, $fs);
        $this->assertSame('connector://' . $id, $settings->server());
        foreach (['/Projekti/../Secret', '/ProjektiX', '/Projekti/C:stream', '/Projekti/\\host'] as $path) {
            try {
                $fs->listing($path);
                $this->fail('Invalid local path.');
            } catch (StorageException $e) {
                $this->assertSame('Neveljavna pot v lokalni shrambi.', $e->getMessage());
            }
        }
        $this->expectException(StorageException::class);
        $this->expectExceptionMessage(__('Invalid revision path.'));
        $fs->discardStaged('/Projekti/01_WIP/a.pdf');
    }

    /**
     * Existing databases hold this value. A different result would disconnect every linked project.
     */
    public function testLocationKeyOfLinkedProjectsIsStable(): void
    {
        $settings = $this->settings->with('');
        $key = 'c7e2ee19c8ba08caf7f45ee9b7d1ff45f2718eee2fd9124d71e0c7fe4135b8a4';
        $this->assertSame($key, (new Location(self::COMPANY, $settings))->key('Building'));
    }

    public function testListingReturnsCommonItems(): void
    {
        $files = [
            ['name' => 'ARC', 'path' => '/P/ARC', 'isdir' => true],
            [
                'name' => 'A.pdf', 'path' => '/P/A.pdf', 'isdir' => false,
                'additional' => ['size' => 4, 'time' => ['mtime' => 500]],
            ],
        ];
        $run = fn(bool $folders): array => $this->storage(['total' => 2, 'offset' => 0, 'files' => $files])
            ->run(static fn(StorageInterface $fs) => iterator_to_array($fs->listing('/P', $folders), false));
        $folder = new StorageItem('ARC', '/P/ARC', true);
        $this->assertEquals([$folder, new StorageItem('A.pdf', '/P/A.pdf', false, 4, 500)], $run(false));
        $this->assertEquals([$folder], $run(true));
    }

    public function testMissingPathAndExistingFileHaveTheirOwnExceptions(): void
    {
        try {
            $this->storage(408)->run(static fn(StorageInterface $fs) => $fs->metadata('/P/A.pdf'));
            $this->fail('A missing path must be reported.');
        } catch (PathNotFoundException $e) {
            $this->assertSame(408, $e->getCode());
        }
        $stream = fopen('php://temp', 'w+b');
        $this->expectException(FileExistsException::class);
        $this->expectExceptionCode(414);
        $this->storage(1805)->run(static fn(StorageInterface $fs) => $fs->uploadStream('/P', 'A.pdf', $stream));
    }

    /**
     * Answer one request between the login and the logout with data or a DSM error code.
     */
    private function storage(array|int $answer): StorageInterface
    {
        $body = is_int($answer) ? ['success' => false, 'error' => ['code' => $answer]]
            : ['success' => true, 'data' => $answer];

        return new SynologyStorage($this->settings, new MockHttpClient([
            new MockResponse('{"success":true,"data":{"sid":"session"}}'),
            new MockResponse(json_encode($body, JSON_THROW_ON_ERROR)),
            new MockResponse('{"success":true}'),
        ]));
    }
}
