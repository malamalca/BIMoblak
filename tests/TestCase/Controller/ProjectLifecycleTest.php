<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Model\Table\ProjectsTable;
use App\Test\TestCase\RenderedFormTrait;
use Cake\Event\EventInterface;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\Utility\Text;
use Dom\HTMLDocument;

class ProjectLifecycleTest extends CdeTestCase
{
    use RenderedFormTrait;

    public function testArchiveAndReactivateFromSignedForms(): void
    {
        $this->link();
        $this->get('/');
        $this->assertResponseContains('/projects/view/' . self::PROJECT);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(4, $page->querySelectorAll('nav.primary a > svg[aria-hidden="true"]'));
        $this->assertSame('Projekti', trim($page->querySelector('nav.primary a[aria-current]')->textContent));
        $this->get('/projects/view/' . self::PROJECT);
        $this->submitRenderedForm('form[action*="/projects/archive/"]', []);
        $this->assertRedirectContains('archive=1');
        $this->assertFalse($this->fetchTable('Projects')->get(self::PROJECT)->active);
        $this->get('/');
        $this->assertResponseContains('First Project Title');
        $this->assertResponseNotContains('Second Project Title');
        $this->get('/?archive=1');
        $this->assertResponseNotContains('First Project Title');
        $this->assertResponseContains('Second Project Title');
        $this->get('/documents/index/' . self::PROJECT);
        $this->assertResponseOk();
        $this->get('/projects/view/' . self::PROJECT);
        $this->submitRenderedForm('form[action*="/projects/restore/"]', []);
        $this->assertRedirect('/');
        $this->assertTrue($this->fetchTable('Projects')->get(self::PROJECT)->active);
        $this->get('/');
        $this->assertResponseContains('Second Project Title');
        $this->get('/?archive=1');
        $this->assertResponseContains('Ni arhiviranih projektov');
    }

    public function testMemberCanOnlyReadAssignedArchive(): void
    {
        $this->link();
        $this->fetchTable('ProjectsUsers')->updateAll([
            'cde_role' => 'manager', 'cde_stages' => ['PZI'],
        ], ['user_id' => USER_COMMON]);
        $projects = $this->fetchTable('Projects');
        $projects->updateAll(['active' => false], ['owner_id' => COMPANY_FIRST]);
        $this->login(USER_COMMON);
        $this->get('/');
        $this->assertResponseContains('Ni aktivnih projektov');
        $this->get('/?archive=1');
        $this->assertResponseContains('Second Project Title');
        $this->assertResponseNotContains('First Project Title');
        $this->assertResponseNotContains('Upravljaj');
        $this->get('/projects/view/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Ponovno aktiviraj');
        $this->assertResponseNotContains('Izbriši projekt');
        $this->get('/documents/index/' . self::PROJECT);
        $this->assertResponseOk();
        $this->post('/projects/export-folder/' . self::PROJECT . '/PZI', ['path' => 'ARC', 'enabled' => '1']);
        $this->assertResponseCode(403);
        foreach (['archive', 'restore', 'delete'] as $action) {
            $this->post('/projects/' . $action . '/' . self::PROJECT, ['confirm_no' => '2022-02']);
            $this->assertResponseCode(403);
        }
        $this->assertFalse($projects->get(self::PROJECT)->active);
    }

    public function testDeletionRequiresPostAndMatchingNumber(): void
    {
        $this->login(USER_ADMIN);
        foreach (['archive', 'restore', 'delete'] as $action) {
            $this->get('/projects/' . $action . '/' . self::PROJECT);
            $this->assertResponseCode(405);
        }
        $this->post('/projects/delete/' . self::PROJECT, ['confirm_no' => '2022-01']);
        $this->assertRedirectContains('/projects/view/' . self::PROJECT);
        $this->assertTrue($this->fetchTable('Projects')->get(self::PROJECT)->active);
        $this->assertTrue($this->fetchTable('ProjectsUsers')->exists(['project_id' => self::PROJECT]));
        $this->post('/projects/delete/' . self::PROJECT, ['confirm_no' => '2022-02']);
        $this->assertRedirect('/');
        $this->assertFalse($this->fetchTable('Projects')->exists(['id' => self::PROJECT]));
    }

