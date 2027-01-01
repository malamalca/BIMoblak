<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Test\TestCase\RenderedFormTrait;
use Cake\Core\Configure;
use Dom\HTMLDocument;

/** Roles, disciplines, SMB permissions and direct requests. */
class AccessControlTest extends CdeTestCase
{
    use RenderedFormTrait;

    public function testProjectMemberFormsAndTeamTab(): void
    {
        $this->link();
        $team = '/projects/view/' . self::PROJECT . '?tab=users';
        $add = '/projects/user/' . self::PROJECT;
        $this->get('/projects/view/' . self::PROJECT . '?tab=usrs');
        $this->assertResponseContains('Dodaj sodelavca');
        $this->assertResponseNotContains('Izbriši projekt');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('.row-action[aria-label][title] use[href="#edit"]'));
        $this->assertNotNull($page->querySelector('.row-action[data-confirm-message] use[href="#remove"]'));
        $this->submitRenderedForm('form[action*="/projects/revoke/"]', []);
        $this->assertRedirect($team);
        $this->get($team);
        $this->assertResponseContains('še ni dodanih sodelavcev');
        $this->get($add);
        $this->assertResponseContains('Član podjetja');
        $this->submitRenderedForm('.member-editor form', [
            'user_id' => USER_COMMON, 'external' => '', 'cde_role' => 'contributor',
            'cde_discipline' => 'ARC', 'cde_stages' => ['PZI', 'DGD'],
        ]);
        $this->assertRedirect($team);
        $this->get($team);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(2, $page->querySelectorAll('.member-stages .tag'));
        $this->get($add . '/' . USER_COMMON);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(2, $page->querySelectorAll('.member-phases input:checked'));
        $this->assertNotNull($page->querySelector('input[value="contributor"]:checked'));
        $this->submitRenderedForm('.member-editor form', [
            'cde_role' => 'reviewer', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $this->assertRedirect($team);
        $this->login(USER_COMMON);
        $this->get($team);
        $this->assertResponseContains('Pregledovalec');
        $this->assertResponseNotContains('ARC');
        $this->assertResponseNotContains('/projects/user/');
        $this->assertResponseNotContains('/projects/revoke/');
    }

    public function testExternalMemberKeepsSelectionsAfterInvalidCode(): void
    {
        $this->link();
        $this->fetchTable('Users')->updateAll(['company_id' => self::OTHER], ['id' => USER_COMMON]);
        $this->get('/projects/view/' . self::PROJECT . '?tab=users');
        $this->submitRenderedForm('form[action*="/projects/revoke/"]', []);
        $this->get('/projects/user/' . self::PROJECT);
        $this->assertResponseNotContains('id="internal-member"');
        $fields = ['cde_role' => 'reviewer', 'cde_discipline' => '', 'cde_stages' => ['PZI']];
        $this->submitRenderedForm('.member-editor form', ['external' => 'bad-code'] + $fields);
        $this->assertResponseOk();
        $this->assertResponseContains('vnesite veljavno kodo sodelavca');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('input[value="reviewer"]:checked'));
        $this->assertNotNull($page->querySelector('input[value="PZI"]:checked'));
        $this->submitRenderedForm('.member-editor form', ['external' => USER_COMMON] + $fields);
        $this->assertRedirect('/projects/view/' . self::PROJECT . '?tab=users');
    }

    public function testUserEditIconsFollowAdministrativeAccess(): void
    {
        $this->login(USER_ADMIN);
        $this->get('/users');
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(1, $page->querySelectorAll('.user-row .row-action'));
        $edit = $page->querySelector('.user-row a[href$="/' . USER_COMMON . '"]');
        $this->assertNotNull($edit?->querySelector('svg[aria-hidden] use[href="#edit"]'));
        $this->assertSame('', trim($edit->textContent));
        $this->assertSame('Uredi uporabnika Regular User', $edit->getAttribute('aria-label'));
    }

