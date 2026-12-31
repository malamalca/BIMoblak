<?php
declare(strict_types=1);

namespace App\Lib;

use App\Lib\Storage\StorageInterface;
use App\Lib\Storage\StorageProvider;
use App\Model\Entity\Project;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Generator;

/**
 * Portal and MCP both resolve membership after the project view policy has authorized the actor.
 */
trait ProjectAccessTrait
{
    protected Project $project;
    protected CdeRole $role;
    protected ?string $discipline = null;
    protected ?EntityInterface $space;
    protected array $stages = [];
    protected bool $writing;

    /**
     * Reload the current assignment and stage restrictions after project authorization.
     */
    protected function loadMembership(bool $writing): void
    {
        $this->writing = $writing;
        $id = $this->project->id;
        $user = $this->getCurrentUser();
        if (!$this->project->active && $writing) {
            throw new ForbiddenException();
        }
        $this->space = $this->fetchTable('Spaces')->find()->where(['project_id' => $id])->first();
        $this->stages = StageLayout::read($this->space->stages ?? []);
        if ($user->manages($this->project->owner_id)) {
            $this->role = CdeRole::Administrator;

            return;
        }

        $member = $this->fetchTable('ProjectsUsers')->find()
            ->where(['project_id' => $id, 'user_id' => $user->id])->firstOrFail();
        $this->role = CdeRole::tryFrom((string)$member->cde_role) ?? throw new ForbiddenException();
        $this->discipline = $member->cde_discipline;
        $this->stages = array_intersect_key($this->stages, array_flip((array)$member->cde_stages));
        if ($this->role === CdeRole::Contributor) {
            $this->stages = array_filter(
                $this->stages,
                fn($stage) => in_array($this->discipline, $stage['disciplines'], true),
            );
        }
    }

    /**
     * Resolve a permitted stage code to its saved directory.
     */
    protected function stage(string $code): string
    {
        if (!isset($this->stages[$code])) {
            throw new ForbiddenException();
        }

        return $this->stages[$code]['folder'];
    }

    /**
     * Check an exact, case-sensitive discipline boundary on a relative WIP path.
     */
    protected function permits(string $code, string $path, bool $isFolder = false): bool
    {
        if (!Location::validPath($path) || !StageLayout::allows($this->stages[$code], $path, $isFolder)) {
            return false;
        }

        return $this->role->managesFiles() || (
            $this->role === CdeRole::Contributor &&
            (($isFolder && $path === $this->discipline) || str_starts_with($path, $this->discipline . '/'))
        );
    }

    /**
     * A virtual registration has a reserved path, but the same discipline boundary as a WIP file.
     */
    protected function permitsDocument(EntityInterface $doc): bool
    {
        if (!$doc->source_link) {
            return $this->permits($doc->stage, $doc->path);
        }
        $discipline = DocumentMetadata::discipline($doc->path, $this->stages[$doc->stage]);

        return $discipline !== '' && $this->permits($doc->stage, $discipline . '/' . $doc->source_type);
    }

    /**
     * Historical content stays readable when a stage is paused or complete.
     */
    protected function requireActive(string $stage): void
    {
        $this->stage($stage);
        if (!StageLayout::active($this->stages[$stage])) {
            throw new ForbiddenException();
        }
    }

    /**
     * Resolve only WIP or its protected mirror, never a caller-supplied root.
     */
    protected function fileRoot(string $stage, bool $trash): string
    {
        $folder = $this->stage($stage);
        $root = $this->stageRoot($folder);

        return $trash ? dirname($root) . '/_CDE_STORAGE/_TRASH/' . $folder : $root . '/01_WIP';
    }

    /**
     * File operations require a linked project folder.
     */
    protected function linkedSpace(): EntityInterface
    {
        return $this->space ?? throw new NotFoundException();
    }

    /**
     * Run one operation on the storage server of the company that owns the open project.
     *
     * @param callable(\App\Lib\Storage\StorageInterface): mixed $operation
     */
    protected function withStorage(callable $operation): mixed
    {
        return StorageProvider::run($this->project->owner_id, $operation);
    }

    /**
     * Build the remote path from the saved project and stage mapping.
     */
    protected function stageRoot(string $stage): string
    {
        $location = new Location($this->project->owner_id);

        return $location->project($this->linkedSpace()) . '/' . $stage;
    }

    /**
     * Site viewers see only current PZI construction releases. Other disciplines can use the
     * current shared and published copies without gaining access to private WIP.
     */
    protected function canReadRevision(EntityInterface $revision): bool
    {
        $doc = $revision->document;
        $this->stage($doc->stage);
        if (!StageLayout::allows($this->stages[$doc->stage], $doc->path, false)) {
            return false;
        }

        return Audience::canRead($revision, $this->role, $this->getCurrentUser()->id, $this->discipline);
    }

