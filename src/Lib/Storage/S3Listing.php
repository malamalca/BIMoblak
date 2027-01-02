<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\StorageException;
use Dom\Element;
use Dom\XMLDocument;
use DOMException;
use ValueError;

/**
 * One ListObjectsV2 page. An empty name represents the zero-byte marker for the prefix itself.
 */
final readonly class S3Listing
{
    /**
     * @var list<\App\Lib\Storage\StorageItem>
     */
    public array $items;
    public string $next;

    /**
     * Refuse damaged or unrelated responses before the scanner can interpret missing entries as removals.
     */
    public function __construct(string $xml, string $prefix)
    {
        $error = __('Incomplete S3 listing. Try again.');
        try {
            $document = XMLDocument::createFromString($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } catch (DOMException | ValueError $e) {
            throw new StorageException($error, 0, $e);
        }
        $root = $document->documentElement;
        if (!$root || $root->localName !== 'ListBucketResult' || $document->doctype) {
            throw new StorageException($error);
        }
        $truncated = self::value($root, 'IsTruncated');
        $this->next = $truncated === 'true' ? self::value($root, 'NextContinuationToken') : '';
        if (
            self::value($root, 'Prefix') !== $prefix || !in_array($truncated, ['true', 'false'], true) ||
            ($truncated === 'true' && $this->next === '')
        ) {
            throw new StorageException($error);
        }
        $items = [];
        foreach ($root->children as $node) {
            $folder = $node->localName === 'CommonPrefixes';
            if (!$folder && $node->localName !== 'Contents') {
                continue;
            }
            $key = self::value($node, $folder ? 'Prefix' : 'Key');
            $name = substr($key, strlen($prefix), $folder ? -1 : null);
            if (
                !str_starts_with($key, $prefix) || str_contains($name, '/') ||
                ($folder && ($key === $prefix || !str_ends_with($key, '/')))
            ) {
                throw new StorageException($error);
            }
            if ($folder && $name === '') {
                // A key with a double slash has no usable name. It still counts as content of this folder.
                $name = '/';
            }
            $size = $mtime = null;
            if (!$folder) {
                $bytes = self::value($node, 'Size');
                $mtime = strtotime(self::value($node, 'LastModified'));
                if (!ctype_digit($bytes) || $mtime === false || ($name === '' && (int)$bytes !== 0)) {
                    throw new StorageException($error);
                }
                $size = (int)$bytes;
            }
            $items[] = new StorageItem($name, '/' . $prefix . $name, $folder, $size, $mtime);
        }
        $count = self::value($root, 'KeyCount');
        if (($count !== '' && $count !== (string)count($items)) || (!$items && $this->next !== '')) {
            throw new StorageException($error);
        }
        $this->items = $items;
    }

    /**
     * Read only direct children. A CommonPrefixes/Prefix must never stand in for the requested Prefix.
     */
    private static function value(Element $node, string $name): string
    {
        foreach ($node->children as $child) {
            if ($child->localName === $name) {
                return $child->textContent;
            }
        }

        return '';
    }
}
