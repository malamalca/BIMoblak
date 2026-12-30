<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\Journal;
use Cake\Http\Response;
use Laminas\Diactoros\Stream;

/** Send a project file. An immutable file also supports resuming an interrupted download. */
trait FileResponseTrait
{
    /**
     * Only a file with a known checksum accepts a range, since its content can never change between two requests.
     *
     * @param resource $stream
     */
    private function sendFile(Response $response, $stream, string $path, int $size, ?string $checksum): Response
    {
        $response = $response->withBody(new Stream($stream))
            ->withDownload(basename($path))
            ->withType('application/octet-stream')
            ->withLength($size);
        if ($checksum === null) {
            return $response;
        }
        $response = $response->withHeader('Accept-Ranges', 'bytes')->withHeader('ETag', '"' . $checksum . '"');
        $range = $this->requestedRange($size, $checksum);
        if ($range === null) {
            return $response;
        }
        if ($range === []) {
            return $response->withStatus(416)->withHeader('Content-Range', 'bytes */' . $size)
                ->withLength(0)->withStringBody('');
        }
        [$first, $last] = $range;

        // The response emitter sends only the part named in Content-Range.
        return $response->withStatus(206)->withLength($last - $first + 1)
            ->withHeader('Content-Range', sprintf('bytes %d-%d/%d', $first, $last, $size));
    }

    /**
     * Return the first and last byte, an empty array for an impossible range or null for the whole file.
     */
    private function requestedRange(int $size, string $checksum): ?array
    {
        $condition = $this->request->getHeaderLine('If-Range');
        if (
            ($condition !== '' && $condition !== '"' . $checksum . '"') ||
            !preg_match('/^bytes=(\d{0,18})-(\d{0,18})$/D', $this->request->getHeaderLine('Range'), $match) ||
            ($match[1] === '' && $match[2] === '')
        ) {
            return null;
        }
        if ($match[1] === '') {
            $length = min($size, (int)$match[2]);

            return $length ? [$size - $length, $size - 1] : [];
        }
        $first = (int)$match[1];
        $last = $match[2] === '' ? $size - 1 : min($size - 1, (int)$match[2]);

        return $first > $last ? [] : [$first, $last];
    }

    /**
     * Log a resumed download once. A client cannot avoid the log by skipping the first byte.
     */
    private function firstRead(string $actor, int $size, string $checksum): bool
    {
        $range = $this->requestedRange($size, $checksum);

        return $range !== [] && Journal::firstRead($actor, $checksum, ($range[0] ?? 0) === 0);
    }
}
