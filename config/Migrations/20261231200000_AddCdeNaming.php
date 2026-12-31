<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeNaming extends BaseMigration
{
    /**
     * Projects without naming rules keep accepting any document number.
     */
    public function change(): void
    {
        $this->table('cde_spaces')
            ->addColumn('naming', 'text', ['null' => true])
            ->update();
        $this->table('cde_documents')
            ->addColumn('classification', 'string', ['limit' => 64, 'null' => true])
            ->update();
    }
}
