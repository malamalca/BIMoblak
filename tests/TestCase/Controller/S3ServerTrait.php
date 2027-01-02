<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * An S3 bucket over the same project fixtures, with two results per page and opaque continuation tokens.
 */
trait S3ServerTrait
{
    protected function respondS3(string $method, string $url, array $options): MockResponse
    {
        $header = static fn(string $name): ?string => isset($options['normalized_headers'][$name][0])
            ? explode(': ', $options['normalized_headers'][$name][0], 2)[1] : null;
        $this->assertSame(0, $options['max_redirects']);
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=test/', $header('authorization'));
        $this->assertStringContainsString('/auto/s3/aws4_request', $header('authorization'));
        $this->assertStringNotContainsString('s3-secret', $url . implode(' ', $options['headers']));
        $base = 'https://s3.example.test:9000/bimoblak';
        $this->assertStringStartsWith($base . '/', $url);
        $path = rawurldecode(substr(parse_url($url, PHP_URL_PATH), strlen('/bimoblak')));
        if ($path === '/') {
            parse_str(parse_url($url, PHP_URL_QUERY), $query);

            return $this->s3List($query);
        }
        $folder = str_ends_with($path, '/');
        $path = rtrim($path, '/');
        $parent = dirname($path);
        $name = basename($path);
        $exists = $folder ? isset($this->tree[$path]) : $this->hasFile($path);
        $data = $folder ? '' : ($this->contents[$path] ?? 'data');
        $tag = '"' . hash('sha256', $data) . '"';
        if ($header('if-match') !== null && $tag !== $header('if-match')) {
            return new MockResponse('', ['http_code' => 412]);
        }
        if ($method === 'PUT') {
            if ($exists && $header('if-none-match') === '*') {
                return new MockResponse('', ['http_code' => 412]);
            }
            if ($header('x-amz-copy-source') !== null) {
                $source = substr(rawurldecode($header('x-amz-copy-source')), strlen('/bimoblak'));
                $content = $this->contents[$source] ?? 'data';
                $this->assertTrue($this->hasFile($source));
                if ($header('x-amz-copy-source-if-match') !== '"' . hash('sha256', $content) . '"') {
                    return new MockResponse('', ['http_code' => 412]);
                }
                $this->contents[$path] = $content;
                $this->tree[$parent][$name] = strlen($content);

                return new MockResponse('<CopyObjectResult><ETag>"copy"</ETag></CopyObjectResult>');
            }
            $body = $folder ? '' : stream_get_contents($options['body']);
            $this->assertSame(hash('sha256', $body), $header('x-amz-content-sha256'));
            $this->assertSame((string)strlen($body), $header('content-length'));
            if ($folder) {
                $this->created[] = $path;
                $this->tree[$path] = [];
                $this->tree[$parent][$name] = null;
            } else {
                $this->contents[$path] = $body;
                $this->tree[$parent][$name] = strlen($body);
            }

            return new MockResponse();
        }
        if (!$exists) {
            return new MockResponse('', ['http_code' => 404]);
        }
        if ($method === 'DELETE') {
            $this->assertSame($tag, $header('if-match'));
            if ($folder) {
                $this->assertSame([], $this->tree[$path]);
                unset($this->tree[$path]);
            }
            unset($this->tree[$parent][$name], $this->contents[$path]);
            $this->deleted[] = $path;

            return new MockResponse('', ['http_code' => 204]);
        }
        $this->assertContains($method, ['HEAD', 'GET']);

        return new MockResponse($method === 'GET' ? $data : '', ['response_headers' => [
            'ETag' => $tag, 'Content-Length' => (string)strlen($data),
            'Last-Modified' => gmdate('D, d M Y H:i:s', $this->mtime) . ' GMT',
        ]]);
    }

    private function s3List(array $query): MockResponse
    {
        $this->assertSame('2', $query['list-type']);
        $this->assertSame('/', $query['delimiter']);
        $prefix = $query['prefix'];
        $folder = '/' . rtrim($prefix, '/');
        $items = $this->tree[$folder] ?? [];
        if (isset($this->tree[$folder])) {
            $items = ['' => 0] + $items;
        }
        foreach (array_keys($this->tree) as $path) {
            if (str_starts_with($path, $folder . '/')) {
                $items[explode('/', substr($path, strlen($folder) + 1))[0]] = null;
            }
        }
        $offset = (int)($query['continuation-token'] ?? 0);
        if ($offset) {
            $this->assertSame($offset . '+/=', $query['continuation-token']);
        }
        $page = array_slice($items, $offset, min((int)$query['max-keys'], 2), true);
        $next = $offset + count($page);
        $xml = '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Prefix>' . h($prefix) .
            '</Prefix><KeyCount>' . count($page) . '</KeyCount>';
        $xml .= $next < count($items) ? '<IsTruncated>true</IsTruncated><NextContinuationToken>' .
            $next . '+/=</NextContinuationToken>' : '<IsTruncated>false</IsTruncated>';
        foreach ($page as $name => $size) {
            $key = h($prefix . $name);
            $xml .= $size === null ? '<CommonPrefixes><Prefix>' . $key . '/</Prefix></CommonPrefixes>'
                : '<Contents><Key>' . $key . '</Key><LastModified>' . gmdate('c', $this->mtime) .
                '</LastModified><Size>' . $size . '</Size></Contents>';
        }

        return new MockResponse($xml . '</ListBucketResult>');
    }
}
