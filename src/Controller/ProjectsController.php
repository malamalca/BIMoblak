<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\FileQuarantine;
use App\Lib\Location;
use App\Lib\NamingRules;
use App\Lib\Register;
use App\Lib\StageLayout;
use App\Lib\Storage\StorageInterface;
use App\Lib\StorageException;
use App\Model\Entity\Project;
use App\Model\Table\ProjectsTable;
use App\Model\Table\ProjectsUsersTable;
use App\Model\Table\UsersTable;
use App\Service\ProjectOverview;
use Cake\Database\Exception\DatabaseException;
use Cake\Database\Expression\QueryExpression;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use PDOException;

class ProjectsController extends PortalController
{
    /**
     * List projects visible to the current account.
     */
    public function index(): void
    {
        $archive = $this->request->getQuery('archive') === '1';
        $query = $this->Authorization->applyScope($this->fetchTable(ProjectsTable::class)->find(), 'index')
            ->where(['Projects.active' => !$archive])
            ->contain(['Companies', 'Spaces'])->orderByDesc('Projects.no');
        $this->set(['projects' => $query->all(), 'archive' => $archive]);
    }

    /**
     * Load a project and authorize the requested action.
     */
    private function project(string $id, string $action = 'user'): Project
    {
        $project = $this->fetchTable(ProjectsTable::class)->get($id, contain: ['Companies', 'Spaces']);
        $this->Authorization->authorize($project, $action);

        return $project;
    }

    /**
     * Summarize the visible stages or one selected stage.
     */
    public function overview(string $id): void
    {
        $this->request->allowMethod('get');
        $this->openProject($id);
        $stage = $this->request->getQuery('stage');
        if ($stage !== null) {
            if (!is_string($stage)) {
                throw new ForbiddenException();
            }
            $this->stage($stage);
        }

        $overview = new ProjectOverview(
            $this->project,
            $this->getCurrentUser(),
            $this->stages,
            $this->permits(...),
            $this->canReadRevision(...),
        );
        $this->set($overview->data($stage) + [
            'project' => $this->project, 'stage' => $stage, 'tab' => 'overview', 'allStages' => $stage === null,
        ]);
        $this->setResponse($this->response->withHeader('Cache-Control', 'private, no-store'));
    }

    /**
     * Show project details and the memberships the viewer may inspect.
     */
    public function view(string $id): void
    {
        $project = $this->project($id, 'view');
        $manage = $this->getCurrentUser()->manages($project->owner_id);
        $query = $this->fetchTable(ProjectsUsersTable::class)->find()->contain(['Users.Companies'])
            ->where(['project_id' => $id])->orderByAsc('Users.name');
        if (!$manage) {
            $query->where(['user_id' => $this->getCurrentUser()->id]);
        }
        $members = $query->all();
        $this->set(compact('project', 'manage', 'members'));
    }

    /**
     * Create or update a project in a company managed by the administrator.
     */
    public function edit(?string $id = null): ?Response
    {
        $admin = $this->administrator();
        $this->request->allowMethod(['get', 'post']);
        $table = $this->fetchTable(ProjectsTable::class);
        $project = $id ? $this->project($id) : $table->newEmptyEntity();
        $company = $this->company(
            $project->owner_id ?? $admin->company_id ?? (string)$this->request->getQuery('company'),
        );
        if ($this->request->is('post')) {
            $data = [
                'no' => $this->field('no'), 'title' => $this->field('title'),
                'active' => $this->field('active') !== '0',
            ];
            if ($this->request->getData('retain_until') !== null) {
                $data['retain_until'] = $this->field('retain_until');
            }
            $retained = $project->retained() ? $project->retain_until : null;
            $table->patchEntity($project, $data);
            $project->owner_id = $company->id;
            // Only a system administrator can correct a date that is too late.
            $until = $project->get('retain_until');
            $shortened = $retained && (!$until || $until->lessThan($retained));
            if ($shortened && !$admin->isSystem()) {
                $project->setError('retain_until', 'Rok hrambe še teče. Lahko ga samo podaljšate.');
            }
            if ($table->save($project)) {
                $this->Flash->success('Projekt je shranjen.');

                return $this->redirect(['action' => 'view', $project->id]);
            }
        }
        $this->set(compact('project', 'company'));

        return null;
    }

    /** Keep project membership and documentation available for reading. */
    public function archive(string $id): Response
    {
        return $this->setActive($id, false);
    }

    /** Restore the existing project and its assignments. */
    public function restore(string $id): Response
    {
        return $this->setActive($id, true);
    }

