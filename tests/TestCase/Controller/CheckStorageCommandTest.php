<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Command\CheckStorageCommand;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\TestSuite\StubConsoleOutput;
use Cake\Core\Configure;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The storage check on all simulated servers and on servers that break one rule. */
class CheckStorageCommandTest extends CdeTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function providers(): array
    {
        return ['Synology' => ['synology'], 'Nextcloud' => ['nextcloud'],
            'SharePoint' => ['sharepoint'],
            'S3' => ['s3'],
            'Google Drive' => ['googledrive'],
            'Dropbox' => ['dropbox']];
    }

    #[DataProvider('providers')]
    public function testAllOperationsLeaveNothingBehind(string $provider): void
    {
        Configure::write('Cde.extensions', ['pdf', 'docx']);
        $this->server($provider);
        $before = [$this->tree, $this->contents];
        [$code, $output] = $this->check('/Projects/');
        $this->assertSame(0, $code, $output);
        $this->assertSame(14, substr_count($output, '<success>OK</success>'));
        $this->assertStringNotContainsString('FAIL', $output);
        $this->assertSame($before, [$this->tree, $this->contents]);
        foreach ([...$this->created, ...$this->deleted] as $path) {
            $this->assertMatchesRegularExpression('~^/Projects/_CDE_CHECK_[0-9a-f]{16}(/|$)~D', $path);
        }
    }

    public function testS3IgnoringConditionalPutFailsTheCheck(): void
    {
        $this->server('s3', function (string $method, string $url, array $options): MockResponse {
            unset($options['normalized_headers']['if-none-match']);

            return $this->respondS3($method, $url, $options);
        });
        $before = $this->tree;
        [$code, $output] = $this->check('/Projects');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('If-None-Match', $output);
        $this->assertSame($before, $this->tree);
    }

    public function testReplacedFileIsReportedAndCleanedUp(): void
    {
        $this->server('nextcloud', function (string $method, string $url, array $options): MockResponse {
            unset($options['normalized_headers']['if-none-match']);

            return $this->respondDav($method, $url, $options);
        });
        $before = [$this->tree, $this->contents];
        [$code, $output] = $this->check('/Projects');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('ne prepiše datoteke: Strežnik je prepisal obstoječo datoteko.', $output);
        $this->assertStringContainsString('</success>   Čiščenje začasne mape', $output);
        $this->assertSame($before, [$this->tree, $this->contents]);
    }

    public function testOutageNamesTheRemainingFolder(): void
    {
        $this->server('nextcloud', function (string $method, string $url, array $options): MockResponse {
            return $method === 'MOVE' ? new MockResponse('', ['http_code' => 503])
                : $this->respondDav($method, $url, $options);
        });
        [$code, $output] = $this->check('/Projects');
        $this->assertSame(1, $code);
        $this->assertSame(2, substr_count($output, 'FAIL'));
        $this->assertMatchesRegularExpression('~Ročno odstranite /Projects/_CDE_CHECK_[0-9a-f]{16}\.~', $output);
    }

    /**
     * Another file in the folder of the check must survive the cleanup.
     */
    public function testForeignFileIsKept(): void
    {
        $this->server('nextcloud', function (string $method, string $url, array $options): MockResponse {
            $response = $this->respondDav($method, $url, $options);
            if ($method === 'MKCOL' && str_ends_with($url, '/Mapa%20100%25')) {
                $this->tree[end($this->created)]['Other.pdf'] = 4;
            }

            return $response;
        });
        [$code, $output] = $this->check('/Projects');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Ročno odstranite', $output);
        $folder = array_find_key(
            $this->tree,
            fn(array $files, string $path): bool => $files === ['Other.pdf' => 4] && str_contains($path, '_CDE_CHECK_'),
        );
        $this->assertStringEndsWith('/Mapa 100%', (string)$folder);
    }

    public function testNothingIsWrittenForInvalidFolder(): void
    {
        $this->server('nextcloud');
        foreach (['Projects', '/', '/Projects/../Other', '/Missing'] as $folder) {
            [$code, $output] = $this->check($folder);
            $this->assertSame(1, $code, $folder);
            $this->assertStringNotContainsString('test:test', $output);
        }
        $this->assertSame(1, $this->check('/Projects', '0')[0]);
        $this->assertSame([], $this->created);
        $this->storage(['password' => '']);
        $this->assertStringContainsString('FAIL</error> Povezava:', $this->check('/Projects')[1]);
    }

    private function server(string $provider, ?callable $respond = null): void
    {
        $this->storage(compact('provider'));
        if ($respond) {
            Configure::write('Cde.http', new MockHttpClient($respond));
        }
    }

    /**
     * @return array{int, string}
     */
    private function check(string $folder, string $size = '1'): array
    {
        $out = new StubConsoleOutput();
        $code = (new CheckStorageCommand())->execute(
            new Arguments([COMPANY_FIRST, $folder], ['size' => $size], ['company', 'folder']),
            new ConsoleIo($out, $out),
        );

        return [$code, implode("\n", $out->messages())];
    }
}
