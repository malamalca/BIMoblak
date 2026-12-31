<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class CreateCdeHandovers extends BaseMigration
{
    /**
     * A handover keeps the exact revisions that were approved and the decision of the client.
     */
    public function change(): void
    {
        $this->table('cde_handovers', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid')
            ->addColumn('project_id', 'uuid')
            ->addColumn('stage', 'string', ['limit' => 24])
            ->addColumn('title', 'string', ['limit' => 255])
            ->addColumn('criteria', 'text', ['null' => true])
            ->addColumn('revisions', 'text', ['limit' => 16777215])
            ->addColumn('approved_by', 'uuid')
            ->addColumn('approved', 'datetime')
            ->addColumn('client_id', 'uuid')
            ->addColumn('decision', 'string', ['limit' => 16, 'null' => true])
            ->addColumn('comment', 'text', ['null' => true])
            ->addColumn('decided', 'datetime', ['null' => true])
            ->addIndex(['project_id', 'stage', 'approved'])
            ->addForeignKey('project_id', 'projects', 'id')
            ->create();
    }
}
