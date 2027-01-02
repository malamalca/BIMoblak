<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Lib\Connector\DeviceKey;
use App\Lib\Location;
use App\Lib\Storage\StorageProvider;
use App\Lib\StorageException;
use Cake\Core\Configure;
use Dom\HTMLDocument;
use Migrations\Migrations;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Storage settings of each company in the portal. */
class CompanyStorageTest extends CdeTestCase
{
    private const PAGE = '/companies/storage/' . COMPANY_FIRST;

    private const SYNOLOGY = [
        'provider' => 'synology', 'url' => 'https://nas.example.test:5001', 'account' => 'test', 'root' => '/Projects',
    ];

    public function testConnectorPairingIsBoundToCompanyAndSession(): void
    {
        $this->login(USER_ADMIN);
        $data = ['provider' => 'connector', 'root' => '/Projekti'];
        $this->get(self::PAGE . '?provider=connector');
        $this->assertResponseContains('Ustvari novo konfiguracijo');
        $this->assertResponseNotContains('connector.json');
        $this->post(self::PAGE, ['generate' => '1'] + $data);
        $this->assertResponseOk();
        $pending = $_SESSION['Connector'][COMPANY_FIRST];
        $key = DeviceKey::issue(COMPANY_FIRST, $pending['device']);
        $this->assertResponseContains($key);
        $this->assertTrue(DeviceKey::valid($key, COMPANY_FIRST));
        $this->assertFalse(DeviceKey::valid($key, self::OTHER));
        $this->assertFalse(DeviceKey::valid(strrev($key)));
        $this->session(['Connector' => [COMPANY_FIRST => $pending]]);
        $this->post(self::PAGE, ['device' => str_repeat('0', 32)] + $data);
        $this->assertResponseContains('Najprej ustvarite novo konfiguracijo');
        $this->assertResponseNotContains($key);
        $pending['expires'] = time() - 1;
        $this->session(['Connector' => [COMPANY_FIRST => $pending]]);
        $this->post(self::PAGE, ['device' => $pending['device']] + $data);
        $this->assertResponseContains('Najprej ustvarite novo konfiguracijo');
        $this->assertSame('synology', StorageProvider::settings(COMPANY_FIRST)->provider);
    }

    public function testAdministratorSavesWorkingConnection(): void
    {
        $table = $this->fetchTable('CompanyStorages');
        $table->deleteAll(['company_id' => COMPANY_FIRST]);
        $this->login(USER_ADMIN);
        $this->get('/projects/setup/' . self::PROJECT);
        $this->assertResponseContains(self::PAGE);
        $this->get(self::PAGE);
        $this->assertResponseOk();
        $this->assertResponseContains('Podjetje še nima shrambe');
        $this->post(self::PAGE, self::SYNOLOGY);
        $this->assertResponseContains('Vnesite geslo za to povezavo.');
        $this->post(self::PAGE, ['root' => '/Absent', 'password' => 'secret-word'] + self::SYNOLOGY);
        $this->assertResponseContains(__('The company folder {0} does not exist.', '/Absent'));
        $this->assertResponseNotContains('secret-word');
        $this->assertSame(0, $table->find()->count());
        $this->post(self::PAGE, ['password' => 'secret-word'] + self::SYNOLOGY);
        $this->assertRedirect(['controller' => 'Companies', 'action' => 'storage', COMPANY_FIRST]);
        $this->assertSame('secret-word', $table->settings(COMPANY_FIRST)->password);
        $row = $table->find()->disableHydration()->firstOrFail();
        $this->assertStringNotContainsString('secret-word', json_encode($row) . base64_decode($row['credential']));
        $this->get(self::PAGE);
        $this->assertResponseContains('V uporabi: Synology');
        $this->assertResponseNotContains('secret-word');
        $this->link();
    }

