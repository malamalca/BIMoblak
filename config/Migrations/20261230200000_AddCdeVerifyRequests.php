<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeVerifyRequests extends BaseMigration
{
    /**
     * A full check can take hours. The portal queues it for the command instead of running it in a request.
     */
    public function change(): void
    {
        $this->table('cde_spaces')
            ->addColumn('verify_requested', 'boolean', ['default' => false])
            ->update();
    }
}
