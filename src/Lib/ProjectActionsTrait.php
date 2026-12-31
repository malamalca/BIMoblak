<?php
declare(strict_types=1);

namespace App\Lib;

use App\Lib\Review\ReviewWorkflow;
use App\Lib\Storage\FileExistsException;
use App\Lib\Storage\StorageInterface;
use Cake\Database\Expression\QueryExpression;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\I18n\DateTime;
use Cake\Utility\Text;

trait ProjectActionsTrait
{
    use ProjectAccessTrait;
    use ReviewActionsTrait;

    /**
     * Record the metadata change and its audit event in one transaction.
     */
    protected function saveDetails(EntityInterface $doc, array $values, string $path): void
    {
        /** @var \App\Model\Table\DocumentsTable $table */
        $table = $this->fetchTable('Documents');
        $table->getConnection()->transactional(function () use ($table, $doc, $values, $path): void {
            $table->saveMetadata($doc, $values, $path);
            (new Journal())->log(
                $doc->project_id,
                $doc->stage,
                $this->getCurrentUser()->id,
                $doc->path === $path ? 'edited' : 'relinked',
                $path,
                $doc->id,
            );
        });
    }

    /**
     * Preserve previous trash versions and invalidate any scan still in progress.
     */
    protected function moveWorking(string $code, string $path, int $size, int $mtime, bool $restore): void
    {
        $id = $this->project->id;
        if (!$restore && preg_match('~(^|/)_CDE_TRASH_[a-f0-9]{32}/[^/]+$~D', $path)) {
            throw new StorageException(__('Invalid revision path.'));
        }
        $source = $this->fileRoot($code, $restore) . '/' . $path;
        if ($restore) {
            // Older trash entries have no version directory. Recheck access after resolving the original path.
            $original = preg_replace('~(^|/)_CDE_TRASH_[a-f0-9]{32}/([^/]+)$~D', '$1$2', $path);
            $path = $this->workingPath($code, $original);
        }
        $destination = dirname($this->fileRoot($code, !$restore) . '/' . $path);
        $this->withStorage(function (StorageInterface $fs) use (
            $source,
            $destination,
            $size,
            $mtime,
            $restore,
        ): void {
            try {
                $fs->moveFile($source, $destination, $size, $mtime);
            } catch (FileExistsException $e) {
                if ($restore) {
                    throw $e;
                }
                $version = '_CDE_TRASH_' . str_replace('-', '', Text::uuid());
                $fs->moveFile($source, $destination . '/' . $version, $size, $mtime);
            }
        });
        $spaces = $this->fetchTable('Spaces');
        $spaces->getConnection()->transactional(function () use ($spaces, $id, $code, $path, $restore): void {
            // Invalidate in-flight export scans and require a new stable scan after restoration.
            $spaces->updateAll(['generation' => new QueryExpression('generation + 1')], ['project_id' => $id]);
            $key = ['project_id' => $id, 'path_key' => hash('sha256', $code . '/' . $path)];
            $this->fetchTable('Entries')->deleteAll($key);
            $document = $this->fetchTable('Documents')->find()->where($key)->first();
            (new Journal())->log(
                $id,
                $code,
                $this->getCurrentUser()->id,
                $restore ? 'restored' : 'trashed',
                $path,
                $document?->id,
            );
        });
    }

