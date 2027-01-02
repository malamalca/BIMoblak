<?php
declare(strict_types=1);

namespace App\Test\Integration;

use App\Command\CheckStorageCommand;
use App\Lib\Storage\ConnectorStorage;
use App\Lib\Storage\StorageProvider;
use App\Lib\Storage\StorageSettings;
use App\Lib\StorageException;
use App\Test\TestCase\Controller\CdeTestCase;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\TestSuite\StubConsoleOutput;
use Cake\Core\Configure;
use Dom\HTMLDocument;

/**
 * Opt-in test against a local TLS VirtualHost, real gateway and compiled Rust connector.
 */
class ConnectorTest extends CdeTestCase
{
    public function testPairAndCheckStorage(): void
    {
        $server = getenv('CONNECTOR_TEST_URL');
        if (!$server || !preg_match('~^https://127\.0\.0\.1:\d+$~D', $server)) {
            $this->markTestSkipped('Set CONNECTOR_TEST_URL to an isolated local TLS VirtualHost.');
        }
        $this->login(USER_ADMIN);
        $url = '/companies/storage/' . COMPANY_FIRST;
        $data = ['provider' => 'connector', 'root' => '/Projekti'];
        $this->post($url, ['generate' => '1'] + $data);
        $this->assertResponseOk();
        $html = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $config = json_decode($html->querySelector('pre')->textContent, true, flags: JSON_THROW_ON_ERROR);
        $pending = $_SESSION['Connector'][COMPANY_FIRST];
        $data['device'] = $pending['device'];
        $config['server'] = $server;
        $config['root'] = TMP . 'connector-' . bin2hex(random_bytes(12));
        mkdir($config['root'], 0700);
        $file = $config['root'] . '.json';
        file_put_contents($file, json_encode($config, JSON_THROW_ON_ERROR));
        $exe = ROOT . '/connector/target/release/bimoblak-connector' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        $process = proc_open([$exe, $file], [], $pipes);
        try {
            $this->assertIsResource($process);
            $this->session(['Connector' => [COMPANY_FIRST => $pending]]);
            $storage = new ConnectorStorage(new StorageSettings(
                'connector',
                '',
                $data['device'],
                $config['key'],
                COMPANY_FIRST,
                '/Projekti',
            ));
            $deadline = microtime(true) + 10;
            do {
                try {
                    $storage->listing('/Projekti');
                    break;
                } catch (StorageException $e) {
                    if (microtime(true) >= $deadline || !proc_get_status($process)['running']) {
                        throw $e;
                    }
                    usleep(100000);
                }
            } while (true);
            $this->post($url, $data);
            $this->assertRedirect();
            $settings = StorageProvider::settings(COMPANY_FIRST);
            $this->assertSame('connector', $settings->provider);
            $this->get($url);
            $this->assertResponseNotContains($config['key']);
            Configure::write('Cde.extensions', ['pdf', 'docx']);
            Configure::write('Cde.maxUploadBytes', 8 * 1024 * 1024);
            $out = new StubConsoleOutput();
            $code = (new CheckStorageCommand())->execute(
                new Arguments([COMPANY_FIRST, '/Projekti'], ['size' => '8'], ['company', 'folder']),
                new ConsoleIo($out, $out),
            );
            $this->assertSame(0, $code, implode("\n", $out->messages()));
            $this->assertSame(['.', '..'], scandir($config['root']));
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            unlink($file);
            if (scandir($config['root']) === ['.', '..']) {
                rmdir($config['root']);
            }
        }
        $this->expectException(StorageException::class);
        StorageProvider::check(COMPANY_FIRST, $settings);
    }
}