    /**
     * Resolve names only for visible documents and their approval history.
     */
    protected function names(array $ids): array
    {
        $ids = array_unique(array_filter($ids));
        if (!$ids) {
            return [];
        }

        return $this->fetchTable('Users')->find()->select(['id', 'name'])
            ->where(['id IN' => array_values($ids)])
            ->all()->combine('id', 'name')->toArray();
    }

    /**
     * A discipline selects designers with working access. Otherwise list stage reviewers.
     */
    protected function participants(string $stage, ?string $discipline = null): array
    {
        $members = $this->fetchTable('ProjectsUsers')->find()->where(['project_id' => $this->project->id]);
        $eligible = [];
        foreach ($members as $member) {
            $role = CdeRole::tryFrom((string)$member->cde_role);
            $eligibleRole = $discipline === null ? $role === CdeRole::Reviewer :
                ($role === CdeRole::Contributor && $member->cde_discipline === $discipline);
            if (in_array($stage, (array)$member->cde_stages, true) && ($role?->managesFiles() || $eligibleRole)) {
                $eligible[] = $member->user_id;
            }
        }

        return $this->fetchTable('Users')
            ->find('participants', owner: $this->project->owner_id, members: $eligible)
            ->select(['id', 'name'])->orderByAsc('name')->all()->combine('id', 'name')->toArray();
    }

    /**
     * An export can point to one registered working source. A source may have multiple exports.
     */
    protected function relatedFiles(EntityInterface $doc, array $layout, string $discipline): array
    {
        $sources = $outputs = [];
        $export = Register::isExport($doc->path, $layout);
        $conditions = ['project_id' => $doc->project_id, 'stage' => $doc->stage, 'id !=' => $doc->id];
        if ($discipline !== '') {
            // Narrow the query by folder. The exact checks below stay authoritative.
            $conditions['path LIKE'] = addcslashes($discipline, '\\%_') . '/%';
        }
        if (!$export) {
            $conditions['source_document_id'] = $doc->id;
        }
        $documents = $this->fetchTable('Documents')->find()->where($conditions)->orderByAsc('path')->select([
            'id', 'path', 'document_no', 'title', 'document_type', 'responsible_id',
            'edit_version', 'source_link', 'origin_revision_id',
            'source_document_id', 'reference_revision_id',
        ]);
        foreach ($documents as $other) {
            if (
                !$this->permits($doc->stage, $other->path) ||
                DocumentMetadata::discipline($other->path, $layout) !== $discipline ||
                Register::isExport($other->path, $layout) === $export
            ) {
                continue;
            }
            $meta = DocumentMetadata::current($other);
            $label = DocumentMetadata::label($meta) . ' (' . $other->path . ')';
            if ($export) {
                $sources[$other->id] = $label;
            } else {
                $outputs[$other->id] = $label;
            }
        }

        return [$sources, $outputs];
    }

    /**
     * A reference pins one authorized revision, never a moving latest-version pointer.
     * Return the selected revision and up to 50 matches. A large project has thousands of issued revisions.
     */
    protected function revisionReferences(EntityInterface $doc, string $search = '', ?string $selected = null): array
    {
        $references = $matches = [];
        $query = $this->fetchTable('Revisions')->find()->contain(['Documents'])
            ->where([
                'Documents.project_id' => $doc->project_id, 'Documents.id !=' => $doc->id,
                'Documents.stage IN' => array_keys($this->stages),
                'OR' => ['Revisions.shared_at IS NOT' => null, 'Revisions.published_at IS NOT' => null],
            ])->orderByAsc('Documents.stage')->orderByDesc('Revisions.number')->orderByAsc('Revisions.id');
        $queries = [];
        if ($selected) {
            $queries[] = [(clone $query)->where(['Revisions.id' => $selected]), ''];
        }
        $queries[] = [$query, trim($search)];
        foreach ($queries as [$revisions, $text]) {
            foreach ($this->batches($revisions) as $revision) {
                if (!$this->canReadRevision($revision)) {
                    continue;
                }
                $meta = DocumentMetadata::submitted($revision);
                $label = sprintf(
                    '%s · %s · %s · R%02d',
                    $revision->document->stage,
                    $meta['document_no'],
                    Workflow::destination($revision->document),
                    $revision->number,
                );
                // Submitted metadata is JSON. Match the visible label instead of a later draft.
                if ($text !== '' && mb_stripos($label, $text) === false) {
                    continue;
                }
                $matches[$revision->id] = $label;
                if (count($matches) >= 50) {
                    break;
                }
            }
            $references += $matches;
        }

        return $references;
    }