    /**
     * Otherwise an administrator could send the saved password to a server of their own.
     */
    public function testSavedPasswordStaysWithItsConnection(): void
    {
        $this->login(USER_ADMIN);
        $requests = 0;
        Configure::write('Cde.http', new MockHttpClient(function (...$request) use (&$requests): MockResponse {
            $requests++;

            return $this->respond(...$request);
        }));
        foreach (['url' => 'https://evil.example.test', 'account' => 'other'] as $field => $value) {
            $this->post(self::PAGE, [$field => $value] + self::SYNOLOGY);
            $this->assertResponseContains('Vnesite geslo za to povezavo.');
        }
        $this->post(self::PAGE, ['provider' => 'nextcloud'] + self::SYNOLOGY);
        $this->assertResponseContains('Vnesite geslo za to povezavo.');
        $this->assertSame(0, $requests);
        $this->post(self::PAGE, ['root' => '/Projects/_p{{year}}'] + self::SYNOLOGY);
        $this->assertRedirect();
        $table = $this->fetchTable('CompanyStorages');
        $this->assertSame('test', $table->settings(COMPANY_FIRST)->password);
        // A row copied to another company or pointed at another server cannot be opened.
        $table->updateAll(['url' => 'https://evil.example.test'], ['company_id' => COMPANY_FIRST]);
        $this->assertSame('', $table->settings(COMPANY_FIRST)->password);
        $this->expectException(StorageException::class);
        StorageProvider::run(COMPANY_FIRST, fn() => $this->fail('Used a password without its connection.'));
    }

    public function testOnlyTheirOwnAdministratorsHaveAccess(): void
    {
        $this->login(USER_COMMON);
        foreach (['get', 'post'] as $method) {
            $this->$method(self::PAGE);
            $this->assertResponseCode(403);
        }
        $this->login(USER_ADMIN);
        foreach (['get', 'post'] as $method) {
            $this->$method('/companies/storage/' . self::OTHER);
            $this->assertResponseCode(403);
        }
        $this->get('/companies');
        $this->assertResponseCode(403);
        $this->get(self::PAGE . '?provider=unknown');
        $this->assertResponseCode(404);
    }

    public function testChangedLocationOfLinkedProjectsNeedsConfirmation(): void
    {
        $this->link();
        $this->tree['/New'] = ['Building' => null];
        $data = ['root' => '/New'] + self::SYNOLOGY;
        $this->post(self::PAGE, $data);
        $this->assertResponseContains('Potrdite spremembo lokacije povezanih projektov.');
        $table = $this->fetchTable('CompanyStorages');
        $this->assertSame('/Projects', $table->settings(COMPANY_FIRST)->root);
        $this->post(self::PAGE, $data + ['confirm' => '1']);
        $this->assertRedirect();
        $this->assertSame('/New', $table->settings(COMPANY_FIRST)->root);
        // A new password for the same location needs no confirmation.
        $this->post(self::PAGE, $data + ['password' => 'new']);
        $this->assertRedirect();
    }

    public function testS3SettingsBindSecretToBucketAndEndpoint(): void
    {
        $this->login(USER_ADMIN);
        $this->get(self::PAGE . '?provider=s3');
        $this->assertResponseOk();
        $this->assertResponseContains('Secret Access Key');
        $data = self::defaults('s3') + ['region' => 'auto', 'bucket' => 'bimoblak', 'virtual' => '1'];
        unset($data['tenant']);
        Configure::write('Cde.http', new MockHttpClient(function ($method, $url, $options) {
            $host = 'https://bimoblak.s3.example.test:9000/';
            $this->assertStringStartsWith($host, $url);
            $url = str_replace($host, 'https://s3.example.test:9000/bimoblak/', $url);

            return $this->respondS3($method, $url, $options);
        }));
        $this->post(self::PAGE, ['url' => 'http://example.test'] + $data);
        $this->assertResponseContains('Preverite naslov HTTPS');
        $this->assertResponseNotContains('s3-secret');
        $this->post(self::PAGE, $data);
        $this->assertRedirect();
        $this->get(self::PAGE);
        $this->assertResponseContains('V uporabi: S3');
        $this->assertResponseNotContains('s3-secret');
        $this->assertSame('auto/bimoblak/virtual', StorageProvider::settings(COMPANY_FIRST)->tenant);
        unset($data['password']);
        $this->post(self::PAGE, $data);
        $this->assertRedirect();
        foreach (['bucket' => 'another', 'url' => 'https://evil.test', 'region' => 'eu', 'virtual' => '0'] as $k => $v) {
            $this->post(self::PAGE, [$k => $v] + $data);
            $this->assertResponseContains('Vnesite geslo za to povezavo.');
        }
    }

    public function testGoogleDriveExplainsMissingServerConfiguration(): void
    {
        Configure::delete('GoogleDrive.clientSecret');
        $this->login(USER_ADMIN);
        $this->get(self::PAGE . '?provider=googledrive');
        $this->assertResponseOk();
        $this->assertResponseContains('GOOGLE_DRIVE_CLIENT_SECRET');
        $this->assertResponseContains('http://localhost/companies/google-callback');
        $this->assertResponseNotContains('Poveži Google Drive');
        $this->post(self::PAGE, ['provider' => 'googledrive', 'root' => '/Projects']);
        $this->assertResponseContains(__('Configure the Google Drive OAuth client on the server.'));
        $this->assertArrayNotHasKey('GoogleAuthorization', $_SESSION);
        $this->assertSame('synology', StorageProvider::settings(COMPANY_FIRST)->provider);
    }

