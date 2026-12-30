<?php
declare(strict_types=1);

use Migrations\BaseMigration;


class CreateOAuthTables extends BaseMigration
{
    
    public function up(): void
    {
        $this->table('mcp_clients', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('name', 'string', ['limit' => 200, 'null' => false])
            ->addColumn('redirect_uris', 'json', ['null' => false])
            ->addColumn('last_used', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['null' => false])
            ->create();

        $this->table('mcp_grants', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('user_id', 'uuid', ['null' => false])

            ->addColumn('client_id', 'uuid', ['null' => true, 'default' => null])

            ->addColumn('scope', 'string', ['limit' => 10, 'null' => false])
            ->addColumn('label', 'string', ['limit' => 200, 'null' => false])
            ->addColumn('last_used', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('expires', 'datetime', ['null' => false])
            ->addColumn('revoked', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addColumn('modified', 'datetime', ['null' => false])
            ->addForeignKey('user_id', 'users', 'id', ['delete' => 'CASCADE'])
            ->addForeignKey('client_id', 'mcp_clients', 'id')
            ->create();

        $this->table('oauth_tokens', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('user_id', 'uuid', ['null' => false])
            ->addColumn('grant_id', 'uuid', ['null' => false])

            ->addColumn('kind', 'string', ['limit' => 10, 'null' => false])
            ->addColumn('token_hash', 'char', ['limit' => 64, 'null' => false])
            ->addColumn('expires', 'datetime', ['null' => false])

            ->addColumn('used', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('created', 'datetime', ['null' => false])
            ->addIndex(['token_hash'], ['name' => 'uq_oauth_tokens_hash', 'unique' => true])
            ->addForeignKey('grant_id', 'mcp_grants', 'id', ['delete' => 'CASCADE'])
            ->addIndex(['user_id'], ['name' => 'idx_oauth_tokens_user'])
            ->create();
    }

    
    public function down(): void
    {
        $this->table('oauth_tokens')->drop()->save();
        $this->table('mcp_grants')->drop()->save();
        $this->table('mcp_clients')->drop()->save();
    }
}