    /**
     * Read a long list in parts, so a caller can stop early without leaving an open database cursor.
     */
    private function batches(SelectQuery $query): Generator
    {
        for ($offset = 0;; $offset += 500) {
            $rows = (clone $query)->limit(500)->offset($offset)->all()->toList();
            yield from $rows;
            if (count($rows) < 500) {
                return;
            }
        }
    }

    /**
     * Relink after an SMB move, keeping discipline, type of working area and released filenames.
     */
    protected function relinkPath(EntityInterface $doc, mixed $path, array $layout, string $discipline): string
    {
        if ($doc->source_link) {
            if ($path !== $doc->path) {
                throw new ForbiddenException();
            }

            return $path;
        }
        $path = $this->workingPath($doc->stage, $path);
        if ($path === $doc->path) {
            return $path;
        }
        if (
            DocumentMetadata::discipline($path, $layout) !== $discipline ||
            Register::isExport($path, $layout) !== Register::isExport($doc->path, $layout) ||
            strcasecmp(pathinfo($path, PATHINFO_EXTENSION), pathinfo($doc->path, PATHINFO_EXTENSION)) !== 0
        ) {
            throw new StorageException(__('Keep the same discipline, working area and file extension.'));
        }
        $source = $this->stageRoot($layout['folder']) . '/01_WIP/' . $path;
        $this->withStorage(fn(StorageInterface $fs) => $fs->metadata($source));

        return $path;
    }

    /**
     * Enforce stage, discipline and exclusions even for direct requests.
     */
    protected function workingPath(string $code, mixed $path): string
    {
        $this->stage($code);
        if ($this->writing) {
            $this->requireActive($code);
        }
        if (!is_string($path) || !Register::workingFile($path) || !$this->permits($code, $path)) {
            throw new ForbiddenException();
        }

        return $path;
    }

    /**
     * Resolve a submitted revision against the current membership and active layout.
     */
    protected function readableRevision(string $revisionId): EntityInterface
    {
        $id = $this->project->id;
        $revision = $this->fetchTable('Revisions')->find()->contain(['Documents'])
            ->where(['Revisions.id' => $revisionId, 'Documents.project_id' => $id])->firstOrFail();
        if (!$this->canReadRevision($revision)) {
            throw new ForbiddenException();
        }

        return $revision;
    }

    /**
     * Copying retains the source UUID separately from an editable reference field.
     */
    protected function origin(EntityInterface $doc): ?EntityInterface
    {
        if (!$doc->origin_revision_id) {
            return null;
        }
        $r = $this->fetchTable('Revisions')->find()->contain(['Documents'])
            ->where(['Revisions.id' => $doc->origin_revision_id, 'Documents.project_id' => $doc->project_id])->first();

        return $r && isset($this->stages[$r->document->stage]) && $this->canReadRevision($r) ? $r : null;
    }

    /**
     * Only active target stages in this member's project assignment.
     */
    protected function transferTargets(string $source): array
    {
        $targets = [];
        foreach ($this->stages as $code => $layout) {
            if ($code === $source || !StageLayout::active($layout)) {
                continue;
            }
            $targets[$code . '/link'] = $code . ' · ' . __('Link as reference');
            foreach ($layout['disciplines'] ?: [''] as $discipline) {
                $targets[$code . '/copy/' . $discipline] =
                    $code . ' · ' . __('Copy to WIP') . ' ' . $discipline;
            }
        }

        return $targets;
    }

    /**
     * Managers can inspect the stage log. Everyone sees only their own still-accessible notices.
     * Use a stable cursor even when new activity arrives between requests.
     */
    protected function activity(string $stage, bool $audit, mixed $cursor, bool $unseenOnly = false): array
    {
        if ($audit && !$this->role->managesFiles()) {
            throw new ForbiddenException();
        }
        $userId = $this->getCurrentUser()->id;
        $query = $this->fetchTable('ActivityLogs')->find()->contain(['Revisions.Documents'])
            ->where(['ActivityLogs.project_id' => $this->project->id, 'ActivityLogs.stage' => $stage])
            ->orderByDesc('ActivityLogs.id');
        if (!$audit) {
            $mine = $this->fetchTable('Notifications')->find()->select(['activity_id'])
                ->where(['user_id' => $userId, 'status !=' => 'skipped']);
            if ($unseenOnly) {
                $mine->where(['seen_at IS' => null]);
            }
            $query->where(['ActivityLogs.id IN' => $mine]);
        }
        if (is_string($cursor) && ctype_digit($cursor)) {
            $query->where(['ActivityLogs.id <' => (int)$cursor]);
        }
        $events = $actors = [];
        $next = null;
        $batch = $unseenOnly ? $this->batches($query) : $query->limit(51)->all()->toList();
        if (!$unseenOnly && count($batch) > 50) {
            array_pop($batch);
            $next = $batch[49]->id;
        }
        foreach ($batch as $event) {
            $r = $event->revision;
            $withdrawal = Audience::withdrawal($event->action);
            if (
                $r && !$this->canReadRevision($r) &&
                (!$withdrawal || !StageLayout::allows($this->stages[$stage], $r->document->path, false))
            ) {
                continue;
            }
            if (!$r && !$this->permits($stage, $event->path)) {
                continue;
            }
            if (
                !$audit && (!$r || !Audience::interested($r, $event->action, $this->role, $userId, $this->discipline))
            ) {
                continue;
            }
            if ($unseenOnly) {
                $events[] = $event->id;
                if (count($events) > 99) {
                    // The header shows 99+. Counting the rest would read the whole history on every page.
                    break;
                }
            } else {
                $events[] = $event;
                $actors[] = $event->actor_id;
            }
        }

        return [$events, $this->names($actors), $next];
    }

