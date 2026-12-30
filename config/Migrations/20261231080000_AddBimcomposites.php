<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddBimcomposites extends BaseMigration
{
    public function change(): void
    {
        $this->table('cde_documents')
            ->addColumn('composites_link', 'uuid', ['null' => true])
            ->addIndex(['composites_link'], ['unique' => true])
            ->update();
        $this->table('cde_revisions')
            ->addColumn('composites_id', 'uuid', ['null' => true])
            ->addIndex(['document_id', 'composites_id'], ['unique' => true])
            ->update();
        $this->table('bimcomposites_links', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid')
            ->addColumn('source_project', 'uuid')
            ->addColumn('phase', 'string', ['limit' => 20, 'default' => ''])
            ->addColumn('actor_id', 'uuid')
            ->addColumn('credential', 'text')
            ->addColumn('active', 'boolean', ['default' => true])
            ->addColumn('synced', 'datetime', ['null' => true])
            ->create();
    }
}
