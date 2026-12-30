<?php
namespace App\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;

/**
 * ProjectsFixture
 */
class ProjectsFixture extends TestFixture
{
    /**
     * Records
     *
     * @var array
     */
    public array $records = [
        [
            'id' => '4dd53305-9715-4be4-b169-20defe113d2a',
            'owner_id' => COMPANY_FIRST,
            'no' => '2022-01',
            'title' => 'First Project Title',
            'active' => 1,
        ],
        [
            'id' => '4dd53305-9715-4be4-b169-20defe113d2b',
            'owner_id' => COMPANY_FIRST,
            'no' => '2022-02',
            'title' => 'Second Project Title',
            'active' => 1,
        ],
    ];
}
