<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A simulated Microsoft Graph over the same file tree. The first folder is the document library.
 * An ID holds the path, so the simulation needs no other state than unfinished uploads.
 */
trait SharePointServerTrait
{
    /**
     * @var array<string, array{path: string, replace: bool, content: string}>
     */
    protected array $uploads = [];

    protected function respondGraph(string $method, string $url, array $options): MockResponse
    {
        $header = static fn(string $name): ?string => isset($options['normalized_headers'][$name][0])
            ? explode(': ', $options['normalized_headers'][$name][0], 2)[1] : null;
        if ($url === 'https://login.microsoftonline.com/tenant-id/oauth2/v2.0/token') {
            parse_str($options['body'], $form);
            $this->assertSame(['client_credentials', 'https://graph.microsoft.com/.default', 'test', 'test'], [
                $form['grant_type'], $form['scope'], $form['client_id'], $form['client_secret'],
            ]);

            return $this->graphAnswer(200, ['token_type' => 'Bearer', 'expires_in' => 3599, 'access_token' => 'token']);
        }
        if (str_starts_with($url, 'https://transfer.example.test/')) {
            // Microsoft can refuse a request that also carries the token.
            $this->assertNull($header('authorization'));

            return $this->respondTransfer($method, $url, (string)$header('content-range'), $options['body'] ?? '');
        }
        $this->assertStringStartsWith('https://graph.microsoft.com/v1.0/', $url);
        $this->assertSame('Bearer token', $header('authorization'));
        $parts = explode('?', substr($url, strlen('https://graph.microsoft.com/v1.0')), 2);
        parse_str($parts[1] ?? '', $query);
        if ($parts[0] === '/sites/nas.example.test') {
            return $this->graphAnswer(200, ['id' => 'nas.example.test,1-2,3-4']);
        }
        if ($parts[0] === '/sites/nas.example.test,1-2,3-4/drives') {
            $names = array_unique(array_map(fn($path) => explode('/', $path)[1], array_keys($this->tree)));

            return $this->graphAnswer(200, ['value' => array_map(
                static fn($name) => ['id' => 'b!' . bin2hex($name), 'name' => $name],
                array_values($names),
            )]);
        }
        $this->assertMatchesRegularExpression('~^/drives/b![0-9a-f]+/(root|items/)~', $parts[0]);
        [, , $drive, $address] = explode('/', $parts[0], 4);
        $library = '/' . hex2bin(substr($drive, 2));
        // items/ID[:/name:]/action, root:/path[:/action] or root[/action]
        if (preg_match('~^items/([^/:]+)(?::/([^/:]+):)?(?:/(\w+))?$~', $address, $match)) {
            $path = hex2bin(substr($match[1], 1)) . (($match[2] ?? '') === '' ? '' : '/' . rawurldecode($match[2]));
            $action = $match[3] ?? '';
        } else {
            $this->assertSame(1, preg_match('~^root(?:/(\w+)|:/([^:]+)(?::/(\w+))?)?$~', $address, $match));
            $path = $library . (($match[2] ?? '') === '' ? '' : '/' . rawurldecode($match[2]));
            $action = $match[3] ?? $match[1] ?? '';
        }
        $this->assertStringStartsWith($library, $path);
        $parent = dirname($path);
        $name = basename($path);
        $body = isset($options['body']) && $options['body'] !== '' ? json_decode($options['body'], true) : [];
        if ($action === 'createUploadSession') {
            $id = count($this->uploads) . '?tempauth=secret';
            $this->uploads[$id] = [
                'path' => $path, 'content' => '',
                'replace' => $body['item']['@microsoft.graph.conflictBehavior'] === 'replace',
            ];

            return $this->graphAnswer(200, ['uploadUrl' => 'https://transfer.example.test/upload/' . $id]);
        }
        if (!$this->hasFolder($path) && !$this->hasFile($path)) {
            return $this->graphAnswer(404, ['error' => ['code' => 'itemNotFound']]);
        }
        switch (trim($method . ' ' . $action)) {
            case 'GET':
                $this->listed[] = $parent;

                return $this->graphAnswer(200, $this->graphItem($path));
            case 'GET children':
                $this->listed[] = $path;
                $names = array_keys($this->tree[$path] ?? []);
                $offset = (int)($query['$skiptoken'] ?? 0);
                $data = ['value' => array_map(
                    fn($child) => $this->graphItem($path . '/' . $child),
                    array_slice($names, $offset, 2),
                )];
                if ($offset + 2 < count($names)) {
                    $data['@odata.nextLink'] = 'https://graph.microsoft.com/v1.0' . $parts[0] . '?$skiptoken=' .
                        ($offset + 2);
                }

                return $this->graphAnswer(200, $data);
            case 'POST children':
                $this->assertStringContainsString('"folder":{}', $options['body']);
                $this->assertSame('fail', $body['@microsoft.graph.conflictBehavior']);
                $target = $path . '/' . $body['name'];
                $this->created[] = $target;
                if ($this->hasFolder($target) || $this->hasFile($target)) {
                    return $this->graphAnswer(409, ['error' => ['code' => 'nameAlreadyExists']]);
                }
                $this->tree[$target] = [];
                $this->tree[$path][$body['name']] = null;

                return $this->graphAnswer(201, $this->graphItem($target));
            case 'GET content':
                $this->downloads++;

                return new MockResponse('', ['http_code' => 302, 'response_headers' => [
                    'Location: https://transfer.example.test/download/' . bin2hex($path) . '?tempauth=secret',
                ]]);
            case 'PATCH':
                $this->assertSame($this->graphItem($path)['eTag'], $header('if-match'));
                $target = hex2bin(substr($body['parentReference']['id'], 1)) . '/' . $body['name'];
                if ($this->hasFolder($target) || $this->hasFile($target)) {
                    return $this->graphAnswer(409, ['error' => ['code' => 'nameAlreadyExists']]);
                }
                $this->tree[dirname($target)][basename($target)] = $this->tree[$parent][$name];
                if (isset($this->contents[$path])) {
                    $this->contents[$target] = $this->contents[$path];
                }
                unset($this->tree[$parent][$name], $this->contents[$path]);

                return $this->graphAnswer(200, $this->graphItem($target));
            case 'DELETE':
                if ($this->hasFile($path)) {
                    $this->assertStringContainsString('/_CDE_STORAGE/_STAGING/', $path);
                } else {
                    // The real server deletes a folder with its content.
                    $this->assertSame([], $this->tree[$path] ?? []);
                    if (!str_contains($path, '/_CDE_STORAGE/_STAGING/')) {
                        $this->deleted[] = $path;
                    }
                }
                unset($this->tree[$path], $this->tree[$parent][$name], $this->contents[$path]);

                return new MockResponse('', ['http_code' => 204]);
            default:
                $this->fail('Unexpected operation: ' . $method . ' ' . $action);
        }
    }