    /**
     * Return the activity IDs this member has not seen yet.
     */
    protected function unseenActivity(array $ids): array
    {
        return $ids ? $this->fetchTable('Notifications')->find()->select(['activity_id'])->where([
            'user_id' => $this->getCurrentUser()->id, 'activity_id IN' => $ids,
            'seen_at IS' => null, 'status !=' => 'skipped',
        ])->all()->extract('activity_id')->toList() : [];
    }

    /**
     * Mark only the given activity IDs for this recipient, leaving later arrivals unread.
     */
    protected function markSeen(string $stage, array $ids): int
    {
        $events = $this->fetchTable('ActivityLogs')->find()->select(['id'])->where([
            'project_id' => $this->project->id, 'stage' => $stage, 'id IN' => $ids,
        ]);

        return $this->fetchTable('Notifications')->updateAll(['seen_at' => DateTime::now()], [
            'user_id' => $this->getCurrentUser()->id, 'activity_id IN' => $events, 'seen_at IS' => null,
        ]);
    }

    /**
     * Allow a site user to verify an obsolete print without granting access to the snapshot.
     */
    protected function printedIssue(string $revisionId): array
    {
        $id = $this->project->id;
        $this->stage('PZI');
        $table = $this->fetchTable('Revisions');
        $printed = $table->find()->contain(['Documents'])->where([
            'Revisions.id' => $revisionId, 'Documents.project_id' => $id, 'Documents.stage' => 'PZI',
        ])->firstOrFail();
        $doc = $printed->document;
        $canRead = $this->canReadRevision($printed);
        if (
            !Issue::issuedForConstruction($printed) || !StageLayout::allows($this->stages['PZI'], $doc->path, false) ||
            (!$canRead && $this->role !== CdeRole::Viewer)
        ) {
            throw new ForbiddenException();
        }
        $current = $table->find()->contain(['Documents'])->where([
            'Revisions.document_id' => $doc->id, 'Revisions.number' => $doc->published,
        ])->first();
        if (!$current || !Issue::construction($current) || !$this->canReadRevision($current)) {
            $current = null;
        }
        $revoked = $this->fetchTable('ReviewEvents')->exists([
            'revision_id' => $revisionId, 'action' => 'revoked',
        ]);

        return compact('printed', 'current', 'canRead', 'revoked');
    }

    /**
     * Bind setup changes to the complete saved configuration.
     */
    protected function settingsVersion(): string
    {
        $space = $this->space;
        $settings = $this->stages;
        if ($space?->disabled_stages || $space?->independent_review) {
            $settings = [$settings, $space->disabled_stages, $space->independent_review];
        }
        if ($space?->naming) {
            $settings = [$settings, $space->naming];
        }

        return hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
    }

    /**
     * Check the most recent NAS report against the exact project permission plan.
     */
    protected function permissionPlan(): array
    {
        if (!StorageProvider::supportsSmb($this->project->owner_id)) {
            throw new StorageException(__('SMB permission sync works only with Synology.'));
        }
        $path = (new Location($this->project->owner_id))->project($this->space);
        $rows = (new PermissionPlan())->participants($this->project, $this->stages);
        $space = $this->space;
        $plan = SyncPlan::project($space, $rows);
        $configured = SyncPlan::key($this->project->owner_id) !== null;
        $report = $space->smb_report ?? [];
        $fresh = $configured && ($report['version'] ?? '') === $plan['version'] &&
            ($report['time'] ?? 0) >= time() - 300;
        $ready = $fresh && (array)$plan['groups'] && in_array($report['mode'], ['preview', 'disabled'], true);
        foreach ($plan['groups'] as $group) {
            foreach ($group['accounts'] as $accountId) {
                if (($report['accounts'][$accountId] ?? '') !== 'verified') {
                    $ready = false;
                }
            }
        }

        return compact('path', 'rows', 'configured', 'fresh', 'report', 'ready', 'plan', 'space');
    }
}