    /** Set an explicit state so repeated requests cannot toggle it back. */
    private function setActive(string $id, bool $active): Response
    {
        $this->request->allowMethod('post');
        $project = $this->project($id);
        $project->active = $active;
        $this->fetchTable(ProjectsTable::class)->saveOrFail($project);
        $this->Flash->success($active ? 'Projekt je ponovno aktiven.' : 'Projekt je arhiviran.');

        return $this->redirect(['action' => 'index', '?' => $active ? [] : ['archive' => 1]]);
    }

    /** Require the current project number before removing the complete portal record. */
    public function delete(string $id): Response
    {
        $this->request->allowMethod('post');
        $project = $this->project($id);
        if ($project->retained()) {
            $this->Flash->error('Rok hrambe še teče. Projekt ni izbrisan.');

            return $this->redirect(['action' => 'view', $id]);
        }
        if ($this->field('confirm_no') !== $project->no) {
            $this->Flash->error('Oznaka projekta se ne ujema. Projekt ni izbrisan.');

            return $this->redirect(['action' => 'view', $id]);
        }
        try {
            $deleted = $this->fetchTable(ProjectsTable::class)->deleteProject($project);
        } catch (DatabaseException | PDOException $e) {
            $this->log($e->getMessage(), 'error');
            $deleted = false;
        }
        if (!$deleted) {
            $this->Flash->error('Projekta ni bilo mogoče izbrisati. Osvežite stran in poskusite znova.');

            return $this->redirect(['action' => 'view', $id]);
        }
        $this->Flash->success('Projekt je izbrisan iz BIMoblaka. Datoteke v shrambi so ostale nespremenjene.');

        return $this->redirect(['action' => 'index', '?' => $project->active ? [] : ['archive' => 1]]);
    }

    /**
     * Assign a project role, stages and discipline to a member.
     */
    public function user(string $id, ?string $userId = null): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $project = $this->project($id);
        $table = $this->fetchTable(ProjectsUsersTable::class);
        $users = $this->fetchTable(UsersTable::class);
        $member = $userId ? $table->find()->where(['project_id' => $id, 'user_id' => $userId])
            ->contain(['Users.Companies'])->firstOrFail() : $table->newEmptyEntity();
        if ($this->request->is('post')) {
            $target = $userId ?? ($this->field('external') ?: $this->field('user_id'));
            $stages = $this->request->getData('cde_stages');
            $saved = $table->assign($project, $member, $target, [
                'cde_role' => $this->field('cde_role'), 'cde_discipline' => $this->field('cde_discipline'),
                'cde_stages' => is_array($stages) ? $stages : [],
            ]);
            if ($saved) {
                $this->Flash->success('Pravice so shranjene.');

                return $this->redirect(['action' => 'view', $id, '?' => ['tab' => 'users']]);
            }
        }
        $assigned = $table->find()->select('user_id')->where(['project_id' => $id]);
        $people = $users->find('active')->where([
            'company_id' => $project->owner_id, 'role' => 'member', 'Users.id NOT IN' => $assigned,
        ])->orderByAsc('name')->all()->combine('id', 'name')->toArray();
        $disciplines = $table->disciplinesFor($id);
        $this->set(compact('project', 'userId', 'member', 'people', 'disciplines'));

