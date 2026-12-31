<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

use App\Lib\LinkedDocuments;
use App\Lib\Review\ReviewAnnotation;
use App\Lib\StorageException;
use Cake\Datasource\EntityInterface;

final readonly class CompositeViewer implements AnnotatableInterface
{
    /**
     * The registry supplies an authorized linked revision, never a file path.
     */
    public function __construct(private EntityInterface $revision)
    {
    }

    /**
     * @inheritDoc
     */
    public function supports(string $path): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function element(): string
    {
        return 'bimcomposites';
    }

    /**
     * @inheritDoc
     */
    public function mode(): AnnotationMode
    {
        return AnnotationMode::Composite;
    }

    /**
     * Use the same one-based layer numbers as the printed, immutable issue.
     * Feeds without construction IDs retain their position within that issue.
     */
    public function targets(array $item, int $index): array
    {
        $composite = (string)($item['id'] ?? 'index:' . $index);
        $label = $item['code'] . ' · ' . mb_substr($item['name'], 0, 120);
        $targets = [['composite' => $composite, 'layer' => null, 'quote' => $label]];
        foreach ($item['layers'] as $row) {
            if (isset($row['heading'])) {
                continue;
            }
            $layer = count($targets);
            $quote = $label . ' · Sloj ' . $layer . ' · ' . mb_substr(trim($row['code'] . ' ' . $row['text']), 0, 180);
            $targets[] = compact('composite', 'layer', 'quote');
        }

        return $targets;
    }

    /**
     * Verify the target and its description against this exact issue before storing either.
     */
    public function parseAnnotation(array $data): ReviewAnnotation
    {
        $error = new StorageException(__('Izberite sestavo ali sloj v tej izdaji.'));
        $layer = $data['layer'] ?? null;
        if (
            !is_string($data['composite'] ?? null) || !array_key_exists('layer', $data) ||
            ($layer !== null && (!is_int($layer) || $layer < 1)) ||
            !is_string($data['quote'] ?? null) || count($data) !== 3
        ) {
            throw $error;
        }
        $items = (new LinkedDocuments(LinkedDocuments::COMPOSITES))->content($this->revision);
        foreach ($items as $index => $item) {
            $target = $this->targets($item, $index)[$layer ?? 0] ?? null;
            if ($target && $target['composite'] === $data['composite'] && $target['quote'] === $data['quote']) {
                return new ReviewAnnotation($target);
            }
        }

        throw $error;
    }

    /**
     * @inheritDoc
     */
    public function annotationLabel(array $anchor): string
    {
        return $anchor['quote'];
    }
}