    public function testRetentionDateBlocksDeletion(): void
    {
        $projects = $this->fetchTable(ProjectsTable::class);
        $today = Date::today();
        $edit = '/projects/edit/' . self::PROJECT;
        $view = '/projects/view/' . self::PROJECT;
        $remove = '/projects/delete/' . self::PROJECT;
        $data = ['no' => '2022-02', 'title' => 'Second Project Title', 'active' => '1'];
        $retain = fn(string $date) => $this->post($edit, $data + ['retain_until' => $date]);
        $saved = static fn() => $projects->get(self::PROJECT)->retain_until?->format('Y-m-d');
        $this->login(USER_ADMIN);
        $this->get($edit);
        $this->submitRenderedForm('form[action*="/projects/edit/"]', $data + ['retain_until' => $today->format('Y-m-d')]);
        $this->assertRedirect($view);
        $this->assertSame($today->format('Y-m-d'), $saved());
        $this->enableSecurityToken();

        // The last day still counts, also when the project is archived or a stale page asks for deletion.
        $this->post('/projects/archive/' . self::PROJECT);
        $this->get($view);
        $this->assertResponseContains('Hramba do ' . $today->i18nFormat('d. M. yyyy'));
        $this->assertResponseNotContains('/projects/delete/');
        $this->post($remove, ['confirm_no' => '2022-02']);
        $this->assertRedirect($view);
        $stale = $projects->get(self::PROJECT);
        $stale->retain_until = null;
        $this->assertFalse($projects->deleteProject($stale));
        $this->assertTrue($projects->exists(['id' => self::PROJECT]));

        // A company administrator can only extend a running date.
        $later = $today->addYears(10)->format('Y-m-d');
        $retain($later);
        $this->assertSame($later, $saved());
        foreach (['', $today->format('Y-m-d'), $today->subDays(1)->format('Y-m-d'), 'jutri', '2026-02-31'] as $date) {
            $retain($date);
            $this->assertResponseOk();
            $this->assertSame($later, $saved(), $date);
        }
        $this->post($edit, ['title' => 'Nov naziv'] + $data);
        $this->assertRedirect($view);
        $this->assertSame($later, $saved());

        // A system administrator can correct a wrong date.
        $this->fetchTable('Users')->updateAll(['role' => 'system', 'company_id' => null], ['id' => USER_ADMIN]);
        $this->login(USER_ADMIN);
        $retain($today->subDays(1)->format('Y-m-d'));
        $this->assertRedirect($view);
        $this->get($view);
        $this->assertResponseContains('/projects/delete/');
        $this->post($remove, ['confirm_no' => '2022-02']);
        $this->assertFalse($projects->exists(['id' => self::PROJECT]));
    }

    public function testFailedProjectDeleteRestoresDependentRows(): void
    {
        $this->link();
        $projects = $this->fetchTable(ProjectsTable::class);
        $events = $projects->getEventManager();
        $veto = function (EventInterface $event): void {
            $this->assertFalse($this->fetchTable('Spaces')->exists(['project_id' => self::PROJECT]));
            $event->setResult(false);
            $event->stopPropagation();
        };
        $events->on('Model.beforeDelete', $veto);
        try {
            $this->assertFalse($projects->deleteProject($projects->get(self::PROJECT)));
        } finally {
            $events->off('Model.beforeDelete', $veto);
        }
        $this->assertTrue($projects->exists(['id' => self::PROJECT]));
        $this->assertTrue($this->fetchTable('Spaces')->exists(['project_id' => self::PROJECT]));
        $this->assertTrue($this->fetchTable('ProjectsUsers')->exists(['project_id' => self::PROJECT]));
    }

    public function testDeleteArchivedProjectWithReviewHistory(): void
    {
        $this->linkLegacy();
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->post('/projects/permissions/' . self::PROJECT . '/' . USER_ADMIN, [
            'username' => 'my.account', 'enabled' => '1',
        ]);
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Review.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $this->post('/revisions/submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum, 'reviewer_id' => USER_COMMON,
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $links = $this->fetchTable('StageLinks');
        $links->saveOrFail($links->newEntity([
            'project_id' => self::PROJECT, 'stage' => 'DGD', 'revision_id' => $revision->id,
            'actor_id' => USER_ADMIN, 'created' => DateTime::now(),
        ]));
        /** @var \App\Model\Table\HandoversTable $handovers */
        $handovers = $this->fetchTable('Handovers');
        $handovers->approve(self::PROJECT, 'PZI', 'PZI', null, [$revision->id], USER_COMMON, USER_ADMIN);
        $sources = $this->fetchTable('SourceLinks');
        $source = $sources->saveOrFail($sources->newEntity([
            'id' => Text::uuid(), 'source_project' => Text::uuid(), 'actor_id' => USER_ADMIN, 'credential' => 'test',
        ]));
        $this->fetchTable('Documents')->updateAll(['source_link' => $source->id], ['id' => $revision->document_id]);
        $this->post('/projects/create/' . self::OTHER);
        $this->post('/projects/archive/' . self::PROJECT);
        $tables = [
            'ProjectsUsers', 'Entries', 'Documents', 'Revisions', 'ActivityLogs', 'ReviewEvents',
            'Notifications', 'SmbAssignments', 'StageLinks', 'SourceLinks', 'Handovers',
        ];
        foreach ($tables as $table) {
            $this->assertGreaterThan(0, $this->fetchTable($table)->find()->count(), $table);
        }
        $tree = $this->tree;
        $this->get('/projects/view/' . self::PROJECT);
        $this->submitRenderedForm('form[action*="/projects/delete/"]', ['confirm_no' => '2022-02']);
        $this->assertRedirectContains('archive=1');
        foreach ($tables as $table) {
            $this->assertSame(0, $this->fetchTable($table)->find()->count(), $table);
        }
        $this->assertFalse($this->fetchTable('Projects')->exists(['id' => self::PROJECT]));
        $this->assertFalse($this->fetchTable('Spaces')->exists(['project_id' => self::PROJECT]));
        $this->assertTrue($this->fetchTable('Projects')->exists(['id' => self::OTHER]));
        $this->assertTrue($this->fetchTable('Spaces')->exists(['project_id' => self::OTHER]));
        $this->assertTrue($this->fetchTable('SynologyAccounts')->exists(['user_id' => USER_ADMIN]));
        $this->assertSame($tree, $this->tree);
    }
}
