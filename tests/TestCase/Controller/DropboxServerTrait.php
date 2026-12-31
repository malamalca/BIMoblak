<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A simulated Dropbox over the same file tree. It keeps the traps of the real server: missing parents are created,
 * a folder is deleted with its content and an identical file is no conflict without the strict check.
 */
trait DropboxServerTrait
{
    /**
     * @var array<string, array{content: string, closed: bool}>
     */
    protected array $sessions = [];

    protected string $dropboxCode = 'approval-code';

    protected function respondDropbox(string $method, string $url, array $options): MockResponse
    {
        $this->assertSame('POST', $method);
        $header = static fn(string $name): ?string => isset($options['normalized_headers'][$name][0])
            ? explode(': ', $options['normalized_headers'][$name][0], 2)[1] : null;
        $body = $options['body'] ?? '';
        if ($url === 'https://api.dropboxapi.com/oauth2/token') {
            return $this->respondDropboxToken($body);
        }
        $this->assertSame('Bearer access-token', $header('authorization'));
        if ($url === 'https://api.dropboxapi.com/2/users/get_current_account') {
            return $this->dropboxAnswer(['root_info' => ['.tag' => 'user', 'root_namespace_id' => '42']]);
        }
        $this->assertSame('{".tag":"root","root":"42"}', $header('dropbox-api-path-root'));
        $this->assertSame(1, preg_match('~^https://(api|content)\.dropboxapi\.com/2/files/([\w/]+)$~', $url, $match));
        $content = in_array($match[2], ['upload', 'download'], true) || str_starts_with($match[2], 'upload_session/');
        $this->assertSame($content ? 'content' : 'api', $match[1]);
        $this->assertSame($content ? 'application/octet-stream' : 'application/json', $header('content-type'));
        $json = $content ? (string)$header('dropbox-api-arg') : $body;
        $this->assertMatchesRegularExpression('/^[\x20-\x7e]+$/D', $json);

        return $this->respondFiles($match[2], json_decode($json, true, 16, JSON_THROW_ON_ERROR), $body);
    }

    private function respondDropboxToken(string $body): MockResponse
    {
        parse_str($body, $form);
        $this->assertSame('testappkey', $form['client_id']);
        $this->assertArrayNotHasKey('client_secret', $form);
        $data = ['access_token' => 'access-token', 'expires_in' => 14400, 'token_type' => 'bearer'];
        if ($form['grant_type'] === 'authorization_code') {
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $form['code_verifier']);
            if ($form['code'] !== $this->dropboxCode) {
                return $this->dropboxAnswer(['error' => 'invalid_grant'], 400);
            }
            $data['refresh_token'] = 'refresh-token';
        } else {
            $this->assertSame(['refresh_token', 'refresh-token'], [$form['grant_type'], $form['refresh_token']]);
        }

