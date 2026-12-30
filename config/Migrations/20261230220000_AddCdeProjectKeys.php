<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdeProjectKeys extends BaseMigration
{
    private const TABLES = [
        'cde_spaces', 'cde_entries', 'cde_documents', 'cde_activity_logs', 'cde_stage_links',
    ];

    /**
     * Refuse to guess what to do with records of a missing project. Nothing is deleted here.
     */
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            $row = $this->fetchRow(
                "SELECT COUNT(*) AS orphans FROM $table WHERE project_id NOT IN (SELECT id FROM projects)",
            );
            if ((int)$row['orphans'] > 0) {
                throw new RuntimeException(sprintf(
                    'Table %s has %d records without a project. Check them before running this migration again.',
                    $table,
                    $row['orphans'],
                ));
            }
        }
        foreach (self::TABLES as $table) {
            $this->table($table)->addForeignKey('project_id', 'projects', 'id')->update();
        }
    }

    /**
     * Remove the constraints only.
     */
    public function down(): void
    {
        foreach (self::TABLES as $table) {
            $this->table($table)->dropForeignKey('project_id')->update();
        }
    }
}
