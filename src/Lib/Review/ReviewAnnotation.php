<?php
declare(strict_types=1);

namespace App\Lib\Review;

use App\Lib\StorageException;
use App\Lib\Viewer\AnnotatableInterface;
use App\Lib\Viewer\ViewerRegistry;
use Cake\Datasource\EntityInterface;

final readonly class ReviewAnnotation
{
    /**
     * @param array<string, mixed> $anchor
     * @param string|null $snapshot Re-encoded PNG for BCF.
     */
    public function __construct(public array $anchor, public ?string $snapshot = null)
    {
    }

    /**
     * The protected revision determines the allowed payload, independently of client input.
     */
    public static function parse(string|EntityInterface $file, mixed $input): self
    {
        $viewer = ViewerRegistry::resolve($file);
        if (!$viewer instanceof AnnotatableInterface || !is_string($input) || strlen($input) > 1500000) {
            throw new StorageException(__('Select a point on the submitted document.'));
        }
        $data = json_decode($input, true, 6);
        if (!is_array($data)) {
            throw new StorageException(__('Select a point on the submitted document.'));
        }

        return $viewer->parseAnnotation($data);
    }
}