    /**
     * Addresses that work without a token.
     */
    private function respondTransfer(string $method, string $url, string $range, string $body): MockResponse
    {
        [, , , $kind, $id] = explode('/', $url);
        if ($kind === 'download') {
            $path = hex2bin(explode('?', $id)[0]);
            if (in_array($path, $this->outages, true)) {
                return new MockResponse('', ['error' => 'Connection timed out for ' . $url]);
            }

            return in_array($path, $this->httpErrors, true) ? new MockResponse('', ['http_code' => 503])
                : new MockResponse($this->contents[$path] ?? 'data');
        }
        $this->assertArrayHasKey($id, $this->uploads);
        if ($method === 'DELETE') {
            unset($this->uploads[$id]);

            return new MockResponse('', ['http_code' => 204]);
        }
        $this->assertSame('PUT', $method);
        $upload = &$this->uploads[$id];
        $this->assertSame(1, preg_match('~^bytes (\d+)-(\d+)/(\d+)$~', $range, $bytes));
        $this->assertSame([strlen($upload['content']), strlen($body)], [(int)$bytes[1], $bytes[2] - $bytes[1] + 1]);
        $upload['content'] .= $body;
        if ((int)$bytes[2] + 1 < (int)$bytes[3]) {
            $this->assertSame(0, strlen($body) % 327680);

            return $this->graphAnswer(202, ['nextExpectedRanges' => [$bytes[2] + 1 . '-']]);
        }
        $path = $upload['path'];
        $exists = $this->hasFile($path) || $this->hasFolder($path);
        if ($exists && !$upload['replace']) {
            return $this->graphAnswer(409, ['error' => ['code' => 'nameAlreadyExists']]);
        }
        $this->contents[$path] = $upload['content'];
        $this->tree[dirname($path)][basename($path)] = strlen($upload['content']);

        return $this->graphAnswer($exists ? 200 : 201, $this->graphItem($path));
    }

    private function graphItem(string $path): array
    {
        $size = $this->hasFile($path)
            ? $this->tree[dirname($path)][basename($path)] ?? strlen($this->contents[$path]) : null;

        return [
            'id' => 'I' . bin2hex($path), 'name' => basename($path), 'size' => $size ?? 0,
            'eTag' => '"{' . md5($path) . '},1"',
            'lastModifiedDateTime' => gmdate('Y-m-d\TH:i:s\Z', $this->modified[$path] ?? $this->mtime),
        ] + ($size === null ? ['folder' => ['childCount' => 0]] : ['file' => ['mimeType' => 'application/pdf']]);
    }

    private function graphAnswer(int $status, array $data): MockResponse
    {
        return new MockResponse(json_encode($data, JSON_THROW_ON_ERROR), ['http_code' => $status]);
    }
}
