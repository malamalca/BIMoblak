<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\StorageException;
use Cake\Core\Configure;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Connect a Dropbox account once. The administrator approves the app on dropbox.com and copies a code to the portal.
 * The code works only together with the verifier (PKCE), so the portal needs no app secret.
 */
final class DropboxSignIn
{
    private HttpClientInterface $http;

    /**
     * Use verified HTTPS, because the answer holds a permanent token.
     */
    public function __construct(private string $appKey, ?HttpClientInterface $http = null)
    {
        $this->http = $http ?? Configure::read('Cde.http') ?? HttpClient::create();
        if (!preg_match(DropboxStorage::APP_KEY, $appKey)) {
            throw new StorageException(__('Check the Dropbox app key.'));
        }
    }

    /**
     * Address of the approval page. It holds only the hash of the verifier.
     */
    public function url(string $verifier): string
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return 'https://www.dropbox.com/oauth2/authorize?' . http_build_query([
            'client_id' => $this->appKey, 'response_type' => 'code', 'token_access_type' => 'offline',
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * Exchange the code for a permanent token and find the namespace that holds the files, including the team space.
     */
    public function finish(string $code, string $verifier, string $root): StorageSettings
    {
        try {
            $data = $this->answer('/oauth2/token', ['body' => [
                'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $this->appKey,
                'code_verifier' => $verifier,
            ]]);
            $account = $this->answer('/2/users/get_current_account', [
                'auth_bearer' => (string)($data['access_token'] ?? ''),
                'headers' => ['Content-Type' => 'application/json'], 'body' => 'null',
            ]);
        } catch (ExceptionInterface $e) {
            throw new StorageException(__('Dropbox is unavailable. Try again later.'), 0, $e);
        }
        $token = $data['refresh_token'] ?? null;
        $namespace = $account['root_info']['root_namespace_id'] ?? null;
        if (!is_string($token) || $token === '' || !is_string($namespace) || !ctype_digit($namespace)) {
            throw new StorageException(__('Dropbox did not accept the code. Open the approval page again.'));
        }

        return new StorageSettings('dropbox', '', $this->appKey, $token, $namespace, $root);
    }

    /**
     * An outage throws an HTTP client exception. A refusal must not reveal the code or a token.
     */
    private function answer(string $url, array $options): array
    {
        $response = $this->http->request('POST', DropboxStorage::API . $url, $options + [
            'max_redirects' => 0, 'timeout' => 45,
        ]);
        $status = $response->getStatusCode();
        if ($status !== 200) {
            $response->getHeaders($status >= 500 || $status === 429);

            throw new StorageException(__('Dropbox did not accept the code. Open the approval page again.'));
        }

        return $response->toArray();
    }
}