        return null;
    }

    /**
     * Remove a member’s explicit project access.
     */
    public function revoke(string $id, string $userId): Response
    {
        $this->request->allowMethod('post');
        $this->project($id);
        $table = $this->fetchTable(ProjectsUsersTable::class);
        $table->deleteOrFail($table->find()->where(['project_id' => $id, 'user_id' => $userId])->firstOrFail());
        $this->Flash->success('Članstvo je odstranjeno.');

        return $this->redirect(['action' => 'view', $id, '?' => ['tab' => 'users']]);
    }

    /**
     * Create the project directory once, then let its administrator choose the stages.
     */
    public function create(string $id): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $this->Authorization->authorize($this->project, 'user');
        if (!$this->project->active) {
            throw new ForbiddenException();
        }
        if ($this->space) {
            return $this->redirect(['controller' => 'Documents', 'action' => 'index', $id]);
        }
        try {
            $location = new Location($this->project->owner_id);
            $this->withStorage(function (StorageInterface $station) use ($location): void {
                (new Register($station, $location))->create($this->project);
            });
            $this->Flash->success(__('CDE created. Select the stages and disciplines.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['controller' => 'Documents', 'action' => 'index', $id]);
        }

        return $this->redirect(['action' => 'setup', $id]);
    }

    /**
     * Only company administrators may browse unassigned NAS project names.
     */
    public function setup(string $id): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $this->openProject($id);
        $this->Authorization->authorize($this->project, 'user');
        $space = $this->space;
        if (!$this->project->active) {
            throw new ForbiddenException();
        }
        $version = $this->settingsVersion();
        $folders = [];
        $setupError = null;
        try {
            $location = new Location($this->project->owner_id);
            if ($this->request->is('post')) {
                if ($space && $version !== $this->request->getData('version')) {
                    throw new StorageException(__('Project settings changed. Reload and try again.'));
                }
                $this->withStorage(function (StorageInterface $station) use ($location, $id, $space): void {
                    $register = new Register($station, $location);
                    $codes = (array)$this->request->getData('stages');
                    $selection = $this->request->getData('disciplines');
                    if ($selection !== null && !is_array($selection)) {
                        throw new StorageException(__('Check the discipline selection for each stage.'));
                    }
                    $additional = $this->request->getData('additional', []);
                    if ($additional) {
                        $selection = StageLayout::withAdditional($codes, (array)$selection, (array)$additional);
                    }
                    $statuses = (array)$this->request->getData('status', []);
                    $independent = $this->request->getData('independent_review', (int)$space?->independent_review);
                    $independent = (string)$independent === '1';
                    $fields = $this->request->getData('number_fields');
                    $naming = $fields === null ? null : NamingRules::parse(
                        $this->request->getData('number_separator'),
                        $fields,
                        $this->request->getData('classification_system'),
                        (string)$this->request->getData('classification_required', '1') === '1',
                    );
                    if ($space) {
                        $register->updateStages($space, $codes, (array)$selection, $statuses, $independent, $naming);
                    } else {
                        $folder = (string)$this->request->getData('folder');
                        $register->link($id, $folder, $codes, $selection, $statuses, $independent, $naming);
                    }
                });
                $this->Flash->success($space
                    ? __('Stages and disciplines saved.')
                    : __('Project linked. The next scan will check export folders.'));

                return $this->redirect(['controller' => 'Documents', 'action' => 'index', $id]);
            }
            if (!$space) {
                $folders = $this->withStorage(
                    fn(StorageInterface $fs) => (new Register($fs, $location))->choices(),
                );
            }
        } catch (StorageException $e) {
            if ($this->request->is('post')) {
                $this->Flash->error($e->getMessage());

                return $this->redirect(['action' => 'setup', $id]);
            }
            $setupError = $e->getMessage();
        }
        $this->set([
            'project' => $this->project, 'folders' => $folders, 'setupError' => $setupError,
            'root' => $location->root ?? null, 'space' => $space, 'stages' => $this->stages, 'version' => $version,
        ]);

        return null;
    }

    /**
     * Company administrators can link identities and inspect a local plan. Never apply DSM changes here.
     */
    public function permissions(string $id, ?string $userId = null): ?Response
    {
        $this->request->allowMethod(['get', 'post']);
        $this->openProject($id);
        $this->Authorization->authorize($this->project, 'user');
        if (!$this->space) {
            throw new NotFoundException();
        }
        $stage = $this->request->getQuery('stage');
        $back = ['action' => 'permissions', $id];
        if (is_string($stage) && isset($this->stages[$stage])) {
            $back['?'] = ['stage' => $stage];
        }
        try {
            $permissions = $this->permissionPlan();
            ['rows' => $rows, 'plan' => $plan, 'ready' => $ready, 'space' => $space] = $permissions;
            if ($this->request->is('post')) {
                $data = $this->request->getData();
                if ($userId === null) {
                    $enable = ($data['sync'] ?? null) === '1';
                    if (
                        !in_array($data['sync'] ?? null, ['0', '1'], true) ||
                        $plan['version'] !== ($data['version'] ?? null) || ($enable && !$ready)
                    ) {
                        throw new StorageException(__('Project settings changed. Reload and try again.'));
                    }
                    $this->fetchTable('Spaces')->updateAll(['smb_sync' => $enable], ['project_id' => $id]);
                    $this->Flash->success(__('Saved. The next NAS task will process the change.'));

                    return $this->redirect($back);
                }
                $row = $rows[$userId] ?? throw new ForbiddenException();
                if ($row['reason'] && ($data['enabled'] ?? '') === '1') {
                    throw new StorageException($row['reason']);
                }
                /** @var \App\Model\Table\SynologyAccountsTable $accounts */
                $accounts = $this->fetchTable('SynologyAccounts');
                $accounts->saveChoice($row['user'], $id, $row['membershipId'], $data);
                $this->Flash->success($space->smb_sync
                    ? __('Saved. The next NAS task will process the change.')
                    : __('Saved in BIMoblak. Synology permissions have not changed.'));

                return $this->redirect($back + ['#' => 'user-' . $userId]);
            }
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(
                isset($rows)
                    ? $back
                    : ['controller' => 'Documents', 'action' => 'index', $id],
            );
        }
        $this->set($permissions);
        $this->set('project', $this->project);

        return null;
    }

    /**
     * Configure recursive export indexing for a WIP directory.
     */
    public function exportFolder(string $id, string $code): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $this->requireActive($code);
        $path = $this->request->getData('path');
        $enabled = $this->request->getData('enabled');
        if (
            !$this->role->managesFiles() || !is_string($path) || !$this->permits($code, $path, true) ||
            substr_count($path, '/') > 48 || !in_array($enabled, ['0', '1'], true)
        ) {
            throw new ForbiddenException();
        }
        try {
            $location = new Location($this->project->owner_id);
            $this->withStorage(fn(StorageInterface $fs) => (new Register($fs, $location))
                ->setExportFolder($this->linkedSpace(), $code, $path, $enabled === '1'));
            $this->Flash->success($enabled === '1'
                ? __('Export folder added. Stable files will appear in the register.')
                : __('Export folder removed. Files and revisions are unchanged.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        $back = in_array($this->request->getQuery('from'), ['exports', 'catalog'], true)
            ? ['tab' => 'catalog']
            : ['tab' => 'documents', 'folder' => dirname($path) === '.' ? '' : dirname($path)];

        return $this->redirect([
            'controller' => 'Documents', 'action' => 'index', $id,
            '?' => ['stage' => $code] + $back,
        ]);
    }

    /**
     * Refresh all stages for a company administrator.
     */
    public function scan(string $id): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $space = $this->space;
        if (!$this->getCurrentUser()->manages($this->project->owner_id) || !$space) {
            throw new ForbiddenException();
        }
        // Invalidate a scan already in flight so it cannot clear this new request.
        $this->fetchTable('Spaces')->updateAll([
            'scan_requested' => true, 'generation' => new QueryExpression('generation + 1'),
        ], ['project_id' => $id]);
        $this->Flash->success(__('Full export scan queued for the next scheduled run.'));

        return $this->redirect(['action' => 'storage', $id, '?' => [
            'stage' => $this->request->getQuery('stage'),
        ]]);
    }

    /**
     * Show storage and synchronization settings for an active project.
     */
    public function storage(string $id): void
    {
        $this->request->allowMethod('get');
        $this->openProject($id);
        $this->Authorization->authorize($this->project, 'user');
        if (!$this->space || !$this->project->active) {
            throw new NotFoundException();
        }
        $quarantined = $this->fetchTable('ActivityLogs')->find()
            ->select(['path', 'created', 'actor' => 'Users.name'])
            ->leftJoin(['Users' => 'users'], ['Users.id = ActivityLogs.actor_id'])
            ->where(['ActivityLogs.project_id' => $id, 'ActivityLogs.action' => 'quarantined'])
            ->orderByDesc('ActivityLogs.id')->limit(20)->all();
        $this->set(['project' => $this->project, 'id' => $id, 'quarantined' => $quarantined]);
    }

    /**
     * Move just the selected inventory entry. Never accept a path from the form.
     */
    public function quarantine(string $id): ?Response
    {
        $this->request->allowMethod('post');
        $this->openProject($id);
        $this->Authorization->authorize($this->project, 'user');
        $this->linkedSpace();
        try {
            $target = (new FileQuarantine())->move($this->project, $this->field('file'), $this->getCurrentUser()->id);
            $this->Flash->success(__('Moved to quarantine · {0}', $target));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'storage', $id, '#' => 'integrity']);
    }

    /**
     * Queue a read-only check. Reading every protected version takes longer than a web request may run.
     */
    public function verify(string $id): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $this->Authorization->authorize($this->project, 'user');
        if (!$this->space) {
            throw new NotFoundException();
        }
        $this->fetchTable('Spaces')->updateAll(['verify_requested' => true], ['project_id' => $id]);
        $this->Flash->success(__('File check queued for the next scheduled run.'));

        return $this->redirect(['action' => 'storage', $id]);
    }
}
