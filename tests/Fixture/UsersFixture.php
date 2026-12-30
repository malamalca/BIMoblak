<?php
namespace App\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;

class UsersFixture extends TestFixture
{
    public array $records = [
        ['id' => USER_ADMIN, 'company_id' => COMPANY_FIRST, 'name' => 'Admin User', 'email' => 'admin@example.test',
            'password' => 'unusable', 'role' => 'admin'],
        ['id' => USER_COMMON, 'company_id' => COMPANY_FIRST, 'name' => 'Regular User', 'email' => 'user@arhim.si',
            'password' => 'unusable', 'role' => 'member'],
    ];
}
