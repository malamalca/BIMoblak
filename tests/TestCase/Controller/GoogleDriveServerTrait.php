<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Drive v3 over the common test tree. IDs survive moves, and an upload appears only after its last part.
 */
trait GoogleDriveServerTrait
{
    private array $drivePaths = ['drive-root' => '', 'team-root' => ''];
    private string $driveUpload = '';
    private string $driveBytes = '';

    protected function respondGoogleDrive(string $method, string $url, array $options): MockResponse
    {
        $body = $options['body'] ?? '';
        if ($url === 'https://oauth2.googleapis.com/token') {
            parse_str($body, $form);
            $this->assertSame(['drive-client', 'drive-secret'], [$form['client_id'], $form['client_secret']]);
            $data = ['access_token' => 'drive-token', 'expires_in' => 3600];
            if ($form['grant_type'] === 'authorization_code') {
                $this->assertSame('http://localhost/companies/google-callback', $form['redirect_uri']);
                $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $form['code_verifier']);
                $this->assertSame('approved', $form['code']);
                $data += ['refresh_token' => 'drive-refresh', 'scope' => 'https://www.googleapis.com/auth/drive'];
            } else {
                $this->assertSame(['refresh_token', 'drive-refresh'], [$form['grant_type'], $form['refresh_token']]);
            }

            return new JsonMockResponse($data);
        }
        $this->assertStringStartsWith('https://www.googleapis.com/', $url);
        $headers = $options['normalized_headers'];
        $this->assertSame('Authorization: Bearer drive-token', $headers['authorization'][0]);
        $endpoint = parse_url($url, PHP_URL_PATH);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        if ($endpoint === '/drive/v3/files/root' || $endpoint === '/drive/v3/drives/team-root') {
            return new JsonMockResponse(['id' => str_ends_with($endpoint, 'team-root') ? 'team-root' : 'drive-root']);
        }
        if ($method === 'PUT') {
            $this->assertSame('session', $query['upload_id']);
            $start = strlen($this->driveBytes);
            $this->driveBytes .= $body;
            $end = strlen($this->driveBytes) - 1;
            $this->assertMatchesRegularExpression("~^Content-Range: bytes $start-$end/[0-9]+$~", $headers['content-range'][0]);
            if (!str_ends_with($headers['content-range'][0], '/' . ($end + 1))) {
                return new MockResponse('', ['http_code' => 308, 'response_headers' => ["Range: bytes=0-$end"]]);
            }
            $path = $this->driveUpload;
            $this->contents[$path] = $this->driveBytes;
            $this->tree[dirname($path)][basename($path)] = $end + 1;

            return new JsonMockResponse($this->driveItem($path));
        }
        $this->assertSame('true', $query['supportsAllDrives']);
        if (isset($query['q'])) {
            return $this->driveList($query);
        }
        $json = json_decode($body, true);
        $id = basename($endpoint);
        $path = $method === 'POST'
            ? $this->drivePaths[$json['parents'][0]] . '/' . $json['name'] : $this->drivePaths[$id];
        $name = basename($path);
        $parent = dirname($path);
        if (isset($query['uploadType'])) {
            $this->assertSame('resumable', $query['uploadType']);
            $this->assertSame($this->hasFile($path) ? 'PATCH' : 'POST', $method);
            $this->driveUpload = $path;
            $this->driveBytes = '';

            return new MockResponse('', ['response_headers' => [
                'Location: https://www.googleapis.com/upload/drive/v3/files?upload_id=session',
            ]]);
        }
        if ($method === 'GET') {
            $this->assertSame('media', $query['alt']);
            $this->downloads++;

            return new MockResponse($this->contents[$path] ?? 'data');
        }
        if ($method === 'POST') {
            $this->assertSame('application/vnd.google-apps.folder', $json['mimeType']);
            $this->created[] = $path;
            $this->tree[$parent][$name] = null;
            $this->tree[$path] ??= [];

            return new JsonMockResponse($this->driveItem($path));
        }
        $this->assertSame('PATCH', $method);
        if ($json['trashed'] ?? false) {
            if ($this->hasFile($path)) {
                $this->assertStringContainsString('/_CDE_STORAGE/_STAGING/', $path);
            } else {
                $this->assertSame([], $this->tree[$path]);
            }
            $this->deleted[] = $path;
            unset($this->tree[$path], $this->tree[$parent][$name], $this->contents[$path], $this->drivePaths[$id]);

            return new JsonMockResponse(['trashed' => true]);
        }
        $this->assertSame($parent, $this->drivePaths[$query['removeParents']]);
        $target = $this->drivePaths[$query['addParents']];
        $this->assertArrayNotHasKey($name, $this->tree[$target]);
        $this->drivePaths[$id] = $target . '/' . $name;
        $this->tree[$target][$name] = $this->tree[$parent][$name];
        $this->contents[$target . '/' . $name] = $this->contents[$path] ?? 'data';
        unset($this->tree[$parent][$name], $this->contents[$path]);

        return new JsonMockResponse($this->driveItem($target . '/' . $name) + ['parents' => [$query['addParents']]]);
    }

    private function driveList(array $query): MockResponse
    {
        $pattern = "~^'([\\w-]+)' in parents and trashed = false(?: and name = '(.*)')?$~D";
        $this->assertSame(1, preg_match($pattern, $query['q'], $match));
        if (isset($query['driveId']) || $match[1] === 'team-root') {
            $this->assertSame(['drive', 'team-root', 'true'], [
                $query['corpora'], $query['driveId'], $query['includeItemsFromAllDrives'],
            ]);
        }
        $parent = $this->drivePaths[$match[1]];
        $names = $parent === '' ? ['Projects'] : array_keys($this->tree[$parent] ?? []);
        if (isset($match[2])) {
            $name = stripslashes($match[2]);
            $names = in_array($name, $names, true) || isset($this->tree[$parent . '/' . $name]) ? [$name] : [];
        }
        $offset = (int)($query['pageToken'] ?? 0);
        $result = ['files' => array_map(
            fn($name) => $this->driveItem($parent . '/' . $name),
            array_slice($names, $offset, 2),
        )];
        if ($offset + 2 < count($names)) {
            $result['nextPageToken'] = (string)($offset + 2);
        }

        return new JsonMockResponse($result);
    }

    private function driveItem(string $path): array
    {
        $id = array_search($path, $this->drivePaths, true) ?: bin2hex(random_bytes(12));
        $this->drivePaths[$id] = $path;
        $name = basename($path);
        $item = compact('id', 'name');
        if (!$this->hasFile($path)) {
            return $item + ['mimeType' => 'application/vnd.google-apps.folder'];
        }

        return $item + [
            'mimeType' => 'application/octet-stream',
            'md5Checksum' => md5($this->contents[$path] ?? 'data'),
            'size' => (string)$this->tree[dirname($path)][$name],
            'modifiedTime' => gmdate('Y-m-d\TH:i:s\Z', $this->modified[$path] ?? $this->mtime),
        ];
    }
}
