<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeReadRetries extends BaseMigration
{
    /**
     * Wait longer after every failed read of an unchanged export instead of downloading it each minute.
     */
    public function change(): void
    {
        $this->table('cde_entries')
            ->addColumn('read_failures', 'integer', ['default' => 0])
            ->addColumn('retry_at', 'integer', ['null' => true])
            ->update();
    }
}
