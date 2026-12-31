<?php
declare(strict_types=1);

namespace App\Lib\Viewer;

use App\Lib\LinkedDocuments;
use Cake\Datasource\EntityInterface;

abstract readonly class LinkedViewer implements AnnotatableInterface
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
     * Recheck the revision and the scope of its link when adding or moving a note.
     */
    protected function content(): array
    {
        return (new LinkedDocuments($this->revision->document->source_type))->content($this->revision);
    }

    /**
     * @inheritDoc
     */
    public function annotationLabel(array $anchor): string
    {
        return $anchor['quote'];
    }
}
