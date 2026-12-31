<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * A project without a date can be deleted as before.
 * The table builder recreates the table in SQLite, which breaks the keys of dependent tables.
 */
class AddProjectRetention extends BaseMigration
{
    /**
     * Add the optional date.
     */
    public function up(): void
    {
        $this->execute('ALTER TABLE projects ADD COLUMN retain_until DATE NULL');
    }

    /**
     * Remove the date and with it the protection.
     */
    public function down(): void
    {
        $this->execute('ALTER TABLE projects DROP COLUMN retain_until');
    }
}