    public function testNasAccountFormKeepsStageAndSelectedPerson(): void
    {
        $this->link();
        $url = '/projects/permissions/' . self::PROJECT . '?stage=PZI';
        $this->get($url);
        $this->assertResponseOk();
        $this->submitRenderedForm('#user-' . USER_ADMIN . ' .account-link', [
            'username' => 'project.admin', 'enabled' => '1',
        ]);
        $this->assertRedirect($url . '#user-' . USER_ADMIN);
        $this->get($url);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $record = $page->getElementById('user-' . USER_ADMIN);
        $this->assertSame('details', $record->localName);
        $this->assertStringContainsString('project.admin', $record->querySelector('summary')->textContent);
        $this->assertCount(8, $record->querySelectorAll('.grants code'));
        $this->assertNotNull($record->querySelector('details.unlink form'));
        $this->get('/projects/storage/' . self::PROJECT . '?stage=PZI');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(2, $page->querySelectorAll('.storage-checks > .settings-card'));
        $this->assertNotNull($page->querySelector('#integrity form[action*="/projects/verify/"]'));
        $this->assertNotNull($page->querySelector('.protected-folders a[href$="?stage=PZI"]'));
    }

    /**
     * Share one identity across projects but require separate, explicit opt-ins.
     */
    public function testSynologyLinkAndPreview(): void
    {
        $this->link();
        $url = '/projects/permissions/' . self::PROJECT;
        $this->get(self::URL . 'index/' . self::PROJECT);
        $this->assertResponseContains($url);
        $members = $this->fetchTable('ProjectsUsers');
        $members->updateAll([
            'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
        ], ['user_id' => USER_COMMON]);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('Regular User');
        $this->assertResponseNotContains('01_WIP/');
        $this->post($url . '/' . USER_COMMON, ['account_id' => '', 'username' => 'Janez.Novak', 'enabled' => '1']);
        $this->assertRedirect();
        $accounts = $this->fetchTable('SynologyAccounts');
        $link = $accounts->find()->where(['user_id' => USER_COMMON])->firstOrFail();
        $this->assertSame('Janez.Novak', $link->username);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('03_PZI/01_WIP/STR');
        $this->assertMatchesRegularExpression('/cde_[a-f0-9]{11}/', (string)$this->_response->getBody());
        $this->assertResponseNotContains('01_WIP/ARC');
        $this->assertResponseNotContains('02_DGD/01_WIP');
        $this->assertResponseNotContains('02_SHARED');
        $this->post($url . '/' . USER_ADMIN, ['username' => 'janez.novak', 'enabled' => '1']);
        $this->assertRedirect();
        $this->assertSame(1, $accounts->find()->count());
        $this->tree['/Projects']['Second'] = null;
        $this->tree['/Projects/Second'] = [];
        $this->post('/projects/setup/' . self::OTHER, ['folder' => 'Second', 'stages' => ['PZI']]);
        $this->assertRedirect();
        $this->post('/projects/user/' . self::OTHER, [
            'user_id' => USER_COMMON, 'cde_role' => 'manager', 'cde_stages' => ['PZI'],
        ]);
        $this->assertRedirect();
        $other = '/projects/permissions/' . self::OTHER;
        $this->get($other);
        $this->assertResponseOk();
        $this->assertResponseContains('Janez.Novak');
        $this->assertResponseNotContains('01_WIP/');
        $this->post($other . '/' . USER_COMMON, ['account_id' => $link->id, 'enabled' => '1']);
        $this->assertRedirect();
        $this->get($other);
        $this->assertResponseContains('03_PZI/01_WIP/STR');
        $this->assertResponseContains('03_PZI/01_WIP/ARC');
        $this->assertSame(4, substr_count((string)$this->_response->getBody(), '<code>cde_'));
        $this->post($url . '/' . USER_COMMON, ['account_id' => $link->id, 'enabled' => '0']);
        $this->assertRedirect();
        $this->get($url);
        $this->assertResponseNotContains('01_WIP/');
        $this->assertSame(1, $this->fetchTable('SmbAssignments')->find()->count());
        $this->post($url . '/' . USER_COMMON, ['account_id' => $link->id, 'unlink' => '1']);
        $this->assertRedirect();
        $this->assertSame(0, $accounts->find()->count());
        $this->assertSame(0, $this->fetchTable('SmbAssignments')->find()->count());
        $this->post($url . '/' . USER_COMMON, ['account_id' => $link->id, 'enabled' => '1']);
        $this->assertRedirect();
        $this->assertSame(0, $accounts->find()->count());
    }

