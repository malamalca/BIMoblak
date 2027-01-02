<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\StorageException;
use Cake\Core\Configure;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * One OAuth web client per installation, one offline grant per company.
 */
final class GoogleDriveSignIn
{
    use ThrottledRequestsTrait;

    private const string SCOPE = 'https://www.googleapis.com/auth/drive';

    private string $client;

    /**
     * The client secret stays on the server, including during the approval step.
     */
    public function __construct(?HttpClientInterface $http = null)
    {
        $this->http = $http ?? Configure::read('Cde.http') ?? HttpClient::create();
        $this->client = (string)Configure::read('GoogleDrive.clientId');
        if (!self::configured()) {
            throw new StorageException(__('Configure the Google Drive OAuth client on the server.'));
        }
    }

    /**
     * The company form only needs to know whether a client is available.
     */
    public static function configured(): bool
    {
        return (bool)Configure::read('GoogleDrive.clientId') && (bool)Configure::read('GoogleDrive.clientSecret');
    }

    /**
     * Never derive the redirect URI from the request's Host header.
     */
    public static function callback(): string
    {
        return rtrim((string)Configure::read('App.fullBaseUrl'), '/') . '/companies/google-callback';
    }

    /**
     * Bind the authorization code to the administrator's session.
     */
    public function url(string $state, string $verifier, string $drive): string
    {
        if (!preg_match('~^(?:https://|http://(?:localhost|127\.0\.0\.1)(?::\d+)?/)~D', self::callback())) {
            throw new StorageException(__('Configure App.fullBaseUrl for Google Drive.'));
        }
        if ($drive !== '' && !preg_match(GoogleDriveStorage::ID, $drive)) {
            throw new StorageException(__('Check the shared drive ID.'));
        }

        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $this->client, 'redirect_uri' => self::callback(), 'response_type' => 'code',
            'scope' => self::SCOPE, 'access_type' => 'offline', 'prompt' => 'consent select_account',
            'state' => $state, 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ]);
    }

    /**
     * Resolve My Drive to its permanent ID. For shared drives require a drive ID, never a nested folder ID.
     */
    public function finish(string $code, string $verifier, string $drive, string $root): StorageSettings
    {
        try {
            $data = $this->exchange([
                'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier,
                'redirect_uri' => self::callback(),
            ]);
            $refresh = $data['refresh_token'] ?? null;
            $scope = $data['scope'] ?? '';
            if (
                !is_string($refresh) || $refresh === '' ||
                !is_string($scope) || !in_array(self::SCOPE, explode(' ', $scope), true)
            ) {
                throw new StorageException(__('Google Drive sign-in failed. Connect the account again.'));
            }
            $path = $drive === '' ? 'files/root' : 'drives/' . rawurlencode($drive);
            $response = $this->send('GET', 'https://www.googleapis.com/drive/v3/' . $path, [
                'auth_bearer' => $data['access_token'], 'query' => ['fields' => 'id'],
            ]);
            $id = $response->getStatusCode() === 200 ? ($response->toArray()['id'] ?? '') : '';
            if (!is_string($id) || !preg_match(GoogleDriveStorage::ID, $id) || ($drive !== '' && $drive !== $id)) {
                throw new StorageException(__('Google Drive refused access. Check the drive and permissions.'));
            }
        } catch (ExceptionInterface) {
            throw new StorageException(__('Google Drive is unavailable. Try again later.'));
        }

        $tenant = ($drive === '' ? 'my/' : 'shared/') . $id;

        return new StorageSettings('googledrive', '', $this->client, $refresh, $tenant, $root);
    }

    /**
     * @return array{string, int}
     */
    public function refresh(StorageSettings $settings): array
    {
        $data = $this->exchange(['grant_type' => 'refresh_token', 'refresh_token' => $settings->password]);

        return [$data['access_token'], time() + $data['expires_in'] - 300];
    }

    /**
     * Exchange a one-time code or refresh token without exposing the response on failure.
     */
    private function exchange(array $body): array
    {
        $response = $this->send('POST', 'https://oauth2.googleapis.com/token', ['body' => $body + [
            'client_id' => $this->client, 'client_secret' => Configure::read('GoogleDrive.clientSecret'),
        ]]);
        $status = $response->getStatusCode();
        $data = $status === 200 || $status >= 500 ? $response->toArray() : [];
        if (
            !is_string($data['access_token'] ?? null) || !$data['access_token'] || !is_int($data['expires_in'] ?? null)
        ) {
            throw new StorageException(__('Google Drive sign-in failed. Connect the account again.'));
        }

        return $data;
    }
}
