<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use App\Lib\CdeRole;
use App\Lib\Review\ReviewPolicy;
use App\Lib\Review\ReviewWorkflow;
use Cake\ORM\Entity;
use PHPUnit\Framework\TestCase;

final class ReviewPolicyTest extends TestCase
{
    public function testAssignmentAndPublicationAreSeparatePermissions(): void
    {
        $revision = new Entity([
            'number' => 2, 'author_id' => 'author', 'reviewer_id' => 'assigned',
            'document' => new Entity(['latest' => 2, 'shared' => 1, 'published' => 0]),
        ]);
        $reviewer = CdeRole::Reviewer;
        $manager = CdeRole::Manager;
        $this->assertTrue(ReviewPolicy::canRelease($revision, $reviewer, 'assigned', true, 'shared', false));
        $this->assertFalse(ReviewPolicy::canRelease($revision, $reviewer, 'assigned', true, 'published', true));
        $this->assertFalse(ReviewPolicy::canRelease($revision, $manager, 'other', true, 'published', true));

        $revision->reviewer_id = null;
        $this->assertTrue(ReviewPolicy::canDecide($revision, $manager, 'author', false));
        $this->assertFalse(ReviewPolicy::canDecide($revision, $manager, 'author', true));
        $this->assertTrue(ReviewPolicy::canRelease($revision, $manager, 'other', true, 'published', true));
        $revision->document->latest = 3;
        $this->assertFalse(ReviewWorkflow::pending($revision));
        $this->assertFalse(ReviewPolicy::canDecide($revision, $manager, 'other', false));
    }
}