    /**
     * Carry an exact current release into an approved target stage.
     */
    protected function transferRevision(EntityInterface $revision, mixed $target, bool $preview = false): array
    {
        $id = $this->project->id;
        $revisionId = $revision->id;
        if (
            !$this->role->managesFiles() || !ReviewWorkflow::current($revision) || !is_string($target) ||
            !isset($this->transferTargets($revision->document->stage)[$target])
        ) {
            throw new ForbiddenException();
        }
        [$stage, $mode, $discipline] = explode('/', $target) + [2 => ''];
        if ($revision->source_revision && $mode !== 'link') {
            throw new ForbiddenException();
        }
        $actor = $this->getCurrentUser()->id;
        if ($preview) {
            return compact('stage', 'mode', 'discipline');
        }
        if ($mode === 'link') {
            $links = $this->fetchTable('StageLinks');
            $key = ['project_id' => $id, 'stage' => $stage, 'revision_id' => $revisionId];
            if (!$links->exists($key)) {
                $links->getConnection()->transactional(function () use ($key, $links, $revision, $actor): void {
                    $link = $links->newEmptyEntity();
                    $link->patch($key + ['actor_id' => $actor, 'created' => DateTime::now()]);
                    $links->saveOrFail($link);
                    (new Journal())->revision($revision->id, $actor, 'linked');
                });
            }

            return compact('stage', 'mode');
        }
        $path = ltrim($discipline . '/' . basename($revision->storage_path), '/');
        $this->workingPath($stage, $path);
        $wip = $this->fileRoot($stage, false);
        $table = $this->fetchTable('Documents');
        if ($table->exists(['project_id' => $id, 'path_key' => hash('sha256', $stage . '/' . $path)])) {
            throw new StorageException(__('This file already has a document ID.'));
        }
        $doc = $this->withStorage(fn(StorageInterface $fs) => (new Workflow($fs, dirname($wip, 2)))
            ->carry($revision, $stage, $wip, $path, $actor));

        return compact('stage', 'mode', 'path') + ['document_id' => $doc->id];
    }

    /**
     * Public access is a separate, explicit grant by a project manager.
     */
    protected function changePublicLink(EntityInterface $revision, string $operation, bool $preview = false): void
    {
        $this->requireActive($revision->document->stage);
        if (
            $revision->source_revision || !$this->role->managesFiles() ||
            !in_array($operation, ['create', 'revoke'], true)
        ) {
            throw new ForbiddenException();
        }
        $doc = $revision->document;
        $create = $operation === 'create';
        /** @var \App\Model\Table\DocumentsTable $table */
        $table = $this->fetchTable('Documents');
        $changed = $preview
            ? $doc->shared === $revision->number && $create === !$doc->public_link_nonce
            : $table->changePublicLink($revision, $create, $this->getCurrentUser()->id);
        if (!$changed) {
            throw new StorageException(__('Document changed. Reload and try again.'));
        }
    }

    /**
     * Select only active reviewers with access to this project and stage.
     */
    protected function reviewer(string $stage, bool $required, mixed $id): ?string
    {
        if (!$required && ($id === '' || $id === null)) {
            return null;
        }
        if (!is_string($id) || !isset($this->participants($stage)[$id])) {
            throw new StorageException(__('Choose an eligible reviewer for this stage.'));
        }

        return $id;
    }

    /**
     * Record receipt only for the current publication and its actual recipient.
     */
    protected function acknowledgeRevision(EntityInterface $revision): void
    {
        $revisionId = $revision->id;
        $id = $this->project->id;
        $actor = $this->getCurrentUser()->id;
        $doc = $revision->document;
        $queue = $this->fetchTable('Notifications');
        $notice = $queue->find()->contain(['ActivityLogs'])->where([
            'Notifications.user_id' => $actor, 'ActivityLogs.revision_id' => $revisionId,
            'ActivityLogs.action' => 'published', 'ActivityLogs.project_id' => $id,
        ])->first();
        if (!$notice || $doc->published !== $revision->number) {
            throw new ForbiddenException();
        }
        $queue->getConnection()->transactional(function () use ($queue, $notice, $actor, $doc, $revisionId): void {
            $changed = $queue->updateAll(
                ['acknowledged' => DateTime::now()],
                ['id' => $notice->id, 'acknowledged IS' => null],
            );
            if ($changed) {
                (new Journal())->log(
                    $doc->project_id,
                    $doc->stage,
                    $actor,
                    'acknowledged',
                    Workflow::destination($doc),
                    $doc->id,
                    $revisionId,
                );
            }
        });
    }
}
