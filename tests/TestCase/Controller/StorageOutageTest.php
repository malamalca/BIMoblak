<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Lib\Storage\StorageInterface;
use App\Lib\Storage\StorageProvider;
use App\Lib\StorageException;
use Cake\Core\Configure;
use Cake\Log\Engine\ArrayLog;
use Cake\Log\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Cloud services that refuse every request for a while. */
class StorageOutageTest extends CdeTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function providers(): array
    {
        return ['Nextcloud' => ['nextcloud'], 'SharePoint' => ['sharepoint'], 'Dropbox' => ['dropbox'],
            'Google Drive' => ['googledrive'], 'S3' => ['s3']];
    }

    /** An outage must keep the previous index instead of marking every export as unreadable. */
    #[DataProvider('providers')]
    public function testScanStopsAndKeepsTheIndex(string $provider): void
    {
        $this->provider = $provider;
        $this->storage(compact('provider'));
        $this->linkLegacy();
        $names = array_map(fn(int $i): string => "F$i.pdf", range(1, 8));
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = array_fill_keys($names, 4);
        $this->scan(1000);
        $this->assertSame(8, $this->scan(1060));
        $entries = $this->fetchTable('Entries');
        $entries->updateAll(['checksum' => null], ['project_id' => self::PROJECT]);
        foreach ([429, 503] as $status) {
            $this->refuseDownloads($provider, new MockResponse('', ['http_code' => $status]));
            try {
                $this->scan(1120);
                $this->fail('An outage must stop the scan.');
            } catch (StorageException) {
                $this->addToAssertionCount(1);
            }
            $this->assertSame(0, $entries->find()->where(['read_failed' => true])->count());
            $this->assertSame(8, $entries->find()->where(['ready' => true])->count());
        }
    }

    #[DataProvider('providers')]
    public function testShortInterruptionIsRepeatedAndOutageIsLogged(string $provider): void
    {
        $this->provider = $provider;
        $this->storage(compact('provider'));
        $this->link();
        $read = static fn(StorageInterface $fs): string => stream_get_contents(
            $fs->download(self::ROOT . '/ARC/Plan.pdf', 4, 500),
        );
        $this->refuseDownloads($provider, new MockResponse('', ['http_code' => 429]), 2);
        $this->assertSame('data', StorageProvider::run(COMPANY_FIRST, $read));
        $this->refuseDownloads($provider, new MockResponse('', ['http_code' => 429]));
        Log::setConfig('outage', ['className' => ArrayLog::class, 'levels' => ['error']]);
        try {
            StorageProvider::run(COMPANY_FIRST, $read);
            $this->fail('Accepted an outage.');
        } catch (StorageException) {
            /** @var \Cake\Log\Engine\ArrayLog $log */
            $log = Log::engine('outage');
            $this->assertStringContainsString('request failed', implode("\n", $log->read()));
        } finally {
            Log::drop('outage');
        }
    }

    /** A throttled sign-in must not ask the administrator for a new secret. */
    public function testThrottledSignInIsAnOutage(): void
    {
        $messages = [
            'sharepoint' => __('SharePoint is unavailable. Try again later.'),
            'dropbox' => __('Dropbox is unavailable. Try again later.'),
            'googledrive' => __('Google Drive is unavailable. Try again later.'),
        ];
        foreach ($messages as $provider => $message) {
            $this->storage(compact('provider'));
            Configure::write('Cde.http', new MockHttpClient(fn() => new MockResponse('{}', ['http_code' => 429])));
            try {
                StorageProvider::run(COMPANY_FIRST, fn($fs) => $fs->metadata('/Projects/README.pdf'));
                $this->fail('Accepted a throttled sign-in.');
            } catch (StorageException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    /** The first attempt may have succeeded, so a repeated write could create a duplicate. */
    public function testInterruptedWriteIsNotRepeated(): void
    {
        foreach (array_column(self::providers(), 0) as $provider) {
            $this->storage(compact('provider'));
            $writes = 0;
            $respond = $this->responder($provider);
            Configure::write('Cde.http', new MockHttpClient(
                function (string $method, string $url, array $options) use ($respond, $provider, &$writes) {
                    $write = match ($provider) {
                        'dropbox' => str_contains($url, '/create_folder_v2'),
                        'sharepoint', 'googledrive' => $method === 'POST' && !str_contains($url, 'token'),
                        default => in_array($method, ['PUT', 'MKCOL'], true),
                    };
                    $writes += (int)$write;

                    return $write ? new MockResponse('', ['http_code' => 503]) : $respond($method, $url, $options);
                },
            ));
            try {
                StorageProvider::run(COMPANY_FIRST, fn($fs) => $fs->createFolder('/Projects', 'New'));
                $this->fail('Accepted an interrupted write.');
            } catch (StorageException) {
                $this->assertSame(1, $writes, $provider);
            }
        }
    }

    /**
     * Refuse the given number of downloads. Everything else works.
     */
    private function refuseDownloads(string $provider, MockResponse $refusal, int $count = PHP_INT_MAX): void
    {
        $respond = $this->responder($provider);
        Configure::write('Cde.http', new MockHttpClient(
            function (string $method, string $url, array $options) use ($respond, $provider, $refusal, &$count) {
                $download = match ($provider) {
                    'sharepoint' => str_contains($url, '/content'),
                    'dropbox' => str_ends_with($url, '/files/download'),
                    'googledrive' => str_contains($url, 'alt=media'),
                    default => $method === 'GET' && str_ends_with($url, '.pdf'),
                };

                return $download && $count-- > 0 ? clone $refusal : $respond($method, $url, $options);
            },
        ));
    }
}
