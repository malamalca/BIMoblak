<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Lib\FileQuarantine;

class QuarantineTest extends CdeTestCase
{
    private const BASE = '/Projects/Building/';
    private const PATH = '_CDE_STORAGE/PZI/ARC/Plan/R01/Plan.pdf';
    private const ACTION = '/projects/quarantine/' . self::PROJECT;

    private function inventory(string $path = self::PATH): string
    {
        $this->link();
        foreach (['02_DGD', '03_PZI'] as $folder) {
            $this->tree[self::BASE . $folder . '/03_PUBLISHED'] = [];
        }
        $this->tree[self::BASE . '_CDE_STORAGE'] = [];
        $folder = self::BASE . dirname($path);
        $this->tree[$folder][basename($path)] = 4;
        $this->contents[self::BASE . $path] = 'data';
        while (dirname($folder) !== rtrim(self::BASE, '/')) {
            $this->tree[dirname($folder)][basename($folder)] = null;
            $folder = dirname($folder);
        }
        $this->verify();
        $report = $this->fetchTable('Spaces')->get(self::PROJECT)->integrity_report;
        $this->assertSame([['unregistered', $path]], $report['issues']);

        return $report['candidates'][0]['id'];
    }

    public function testAdministratorMovesOneFileAndRechecks(): void
    {
        $path = '_CDE_STORAGE/PZI/ARC/Poročilo/R01/Poročilo.md';
        $file = $this->inventory($path);
        $this->get('/');
        $this->assertResponseContains('/projects/storage/' . self::PROJECT . '#integrity');
        $this->get('/projects/overview/' . self::PROJECT);
        $this->assertResponseContains('/projects/verify/' . self::PROJECT);
        $this->assertResponseContains(__('{0} verified · {1} issues', 0, 1));
        $this->get('/projects/storage/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains($path);
        $this->assertResponseContains(self::ACTION);
        $this->assertResponseContains($file);
        $this->post(self::ACTION, compact('file'));
        $this->assertRedirect();
        $target = FileQuarantine::ROOT . '/' . $file . '/' . $path;
        $this->assertSame('data', $this->contents[self::BASE . $target]);
        $this->assertArrayNotHasKey(self::BASE . $path, $this->contents);
        $spaces = $this->fetchTable('Spaces');
        $this->assertTrue($spaces->get(self::PROJECT)->verify_requested);
        $this->assertTrue($this->fetchTable('ActivityLogs')->exists([
            'action' => 'quarantined', 'actor_id' => USER_ADMIN, 'path' => $target,
        ]));
        $this->get('/projects/storage/' . self::PROJECT);
        $this->assertResponseContains($target);
        $this->assertResponseNotContains(self::ACTION);
        $this->tree[self::BASE . '_CDE_STORAGE']['_QUARANTINE'] = null;
        $this->verify();
        $this->assertSame(0, $spaces->get(self::PROJECT)->integrity_report['count']);
        $this->get('/projects/storage/' . self::PROJECT);
        $this->assertResponseContains($target);
        $this->assertResponseContains('Admin User');
        $this->assertSame([], $this->deleted);
    }

    public function testNoArbitraryPathsStaleReportsOrChangedFiles(): void
    {
        $path = '03_PZI/03_PUBLISHED/ARC/Old.pdf';
        $file = $this->inventory($path);
        $this->get(self::ACTION);
        $this->assertResponseCode(405);
        $this->post(self::ACTION, ['file' => '../01_WIP/ARC/Plan.pdf']);
        $this->assertRedirect();
        $this->verify();
        $this->post(self::ACTION, compact('file'));
        $this->assertRedirect();
        $spaces = $this->fetchTable('Spaces');
        $file = $spaces->get(self::PROJECT)->integrity_report['candidates'][0]['id'];
        $this->modified[self::BASE . $path] = 501;
        $this->post(self::ACTION, compact('file'));
        $this->assertRedirect();
        $this->assertSame('data', $this->contents[self::BASE . $path]);
        $this->assertFalse($spaces->get(self::PROJECT)->verify_requested);
        $this->assertFalse($this->fetchTable('ActivityLogs')->exists(['action' => 'quarantined']));
        $this->login(USER_COMMON);
        $this->post(self::ACTION, compact('file'));
        $this->assertResponseCode(403);
    }

    public function testSubmissionSinceInventoryProtectsSnapshot(): void
    {
        $file = $this->inventory();
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->assertSame(self::PATH, $revision->storage_path);
        $this->post(self::ACTION, compact('file'));
        $this->assertRedirect();
        $this->assertSame('data', $this->contents[self::BASE . self::PATH]);
        $this->assertFalse($this->fetchTable('ActivityLogs')->exists(['action' => 'quarantined']));
    }

    public function testExistingQuarantineFileIsNeverReplaced(): void
    {
        $file = $this->inventory();
        $target = self::BASE . FileQuarantine::ROOT . '/' . $file . '/' . self::PATH;
        $this->tree[dirname($target)][basename($target)] = 4;
        $this->contents[$target] = 'keep';
        $this->post(self::ACTION, compact('file'));
        $this->assertRedirect();
        $this->assertSame('keep', $this->contents[$target]);
        $this->assertSame('data', $this->contents[self::BASE . self::PATH]);
        $this->assertFalse($this->fetchTable('ActivityLogs')->exists(['action' => 'quarantined']));
    }

    public function testOldReportAndRestrictedAccess(): void
    {
        $file = $this->inventory();
        $spaces = $this->fetchTable('Spaces');
        $report = $spaces->get(self::PROJECT)->integrity_report;
        unset($report['candidates']);
        $spaces->updateAll(['integrity_report' => $report], ['project_id' => self::PROJECT]);
        $this->get('/projects/storage/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains(self::PATH);
        $this->assertResponseNotContains(self::ACTION);
        $this->post(self::ACTION, compact('file'));
        $this->assertRedirect();
        $this->assertSame('data', $this->contents[self::BASE . self::PATH]);
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'manager', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get('/projects/overview/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseNotContains('/projects/verify/');
        $this->get('/projects/storage/' . self::PROJECT);
        $this->assertResponseCode(403);
    }

    public function testReleaseSinceInventoryProtectsMirror(): void
    {
        $path = '03_PZI/02_SHARED/ARC/Plan.pdf';
        $file = $this->inventory($path);
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->post('/revisions/release/' . self::PROJECT . '/' . $revision->id . '/shared');
        $this->assertSame(1, $this->fetchTable('Documents')->get($revision->document_id)->shared);
        $this->post(self::ACTION, compact('file'));
        $this->assertRedirect();
        $this->assertSame('data', $this->contents[self::BASE . $path]);
    }
}