    /**
     * The NAS sees only company plans and reports against the exact version it retrieved.
     */
    public function testDsmPermissionExchange(): void
    {
        $this->link();
        $page = '/projects/permissions/' . self::PROJECT;
        $this->post($page . '/' . USER_ADMIN, ['username' => 'my.account', 'enabled' => '1']);
        $this->assertRedirect();
        $url = 'https://localhost/sync/exchange/' . COMPANY_FIRST;
        $token = str_repeat('a', 64);
        $headers = ['X-Cde-Token' => $token, 'Content-Type' => 'application/json'];
        Configure::write('Cde.syncKeys.' . COMPANY_FIRST, hash('sha256', $token));
        $this->get($url);
        $this->assertResponseCode(403);
        $this->configRequest(['headers' => $headers]);
        $this->get('/sync/exchange/' . COMPANY_FIRST);
        $this->assertResponseCode(403);
        $this->session(['Auth' => null]);
        $this->configRequest(['headers' => $headers]);
        $this->get($url);
        $this->assertResponseOk();
        $plan = json_decode((string)$this->_response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('/Projects', $plan['root']);
        $this->assertCount(1, $plan['projects']);
        $project = $plan['projects'][0];
        $this->assertFalse($project['enabled']);
        $this->assertCount(8, $project['groups']);
        $this->assertSame(['my.account'], array_values($project['accounts']));
        $this->assertResponseNotContains('password');
        $report = [self::PROJECT => [
            'version' => $project['version'], 'mode' => 'preview',
            'accounts' => [array_key_first($project['accounts']) => 'verified'],
        ]];
        $this->configRequest(['headers' => $headers]);
        $this->post($url, json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertResponseOk();
        $this->login(USER_ADMIN);
        $this->get($page);
        $this->assertResponseContains('name="sync"');
        $this->post($page, ['sync' => '1', 'version' => $project['version']]);
        $this->assertRedirect();
        $this->assertTrue($this->fetchTable('Spaces')->get(self::PROJECT)->smb_sync);
        $this->configRequest(['headers' => $headers]);
        $this->post($url, json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertResponseCode(409);
        $this->fetchTable('Projects')->updateAll(['active' => false], ['id' => self::PROJECT]);
        $this->configRequest(['headers' => $headers]);
        $this->get($url);
        $this->assertResponseOk();
        $latest = json_decode((string)$this->_response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $latest['projects'][0]['groups']);
    }

    /**
     * A stale choice never carries over to a new membership. Recompute assignments on every request.
     */
    public function testPlanFollowsCurrentAccess(): void
    {
        $this->link();
        $url = '/projects/permissions/' . self::PROJECT;
        $members = $this->fetchTable('ProjectsUsers');
        $member = $members->find()->where(['user_id' => USER_COMMON])->firstOrFail();
        $member->patch(['cde_role' => 'contributor', 'cde_stages' => ['PZI', 'DGD'], 'cde_discipline' => 'ARC']);
        $members->saveOrFail($member);
        $this->post($url . '/' . USER_COMMON, ['username' => 'user.one', 'enabled' => '1']);
        $this->assertRedirect();
        $spaces = $this->fetchTable('Spaces');
        $space = $spaces->get(self::PROJECT);
        $space->stages = ['PZI' => ['folder' => '03_PZI', 'disciplines' => ['GEO']]];
        $spaces->saveOrFail($space);
        $this->get($url);
        $this->assertResponseNotContains('01_WIP/');
        $member->cde_discipline = 'GEO';
        $members->saveOrFail($member);
        $this->get($url);
        $this->assertResponseContains('03_PZI/01_WIP/GEO');
        $this->assertResponseNotContains('02_DGD/01_WIP');
        foreach (['viewer', 'reviewer', null] as $role) {
            $members->updateAll(['cde_role' => $role], ['user_id' => USER_COMMON]);
            $this->get($url);
            $this->assertResponseOk();
            $this->assertResponseNotContains('01_WIP/');
        }
        $members->updateAll(['cde_role' => 'manager'], ['user_id' => USER_COMMON]);
        $users = $this->fetchTable('Users');
        $users->updateAll(['active' => false], ['id' => USER_COMMON]);
        $this->get($url);
        $this->assertResponseNotContains('01_WIP/');
        $users->updateAll(['active' => true], ['id' => USER_COMMON]);
        $members->deleteOrFail($member);
        $this->post('/projects/user/' . self::PROJECT, [
            'user_id' => USER_COMMON, 'cde_role' => 'manager', 'cde_stages' => ['PZI'],
        ]);
        $this->get($url);
        $this->assertResponseContains('user.one');
        $this->assertResponseNotContains('01_WIP/');
    }

    /**
     * An admin action must be scoped to an existing CDE project and its own users.
     */
    public function testPermissionBoundaries(): void
    {
        $this->link();
        $url = '/projects/permissions/' . self::PROJECT;
        $this->get('/projects/permissions/' . self::OTHER);
        $this->assertResponseCode(404);
        $this->post($url . '/' . self::OTHER, ['username' => 'unknown']);
        $this->assertResponseCode(403);
        foreach (['guest', 'ADMIN', 'root', 'test', '../bob', 'a\b', ['bob'], ''] as $name) {
            $this->post($url . '/' . USER_COMMON, ['username' => $name]);
            $this->assertRedirect();
        }
        $this->assertSame(0, $this->fetchTable('SynologyAccounts')->find()->count());
        $this->post($url . '/' . USER_COMMON, ['username' => 'personal', 'enabled' => '0']);
        $this->get($url);
        $this->assertResponseContains('personal');
        $this->assertResponseNotContains('01_WIP/');
        $this->login(USER_COMMON);
        $this->get($url);
        $this->assertResponseCode(403);
        $this->post($url . '/' . USER_COMMON, ['username' => 'someuser']);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->fetchTable('Users')->updateAll(['company_id' => self::OTHER], ['id' => USER_COMMON]);
        $this->get($url);
        $this->assertResponseNotContains('Regular User');
        $this->assertResponseNotContains('personal');
        $this->post($url . '/' . USER_COMMON, ['username' => 'someuser']);
        $this->assertResponseCode(403);
        $this->post($url . '/' . USER_ADMIN, ['username' => 'my.account', 'enabled' => '1']);
        $this->get($url);
        $this->assertResponseContains('02_DGD/01_WIP/STR');
        $this->assertResponseContains('03_PZI/01_WIP/STR');
        $this->fetchTable('Projects')->updateAll(['active' => false], ['id' => self::PROJECT]);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseNotContains('01_WIP/');
    }

    /**
     * @return void
     */
    public function testRevisionAccessAndStageIsolation(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['A101.pdf' => 4];
        $this->tree['/Projects/Building/02_DGD/01_WIP/ARC/05_EXPORT'] = ['A101.pdf' => 4];
        $this->scan(1000);
        $this->assertSame(2, $this->scan(1060));
        $submit = '/revisions/submit/' . self::PROJECT . '/';
        foreach ($this->fetchTable('Entries')->find() as $entry) {
            $data = ['purpose' => $entry->stage === 'PZI' ? 'construction' : 'review', 'checksum' => $entry->checksum];
            $this->post($submit . $entry->id, $data);
            $this->assertRedirect();
            $this->assertArrayHasKey(
                '/Projects/Building/_CDE_STORAGE/' . $entry->stage . '/ARC/A101/R01/A101.pdf',
                $this->contents,
            );
        }
        $this->assertSame(2, $this->fetchTable('Documents')->find()->count());
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $revisions = $this->fetchTable('Revisions')->find()->contain(['Documents'])
            ->all()->indexBy('document.stage')->toArray();
        $snapshot = '/files/snapshot/' . self::PROJECT . '/';
        $release = '/revisions/release/' . self::PROJECT . '/' . $revisions['PZI']->id;
        $this->get($snapshot . $revisions['PZI']->id);
        $this->assertResponseCode(403);
        $members = $this->fetchTable('ProjectsUsers');
        $members->updateAll(['cde_role' => 'reviewer'], ['user_id' => USER_COMMON]);
        $this->get($snapshot . $revisions['DGD']->id);
        $this->assertResponseCode(403);
        $this->post($release . '/shared');
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->post('/reviews/decide/' . self::PROJECT . '/' . $revisions['PZI']->id, [
            'decision' => 'assigned', 'reviewer_id' => USER_COMMON,
        ]);
        $this->login(USER_COMMON);
        $this->post('/reviews/decide/' . self::PROJECT . '/' . $revisions['PZI']->id, [
            'decision' => 'shared', 'review_version' => '1', 'comment' => 'Internal approval note',
        ]);
        $this->assertRedirect();
        $this->assertSame(USER_COMMON, $this->fetchTable('Revisions')->get($revisions['PZI']->id)->shared_by);
        $this->post($release . '/published');
        $this->assertResponseCode(403);
        $members->updateAll(['cde_role' => 'contributor'], ['user_id' => USER_COMMON]);
        $this->get('/reviews/review/' . self::PROJECT . '/' . $revisions['PZI']->id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Internal approval note');
        $this->assertResponseNotContains('/published"');
        $this->get($snapshot . $revisions['PZI']->id);
        $this->assertResponseEquals('data');
        $this->post($release . '/published');
        $this->assertResponseCode(403);
        $members->updateAll(['cde_role' => 'viewer'], ['user_id' => USER_COMMON]);
        $this->get($snapshot . $revisions['PZI']->id);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->get('/reviews/review/' . self::PROJECT . '/' . $revisions['PZI']->id);
        $this->assertResponseContains('Internal approval note');
        $this->assertResponseContains('/published"');
        $this->assertResponseContains('name="construction"');
        $this->post($release . '/published');
        $this->assertNull($this->fetchTable('Revisions')->get($revisions['PZI']->id)->published_at);
        $this->post($release . '/published', ['construction' => '1']);
        $this->login(USER_COMMON);
        $this->get('/reviews/review/' . self::PROJECT . '/' . $revisions['PZI']->id);
        $this->assertResponseOk();
        $this->assertResponseContains('data-pdf="');
        $this->assertResponseNotContains('Internal approval note');
    }

    /**
     * @return void
     */
    public function testMembershipAndDirectFileRequests(): void
    {
        $this->link();
        $this->scan(1000);
        $this->scan(1060);
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'user_id' => USER_COMMON, 'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $this->assertRedirect();
        $this->get('/projects/user/' . self::PROJECT . '/' . USER_COMMON);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('input[name="cde_stages[]"][value="PZI"]:checked'));
        $this->login(USER_COMMON);
        $this->get('/projects/view/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains('/documents/index/' . self::PROJECT);
        $this->get(self::URL . 'index/' . self::PROJECT . '?all=1');
        $this->assertResponseOk();
        $this->assertResponseContains('House.ifc');
        $this->assertResponseNotContains('Frame.ifc');
        $this->assertResponseNotContains('Other.pdf');
        $this->get(self::URL . 'index/' . self::PROJECT . '?tab=models');
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertSame('WIP', $page->querySelector('.primary [aria-current]')->textContent);
        $this->assertSame(__('Models'), $page->querySelector('.views [aria-current]')->textContent);
        $this->assertResponseContains('House.ifc');
        $this->assertResponseNotContains('Plan.pdf');
        $this->assertResponseNotContains('Frame.ifc');
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=DGD');
        $this->assertResponseCode(403);
        $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', ['path' => 'STR/Frame.ifc']);
        $this->assertResponseCode(403);
        $this->get('/files/download/' . self::PROJECT . '/PZI?path=STR/Frame.ifc&size=4&mtime=500');
        $this->assertResponseCode(403);
        $this->get('/files/download/' . self::PROJECT . '/PZI?path=ARC/Plan.pdf&size=4&mtime=500');
        $this->assertResponseOk();
        $this->assertResponseEquals('data');
        $this->tree[self::ROOT . '/ARC']['Plan.pdf'] = 8;
        $this->get('/files/download/' . self::PROJECT . '/PZI?path=ARC/Plan.pdf&size=4&mtime=500');
        $this->assertRedirect();
        $this->post('/files/upload/' . self::PROJECT . '/PZI', ['folder' => 'ARC/../STR']);
        $this->assertResponseCode(403);
        $this->fetchTable('ProjectsUsers')->updateAll(['cde_role' => 'reviewer'], ['user_id' => USER_COMMON]);
        $this->get('/files/download/' . self::PROJECT . '/PZI?path=ARC/Plan.pdf&size=4&mtime=500');
        $this->assertResponseCode(403);
    }

    /**
     * @return void
     */
    public function testAssignmentsAreExplicitAndRestricted(): void
    {
        $this->login(USER_COMMON);
        $this->get(self::URL . 'index/' . self::PROJECT);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->post('/projects/setup/' . self::PROJECT, ['folder' => '../Private', 'stages' => ['PZI']]);
        $this->assertRedirect();
        $this->assertEmpty($this->created);
        $members = $this->fetchTable('ProjectsUsers');
        $invalidAssignments = [
            ['cde_role' => 'contributor', 'cde_stages' => ['PZI']],
            ['cde_role' => 'manager', 'cde_stages' => ['bogus']],
            ['cde_role' => 'invalid', 'cde_stages' => ['PZI']],
            ['cde_role' => 'viewer', 'cde_stages' => []],
        ];
        foreach ($invalidAssignments as $invalid) {
            $member = $members->find()->where(['user_id' => USER_COMMON])->firstOrFail();
            $this->assertFalse($members->save($members->patchEntity($member, $invalid)));
        }
        $this->assertNull($members->find()->where(['user_id' => USER_COMMON])->firstOrFail()->cde_role);
    }

    public function testPartnerUsesAssignedDisciplineEvenWhenAdminAtHome(): void
    {
        $this->link();
        $this->fetchTable('Users')->updateAll(['role' => 'admin', 'company_id' => self::OTHER], ['id' => USER_COMMON]);
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $this->assertRedirect();
        $this->login(USER_COMMON);
        $url = '/files/download/' . self::PROJECT . '/PZI?path=';
        $this->get($url . 'ARC/Plan.pdf&size=4&mtime=500');
        $this->assertResponseEquals('data');
        $this->get($url . 'STR/Frame.ifc&size=4&mtime=500');
        $this->assertResponseCode(403);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=DGD');
        $this->assertResponseCode(403);
        $this->get('/projects/permissions/' . self::PROJECT);
        $this->assertResponseCode(403);
        $this->denied('get_cde_settings', [], USER_COMMON);
        $this->denied('read_cde_file', ['stage' => 'PZI', 'path' => 'STR/Frame.ifc'], USER_COMMON);
        $this->login(USER_ADMIN);
        $this->post('/projects/revoke/' . self::PROJECT . '/' . USER_COMMON);
        $this->assertRedirect();
        $this->login(USER_COMMON);
        $this->get($url . 'ARC/Plan.pdf&size=4&mtime=500');
        $this->assertResponseCode(403);
        $this->denied('get_cde_project', [], USER_COMMON);
    }

    /**
     * @return void
     */
    public function testPublicLinkFollowsSharedRevisionOnly(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $this->tree[$folder] = ['Plan.pdf' => 4];
        $this->contents[$folder . '/Plan.pdf'] = 'data';
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $submit = '/revisions/submit/' . self::PROJECT . '/' . $entry->id;
        $this->post($submit, ['purpose' => 'review', 'checksum' => $entry->checksum]);
        $revisions = $this->fetchTable('Revisions');
        $first = $revisions->find()->firstOrFail();
        $document = self::URL . 'document/' . self::PROJECT . '/' . $first->document_id;
        $link = '/links/public-link/' . self::PROJECT . '/' . $first->id;
        $release = '/revisions/release/' . self::PROJECT . '/';
        $this->post($link . '/create');
        $this->assertNull($this->fetchTable('Documents')->get($first->document_id)->public_link_nonce);
        $this->post($release . $first->id . '/shared');
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=shared');
        $this->assertResponseContains($document . '#public-link');
        $this->get($document);
        $this->assertResponseContains($link . '/create');
        $this->post($link . '/create');
        $this->assertRedirect($document . '#public-link');
        $url = $this->publicDownloadPath($document);
        $this->session(['Auth' => null]);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseEquals('data');
        $this->assertHeaderContains('Cache-Control', 'no-store');
        $this->assertHeaderContains('Content-Disposition', 'Plan.pdf');
        $this->get(substr($url, 0, -64) . str_repeat('0', 64));
        $this->assertResponseCode(404);
        $this->login(USER_ADMIN);
        $this->tree[$folder]['Plan.pdf'] = 5;
        $this->contents[$folder . '/Plan.pdf'] = 'draft';
        $this->scan(1100);
        $this->scan(1160);
        $this->post($submit, ['purpose' => 'review', 'checksum' => hash('sha256', 'draft')]);
        $second = $revisions->find()->where(['number' => 2])->firstOrFail();
        $this->get($url);
        $this->assertResponseEquals('data');
        $this->post($release . $second->id . '/shared');
        $this->assertSame($url, $this->publicDownloadPath($document));
        $this->session(['Auth' => null]);
        $this->get($url);
        $this->assertResponseEquals('draft');
        $this->assertTrue($this->fetchTable('ActivityLogs')->exists([
            'action' => 'public_download', 'revision_id' => $second->id,
        ]));
        $this->contents['/Projects/Building/' . $second->storage_path] = 'wrong';
        $this->get($url);
        $this->assertResponseCode(503);
        $this->assertResponseEquals('');
        $this->login(USER_ADMIN);
        $this->post('/revisions/withdraw/' . self::PROJECT . '/' . $second->id . '/shared', [
            'review_version' => '1',
        ]);
        $this->assertNull($this->fetchTable('Documents')->get($first->document_id)->public_link_nonce);
        $this->get($url);
        $this->assertResponseCode(404);
    }

    /**
     * @return void
     */
    public function testPublicLinkManagementAndRevocation(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Plan.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $this->post('/revisions/submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum,
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $this->post('/revisions/release/' . $key . '/shared');
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $document = self::URL . 'document/' . self::PROJECT . '/' . $revision->document_id;
        $link = '/links/public-link/' . $key;
        $this->login(USER_COMMON);
        $this->post($link . '/create');
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->post($link . '/create');
        $url = $this->publicDownloadPath($document);
        $this->post($link . '/create');
        $this->assertSame($url, $this->publicDownloadPath($document));
        $this->login(USER_COMMON);
        $this->get($document);
        $this->assertResponseOk();
        $this->assertResponseNotContains($url);
        $this->post($link . '/revoke');
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->post($link . '/revoke');
        $this->get($url);
        $this->assertResponseCode(404);
        $this->post($link . '/create');
        $this->assertNotSame($url, $this->publicDownloadPath($document));
        $this->get($url);
        $this->assertResponseCode(404);
    }
}
