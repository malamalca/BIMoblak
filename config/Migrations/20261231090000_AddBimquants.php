<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddBimquants extends BaseMigration
{
    public function up(): void
    {
        $this->table('bimcomposites_links')->rename('source_links')->update();
        $this->table('source_links')
            ->addColumn('category_id', 'uuid', ['null' => true])
            ->addColumn('with_prices', 'boolean', ['default' => false])
            ->update();
        $this->table('cde_documents')->renameColumn('composites_link', 'source_link')->update();
        $this->table('cde_revisions')->renameColumn('composites_id', 'source_revision')->update();
        $this->table('cde_documents')->addColumn('source_type', 'string', ['limit' => 24, 'null' => true])->update();
        $this->execute("UPDATE cde_documents SET source_type = 'BIMcomposites' WHERE source_link IS NOT NULL");
    }

    public function down(): void
    {
        if ($this->fetchRow("SELECT id FROM cde_documents WHERE source_type = 'BIMquants'")) {
            throw new RuntimeException('Cannot roll back with BIMquants documents.');
        }
        $this->table('cde_documents')->removeColumn('source_type')->update();
        $this->table('cde_documents')->renameColumn('source_link', 'composites_link')->update();
        $this->table('cde_revisions')->renameColumn('source_revision', 'composites_id')->update();
        $this->table('source_links')->removeColumn('category_id')->removeColumn('with_prices')->update();
        $this->table('source_links')->rename('bimcomposites_links')->update();
    }
}
