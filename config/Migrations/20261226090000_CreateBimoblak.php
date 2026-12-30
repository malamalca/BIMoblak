<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class CreateBimoblak extends BaseMigration
{
    public function change(): void
    {
        $uuid = ['id' => false, 'primary_key' => ['id']];
        $this->table('companies', $uuid)
            ->addColumn('id', 'uuid')
            ->addColumn('name', 'string')
            ->addColumn('active', 'boolean', ['default' => true])
            ->addIndex(['name'], ['unique' => true])
            ->create();

        $this->table('users', $uuid)
            ->addColumn('id', 'uuid')
            ->addColumn('company_id', 'uuid', ['null' => true])
            ->addColumn('name', 'string')
            ->addColumn('email', 'string')
            ->addColumn('password', 'string')
            ->addColumn('role', 'string', ['default' => 'member'])
            ->addColumn('active', 'boolean', ['default' => true])
            ->addColumn('session_version', 'integer', ['default' => 1])
            ->addIndex(['email'], ['unique' => true])
            ->addForeignKey('company_id', 'companies', 'id')
            ->create();

        $this->table('projects', $uuid)
            ->addColumn('id', 'uuid')
            ->addColumn('owner_id', 'uuid')
            ->addColumn('no', 'string', ['limit' => 64])
            ->addColumn('title', 'string')
            ->addColumn('active', 'boolean', ['default' => true])
            ->addIndex(['owner_id', 'no'], ['unique' => true])
            ->addForeignKey('owner_id', 'companies', 'id')
            ->create();

        $this->table('projects_users', $uuid)
            ->addColumn('id', 'uuid')
            ->addColumn('project_id', 'uuid')
            ->addColumn('user_id', 'uuid')
            ->addColumn('cde_role', 'string', ['null' => true])
            ->addColumn('cde_discipline', 'string', ['null' => true])
            ->addColumn('cde_stages', 'text', ['null' => true])
            ->addIndex(['project_id', 'user_id'], ['unique' => true])
            ->addForeignKey('project_id', 'projects', 'id')
            ->addForeignKey('user_id', 'users', 'id')
            ->create();

        $this->table('mcp_tokens', $uuid)
            ->addColumn('id', 'uuid')
            ->addColumn('user_id', 'uuid')
            ->addColumn('name', 'string')
            ->addColumn('scope', 'string')
            ->addColumn('digest', 'string', ['limit' => 64])
            ->addColumn('expires', 'datetime')
            ->addIndex(['digest'], ['unique' => true])
            ->addForeignKey('user_id', 'users', 'id')
            ->create();
    }
}