        return $this->dropboxAnswer($data);
    }

    private function respondFiles(string $action, array $data, string $body): MockResponse
    {
        $path = $data['path'] ?? '';
        switch ($action) {
            case 'get_metadata':
                $this->assertNotSame('', $path);
                $this->listed[] = dirname($path);

                return $this->dropboxExists($path) ? $this->dropboxAnswer($this->dropboxItem($path))
                    : $this->dropboxError('path', 'not_found');
            case 'list_folder':
            case 'list_folder/continue':
                [$path, $offset] = isset($data['cursor']) ? json_decode($data['cursor'], true) : [$path, 0];
                $this->listed[] = $path;
                if (!$this->hasFolder($path)) {
                    return $this->dropboxError('path', $this->dropboxExists($path) ? 'not_folder' : 'not_found');
                }
                $names = array_map(strval(...), array_keys($this->tree[$path] ?? []));

                return $this->dropboxAnswer([
                    'entries' => array_map(
                        fn($name) => $this->dropboxItem($path . '/' . $name),
                        array_slice($names, $offset, 2),
                    ),
                    'cursor' => json_encode([$path, $offset + 2]), 'has_more' => $offset + 2 < count($names),
                ]);
            case 'create_folder_v2':
                $this->assertFalse($data['autorename']);
                $this->created[] = $path;
                if ($this->dropboxExists($path)) {
                    return $this->dropboxError('path', 'conflict', 'folder');
                }
                $this->dropboxParents($path);
                $this->tree[$path] = [];
                $this->tree[dirname($path)][basename($path)] = null;

                return $this->dropboxAnswer(['metadata' => $this->dropboxItem($path)]);
            case 'upload':
                return $this->dropboxCommit($data, $body);
            case 'upload_session/start':
                $id = 'session' . count($this->sessions);
                $this->sessions[$id] = ['content' => $body, 'closed' => $data['close']];

                return $this->dropboxAnswer(['session_id' => $id]);
            case 'upload_session/append_v2':
            case 'upload_session/finish':
                $session = &$this->sessions[$data['cursor']['session_id']];
                $this->assertSame(strlen($session['content']), $data['cursor']['offset']);
                if ($action === 'upload_session/finish') {
                    $this->assertSame([true, ''], [$session['closed'], $body]);

                    return $this->dropboxCommit($data['commit'], $session['content']);
                }
                $this->assertFalse($session['closed']);
                $this->assertTrue($data['close'] || strlen($body) % 4194304 === 0);
                $session = ['content' => $session['content'] . $body, 'closed' => $data['close']];

                return $this->dropboxAnswer([]);
            case 'download':
                $this->downloads++;
                if (in_array($path, $this->outages, true)) {
                    return new MockResponse('', ['error' => 'Connection timed out']);
                }

                return in_array($path, $this->httpErrors, true) ? new MockResponse('', ['http_code' => 503])
                    : new MockResponse($this->contents[$path] ?? 'data');
            case 'move_v2':
                $this->assertFalse($data['autorename']);
                [$source, $target] = [$data['from_path'], $data['to_path']];
                if ($this->dropboxExists($target)) {
                    return $this->dropboxError('to', 'conflict', 'file');
                }
                $this->dropboxParents($target);
                $this->tree[dirname($target)][basename($target)] = $this->tree[dirname($source)][basename($source)];
                if (isset($this->contents[$source])) {
                    $this->contents[$target] = $this->contents[$source];
                }
                unset($this->tree[dirname($source)][basename($source)], $this->contents[$source]);

                return $this->dropboxAnswer(['metadata' => $this->dropboxItem($target)]);
            case 'delete_v2':
                if ($this->hasFile($path)) {
                    $this->assertStringContainsString('/_CDE_STORAGE/_STAGING/', $path);
                    $this->assertSame($this->dropboxItem($path)['rev'], $data['parent_rev']);
                } else {
                    // The real server deletes a folder with its content.
                    $this->assertSame([], $this->tree[$path] ?? []);
                    if (!str_contains($path, '/_CDE_STORAGE/_STAGING/')) {
                        $this->deleted[] = $path;
                    }
                }
                $item = $this->dropboxItem($path);
                unset($this->tree[$path], $this->tree[dirname($path)][basename($path)], $this->contents[$path]);

                return $this->dropboxAnswer(['metadata' => $item]);
            default:
                $this->fail('Unexpected operation: ' . $action);
        }
    }

    private function dropboxCommit(array $commit, string $content): MockResponse
    {
        $path = $commit['path'];
        $this->assertFalse($commit['autorename']);
        if ($this->dropboxExists($path) && $commit['mode'] === 'add') {
            $same = ($this->contents[$path] ?? 'data') === $content;
            if (!$same || $commit['strict_conflict']) {
                return $this->dropboxAnswer(['error' => [
                    '.tag' => 'path', 'reason' => ['.tag' => 'conflict', 'conflict' => ['.tag' => 'file']],
                ]], 409);
            }
        }
        $this->dropboxParents($path);
        $this->contents[$path] = $content;
        $this->tree[dirname($path)][basename($path)] = strlen($content);
        $item = $this->dropboxItem($path);
        unset($item['.tag']);

        return $this->dropboxAnswer($item);
    }

    private function dropboxParents(string $path): void
    {
        $parent = dirname($path);
        if (!$this->hasFolder($parent)) {
            $this->fail('The portal must create ' . $parent . ' itself.');
        }
    }

    private function dropboxExists(string $path): bool
    {
        return $this->hasFolder($path) || $this->hasFile($path);
    }

    private function dropboxItem(string $path): array
    {
        $item = ['name' => basename($path), 'path_lower' => mb_strtolower($path), 'id' => 'id:' . md5($path)];
        if (!$this->hasFile($path)) {
            return ['.tag' => 'folder'] + $item;
        }

        return ['.tag' => 'file'] + $item + [
            'rev' => substr(md5($path), 0, 16), 'is_downloadable' => true,
            'size' => $this->tree[dirname($path)][basename($path)] ?? strlen($this->contents[$path]),
            'server_modified' => gmdate('Y-m-d\TH:i:s\Z', $this->modified[$path] ?? $this->mtime),
        ];
    }

    private function dropboxError(string $field, string $reason, ?string $detail = null): MockResponse
    {
        $inner = ['.tag' => $reason] + ($detail === null ? [] : [$reason => ['.tag' => $detail]]);

        return $this->dropboxAnswer(['error' => ['.tag' => $field, $field => $inner]], 409);
    }

    private function dropboxAnswer(array $data, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode((object)$data, JSON_THROW_ON_ERROR), ['http_code' => $status]);
    }
}
