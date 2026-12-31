<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class LinkReviewThreads extends BaseMigration
{
    /**
     * A source can have only one successor or final disposition, even across skipped reviews.
     */
    public function change(): void
    {
        $this->table('cde_review_events')
            ->addColumn('source_annotation_id', 'integer', ['null' => true])
            ->addColumn('root_annotation_id', 'integer', ['null' => true])
            ->addColumn('needs_location', 'boolean', ['default' => false])
            ->addIndex(['source_annotation_id'], ['unique' => true])
            ->update();
    }
}