    public function testGoogleDriveRequiresApprovalAndCheckedFolder(): void
    {
        $this->login(USER_ADMIN);
        Configure::write('Cde.http', new MockHttpClient($this->respondGoogleDrive(...)));
        $page = self::PAGE . '?provider=googledrive';
        $this->get($page);
        $this->assertResponseContains('Poveži Google Drive');
        $data = ['provider' => 'googledrive', 'root' => '/Absent'];
        $this->post(self::PAGE, $data);
        $this->assertResponseOk();
        $auth = $_SESSION['GoogleAuthorization'];
        $html = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $link = $html->querySelector('a[href^="https://accounts.google.com/"]')->getAttribute('href');
        parse_str((string)parse_url($link, PHP_URL_QUERY), $query);
        $this->assertSame('offline', $query['access_type']);
        $this->assertSame($auth['state'], $query['state']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('http://localhost/companies/google-callback', $query['redirect_uri']);
        $this->assertResponseNotContains($auth['verifier']);
        $this->assertResponseNotContains('drive-secret');
        $this->session(['GoogleAuthorization' => $auth]);
        $callback = '/companies/google-callback?code=approved&state=';
        $this->get($callback . 'wrong');
        $this->assertResponseCode(403);
        $this->get($callback . $auth['state']);
        $this->assertRedirect($page);
        $pending = $_SESSION['GooglePending'][COMPANY_FIRST];
        $this->assertArrayNotHasKey('GoogleAuthorization', $_SESSION);
        $this->assertStringNotContainsString('drive-refresh', json_encode($pending));
        $this->session(['GooglePending' => [COMPANY_FIRST => $pending]]);
        $this->get($page);
        $this->assertResponseContains('Nastavitve še niso shranjene.');
        $this->assertResponseNotContains('drive-refresh');
        $data['pending'] = $pending['nonce'];
        $this->post(self::PAGE, $data);
        $this->assertResponseContains(__('The company folder {0} does not exist.', '/Absent'));
        $this->assertSame('synology', StorageProvider::settings(COMPANY_FIRST)->provider);
        $this->post(self::PAGE, ['root' => '/Projects'] + $data);
        $this->assertRedirect();
        $saved = StorageProvider::settings(COMPANY_FIRST);
        $this->assertSame(['googledrive', 'my/drive-root', 'drive-refresh'], [
            $saved->provider, $saved->tenant, $saved->password,
        ]);
        $this->assertNull($_SESSION['GooglePending'][COMPANY_FIRST] ?? null);
    }

    public function testDropboxConnectsWithCode(): void
    {
        $this->login(USER_ADMIN);
        Configure::write('Cde.http', new MockHttpClient($this->respondDropbox(...)));
        $table = $this->fetchTable('CompanyStorages');
        $data = ['provider' => 'dropbox', 'account' => 'testappkey', 'root' => '/Absent'];
        $this->post(self::PAGE, ['code' => 'approval-code'] + $data);
        $this->assertResponseContains('Najprej odprite Dropbox in odobrite dostop.');
        $this->post(self::PAGE, $data);
        $this->assertRedirect(['controller' => 'Companies', 'action' => 'storage', COMPANY_FIRST, '?' => ['provider' => 'dropbox']]);
        $pending = $_SESSION['Storage'][COMPANY_FIRST] ?? null;
        $this->session(['Storage' => [COMPANY_FIRST => $pending]]);
        $this->get(self::PAGE . '?provider=dropbox');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $link = $page->querySelector('a[href^="https://www.dropbox.com/oauth2/authorize?"]')->getAttribute('href');
        parse_str((string)parse_url($link, PHP_URL_QUERY), $query);
        $this->assertSame(['testappkey', 'offline', 'S256'], [
            $query['client_id'], $query['token_access_type'], $query['code_challenge_method'],
        ]);
        $this->assertStringNotContainsString($pending['verifier'], (string)$this->_response->getBody());
        $this->post(self::PAGE, ['code' => 'wrong'] + $data);
        $this->assertResponseContains(__('Dropbox did not accept the code. Open the approval page again.'));
        // The code works once. A wrong folder must not require another approval.
        $this->post(self::PAGE, ['code' => 'approval-code'] + $data);
        $this->assertResponseContains(__('The company folder {0} does not exist.', '/Absent'));
        $pending = $_SESSION['Storage'][COMPANY_FIRST] ?? null;
        $this->assertStringNotContainsString('refresh-token', json_encode($pending));
        $this->session(['Storage' => [COMPANY_FIRST => $pending]]);
        $this->assertSame('synology', $table->settings(COMPANY_FIRST)->provider);
        $this->dropboxCode = 'used';
        $this->post(self::PAGE, ['root' => '/Projects'] + $data);
        $this->assertRedirect(['controller' => 'Companies', 'action' => 'storage', COMPANY_FIRST]);
        $saved = $table->settings(COMPANY_FIRST);
        $this->assertSame(['dropbox', 'refresh-token', '42', '/Projects'], [
            $saved->provider, $saved->password, $saved->tenant, $saved->root,
        ]);
        $this->assertNull($_SESSION['Storage'][COMPANY_FIRST] ?? null);
    }

    /**
     * Two companies with the same folder name on different servers must never reach each other's files.
     */
    public function testEveryCompanyUsesItsOwnServer(): void
    {
        $this->link();
        $this->storage(['provider' => 'dropbox'], self::OTHER);
        $hosts = [];
        Configure::write('Cde.http', new MockHttpClient(function (...$request) use (&$hosts): MockResponse {
            $host = parse_url($request[1], PHP_URL_HOST);
            $hosts[$host] = true;

            return $host === 'nas.example.test' ? $this->respond(...$request) : $this->respondDropbox(...$request);
        }));
        $file = '/files/download/%s/PZI?path=ARC/Plan.pdf';
        $this->get(sprintf($file, self::PROJECT));
        $this->assertResponseOk();
        $this->assertSame(['nas.example.test'], array_keys($hosts));
        // The other project now belongs to the other company and has the same path.
        $this->fetchTable('Projects')->updateAll(['owner_id' => self::OTHER], ['id' => self::OTHER]);
        $spaces = $this->fetchTable('Spaces');
        $space = $spaces->newEmptyEntity();
        $space->patch([
            'project_id' => self::OTHER, 'folder' => 'Building', 'stages' => $spaces->get(self::PROJECT)->stages,
            'location_key' => (new Location(self::OTHER))->key('Building'),
        ]);
        $spaces->saveOrFail($space);
        $this->login(USER_ADMIN);
        $user = $this->fetchTable('Users')->get(USER_ADMIN);
        $user->company_id = self::OTHER;
        $this->fetchTable('Users')->saveOrFail($user);
        $this->login(USER_ADMIN);
        $hosts = [];
        $this->get(sprintf($file, self::OTHER));
        $this->assertResponseOk();
        $this->assertSame(['api.dropboxapi.com', 'content.dropboxapi.com'], array_keys($hosts));
        $this->get('/projects/view/' . self::OTHER);
        $this->assertResponseNotContains('/projects/permissions/');
    }

    /**
     * Linked projects must keep working after the settings move from the configuration file to the database.
     */
    public function testMigrationImportsEarlierSettings(): void
    {
        $this->link();
        $key = $this->fetchTable('Spaces')->get(self::PROJECT)->location_key;
        $migrations = new Migrations(['connection' => 'test']);
        $migrations->rollback(['target' => 20261231090000]);
        foreach (['/Projects', ['path' => '/Projects/', 'template' => '_p{{year}}']] as $root) {
            Configure::write('Cde', [
                'url' => 'nas.example.test:5001/', 'account' => 'test', 'password' => 'test', 'http' => null,
                'roots' => [COMPANY_FIRST => $root, '33333333-aaaa-4444-8111-aaaaaaaaaaaa' => '/Unknown'],
            ]);
            $migrations->migrate();
            $table = $this->fetchTable('CompanyStorages');
            $this->assertSame(1, $table->find()->count());
            $settings = $table->settings(COMPANY_FIRST);
            $this->assertSame(['synology', 'test', 'test'], [
                $settings->provider, $settings->account, $settings->password,
            ]);
            $location = new Location(COMPANY_FIRST);
            $this->assertSame($key, $location->key('Building'));
            $this->assertSame(is_array($root), $location->isYearFolder('_p2026'));
            if (!is_array($root)) {
                $migrations->rollback(['target' => 20261231090000]);
            }
        }
    }
}
