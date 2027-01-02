<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\Location;
use App\Lib\StorageException;
use Aws\Credentials\Credentials;
use Aws\Signature\S3SignatureV4;
use Cake\Core\Configure;
use Dom\XMLDocument;
use DOMException;
use GuzzleHttp\Psr7\Request;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use ValueError;

/**
 * Sign only requests to the configured bucket. Use the same streaming transport as the other providers.
 */
final class S3Requests
{
    use ThrottledRequestsTrait;

    private readonly string $base;
    private readonly string $bucket;
    private readonly S3SignatureV4 $signer;

    /**
     * The endpoint has no path. The addressing style only changes how the bucket is reached.
     */
    public function __construct(private readonly StorageSettings $settings, ?HttpClientInterface $http)
    {
        [$region, $bucket, $style] = array_pad(explode('/', $settings->tenant, 3), 3, '');
        if (
            !$settings->valid() || !preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?$~iD', $settings->url) ||
            !preg_match('/^[a-zA-Z0-9_-]{1,63}$/D', $region) ||
            !preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $bucket) || str_contains($bucket, '..') ||
            !in_array($style, ['', 'virtual'], true) || !preg_match('/^[a-zA-Z0-9_.-]{1,255}$/D', $settings->account)
        ) {
            throw new StorageException(__('Check the S3 HTTPS URL, region, bucket name and keys.'));
        }
        $endpoint = strtolower($settings->url);
        $this->base = $style === 'virtual'
            ? 'https://' . $bucket . '.' . substr($endpoint, 8) : $endpoint . '/' . $bucket;
        $this->bucket = $bucket;
        $this->signer = new S3SignatureV4('s3', $region);
        $this->http = $http ?? Configure::read('Cde.http') ?? HttpClient::create();
    }

    /**
     * Check the limit on the UTF-8 bytes of the entire key, including any folder marker.
     */
    public static function key(string $path): string
    {
        if (
            !str_starts_with($path, '/') || strlen($path) > 1025 ||
            !Location::validPath(substr($path, 1, str_ends_with($path, '/') ? -1 : null))
        ) {
            throw new StorageException(__('The S3 path is invalid or too long.'));
        }

        return substr($path, 1);
    }

    /**
     * Encode every path component, so a file name can never change the address.
     */
    private static function encode(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', self::key($path))));
    }

    /**
     * Sign the payload hash without handing ownership of the caller's file stream to PSR-7.
     *
     * @param resource|null $body
     */
    public function request(
        string $method,
        string $path,
        array $headers = [],
        array $query = [],
        $body = null,
    ): ResponseInterface {
        $url = $this->base . '/' . ($path === '' ? '' : self::encode($path));
        if ($query) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        if ($method === 'PUT') {
            $headers['Content-Length'] ??= '0';
            $headers['Content-Type'] = 'application/octet-stream';
        }
        $headers['Accept-Encoding'] = 'identity';
        $signed = $this->signer->signRequest(
            new Request($method, $url, $headers),
            new Credentials($this->settings->account, $this->settings->password),
        );
        $response = $this->send($method, $url, [
            'headers' => $signed->getHeaders(), 'body' => $body ?? '', 'timeout' => 60,
        ]);
        $status = $response->getStatusCode();
        if ($status === 200 || ($method === 'DELETE' && $status === 204)) {
            return $response;
        }
        if ($status >= 500) {
            // Throws an HTTP client exception, so that a server error is not taken for a refused file.
            $response->getHeaders();
        }
        if ($status === 404 && $path !== '') {
            throw new PathNotFoundException(__('S3 could not find the file or folder.'), $status);
        }
        if ($status === 412 && isset($headers['If-None-Match'])) {
            throw new FileExistsException(__('A file already exists at the destination.'), $status);
        }
        throw new StorageException(match ($status) {
            301, 307, 400, 404 => __('Check the S3 URL, region, bucket and addressing style.'),
            401, 403 => __('S3 refused access. Check the keys, region and permissions.'),
            409, 412 => __('The working file changed. Refresh and try again.'),
            default => __('S3 failed ({0}).', $status),
        }, $status);
    }

    /**
     * Copy one version of an object inside the bucket, without a transfer through the portal.
     *
     * @return bool False if the service does not offer this operation.
     */
    public function copy(string $source, string $target, string $tag): bool
    {
        try {
            $xml = $this->request('PUT', $target, [
                'X-Amz-Copy-Source' => '/' . $this->bucket . '/' . self::encode($source),
                'X-Amz-Copy-Source-If-Match' => $tag, 'If-None-Match' => '*',
            ])->getContent();
        } catch (ServerExceptionInterface $e) {
            return $e->getResponse()->getStatusCode() === 501 ? false : throw $e;
        }
        try {
            // A copy can fail after the service has already sent status 200.
            $result = XMLDocument::createFromString($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } catch (DOMException | ValueError) {
            $result = null;
        }
        if ($result?->documentElement?->localName !== 'CopyObjectResult') {
            throw new StorageException(__('Move not confirmed. Refresh WIP and Trash.'));
        }

        return true;
    }

    /**
     * @return resource
     */
    public function download(string $path, int $size, array $headers)
    {
        return FileTransfer::receive($this->http, $this->request('GET', $path, $headers), $size);
    }
}
