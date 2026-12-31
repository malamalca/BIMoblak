<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A simulated Nextcloud over the same file tree as the simulated File Station.
 * The status codes follow sabre/dav, which Nextcloud uses for WebDAV.
 */
trait NextcloudServerTrait
{
    protected function respondDav(string $method, string $url, array $options): MockResponse
    {
        $base = 'https://nas.example.test:5001/remote.php/dav/files/test';
        $header = static fn(string $name): ?string => isset($options['normalized_headers'][$name][0])
            ? explode(': ', $options['normalized_headers'][$name][0], 2)[1] : null;
        $this->assertStringStartsWith($base . '/', $url);
        $this->assertStringNotContainsString('?', $url);
        $this->assertSame('Basic ' . base64_encode('test:test'), $header('authorization'));
        $path = rawurldecode(substr($url, strlen($base)));
        $parent = dirname($path);
        $name = basename($path);
        $exists = $this->hasFolder($path) || $this->hasFile($path);
        if (in_array($method, ['MKCOL', 'PUT'], true) && !$this->hasFolder($parent)) {
            return new MockResponse('', ['http_code' => 409]);
        }
        if (in_array($method, ['PROPFIND', 'GET', 'MOVE', 'DELETE'], true) && !$exists) {
            return new MockResponse('', ['http_code' => 404]);
        }
        switch ($method) {
            case 'PROPFIND':
                $this->assertContains($header('depth'), ['0', '1']);
                $children = $header('depth') === '1' && $this->hasFolder($path);
                $this->listed[] = $children ? $path : $parent;
                $body = $this->davEntry(
                    $path,
                    $this->hasFile($path) ? $this->tree[$parent][$name] ?? strlen($this->contents[$path]) : null,
                );
                foreach ($children ? $this->tree[$path] ?? [] : [] as $child => $size) {
                    $body .= $this->davEntry($path . '/' . $child, $size);
                }

                return new MockResponse(
                    '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:">' . $body . '</d:multistatus>',
                    ['http_code' => 207],
                );
            case 'MKCOL':
                $this->created[] = $path;
                if ($exists) {
                    return new MockResponse('', ['http_code' => 405]);
                }
                $this->tree[$path] = [];
                $this->tree[$parent][$name] = null;

                return new MockResponse('', ['http_code' => 201]);
            case 'PUT':
                if ($exists && $header('if-none-match') === '*') {
                    return new MockResponse('', ['http_code' => 412]);
                }
                $content = stream_get_contents($options['body']);
                $this->assertSame((string)strlen($content), $header('content-length'));
                $this->contents[$path] = $content;
                $this->tree[$parent][$name] = strlen($content);

                return new MockResponse('', ['http_code' => $exists ? 204 : 201]);
            case 'MOVE':
                $this->assertSame('F', $header('overwrite'));
                $this->assertStringStartsWith($base . '/', $header('destination'));
                $target = rawurldecode(substr($header('destination'), strlen($base)));
                if (!$this->hasFolder(dirname($target))) {
                    return new MockResponse('', ['http_code' => 409]);
                }
                if ($this->hasFolder($target) || $this->hasFile($target)) {
                    return new MockResponse('', ['http_code' => 412]);
                }
                $this->tree[dirname($target)][basename($target)] = $this->tree[$parent][$name];
                if (isset($this->contents[$path])) {
                    $this->contents[$target] = $this->contents[$path];
                }
                unset($this->tree[$parent][$name], $this->contents[$path]);

                return new MockResponse('', ['http_code' => 201]);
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
            case 'GET':
                $this->downloads++;
                if (in_array($path, $this->outages, true)) {
                    return new MockResponse('', ['error' => 'Connection timed out']);
                }
                if (in_array($path, $this->httpErrors, true)) {
                    return new MockResponse('', ['http_code' => 503]);
                }

                return new MockResponse($this->contents[$path] ?? 'data');
            default:
                $this->fail('Unexpected operation');
        }
    }

    private function hasFile(string $path): bool
    {
        return isset($this->tree[dirname($path)][basename($path)]) || isset($this->contents[$path]);
    }

    private function hasFolder(string $path): bool
    {
        return array_any(array_keys($this->tree), static fn($folder) => str_starts_with($folder . '/', $path . '/'));
    }

    /**
     * Folders end with a slash and report the missing length in a separate group, as Nextcloud does.
     */
    private function davEntry(string $path, ?int $size): string
    {
        $href = '/remote.php/dav/files/test' . implode('/', array_map(rawurlencode(...), explode('/', $path)));
        $time = gmdate('D, d M Y H:i:s', $this->modified[$path] ?? $this->mtime) . ' GMT';
        $type = $size === null ? '<d:resourcetype><d:collection/></d:resourcetype>'
            : '<d:resourcetype/><d:getcontentlength>' . $size . '</d:getcontentlength>';
        $missing = $size !== null ? '' : '<d:propstat><d:prop><d:getcontentlength/></d:prop>' .
            '<d:status>HTTP/1.1 404 Not Found</d:status></d:propstat>';

        return '<d:response><d:href>' . $href . ($size === null ? '/' : '') . '</d:href><d:propstat><d:prop>' .
            '<d:getlastmodified>' . $time . '</d:getlastmodified>' . $type . '</d:prop>' .
            '<d:status>HTTP/1.1 200 OK</d:status></d:propstat>' . $missing . '</d:response>';
    }
}
