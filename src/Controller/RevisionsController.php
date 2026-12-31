<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\NamingException;
use App\Lib\Register;
use App\Lib\Storage\StorageInterface;
use App\Lib\StorageException;
use App\Lib\Workflow;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;

class RevisionsController extends PortalController
{
    use ReleaseTrait;

    /**
     * Submit a stable indexed export. Bind the form to the content the user selected.
     */
    public function submit(string $id, string $entryId): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $entry = $this->fetchTable('Entries')->find()->where([
            'id' => $entryId, 'project_id' => $id, 'is_folder' => false,
        ])->firstOrFail();
        $this->workingPath($entry->stage, $entry->path);
        if (!Register::isExport($entry->path, $this->stages[$entry->stage])) {
            throw new ForbiddenException();
        }
        try {
            if (!$entry->ready || !$entry->checksum || $entry->checksum !== $this->request->getData('checksum')) {
                throw new StorageException(__('The export changed. Scan again before submitting.'));
            }
            $folder = $this->stage($entry->stage);
            $root = dirname($this->stageRoot($folder));
            $purpose = $this->request->getData('purpose');
            $reviewer = $this->reviewer($entry->stage, false, $this->request->getData('reviewer_id'));
            $reissue = $this->request->getData('reissue');
            $revision = $this->withStorage(fn(StorageInterface $fs) => (new Workflow($fs, $root))->submit(
                $entry,
                $this->stages[$entry->stage],
                is_string($purpose) ? trim($purpose) : '',
                $this->getCurrentUser()->id,
                $reviewer,
                is_string($reissue) ? $reissue : null,
            ));
            $this->Flash->success(__('Revision submitted for review.'));

            return $this->redirect(['controller' => 'Reviews', 'action' => 'review', $id, $revision->id]);
        } catch (NamingException $e) {
            return $this->correctNaming($id, $e);
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect([
                'controller' => 'Documents', 'action' => 'index', $id,
                '?' => ['stage' => $entry->stage, 'tab' => 'catalog'],
            ]);
        }
    }

    /**
     * Explicit WIP submission. The temporary entity is never added to the export index.
     */
    public function submitWorking(string $id, string $stage): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $data = $this->request->getData();
        $path = $this->workingPath($stage, $data['path'] ?? null);
        $size = filter_var($data['size'] ?? null, FILTER_VALIDATE_INT);
        $mtime = filter_var($data['mtime'] ?? null, FILTER_VALIDATE_INT);
        if (!$size || $size < 1 || $mtime === false || $mtime < 0) {
            throw new ForbiddenException();
        }
        try {
            $entry = $this->fetchTable('Entries')->newEmptyEntity();
            $entry->patch(['project_id' => $id] + compact('stage', 'path', 'size', 'mtime'));
            $folder = $this->stage($stage);
            $root = dirname($this->stageRoot($folder));
            $reviewer = $this->reviewer($stage, false, $this->request->getData('reviewer_id'));
            $revision = $this->withStorage(fn(StorageInterface $fs) => (new Workflow($fs, $root))->submit(
                $entry,
                $this->stages[$stage],
                is_string($data['purpose'] ?? null) ? trim($data['purpose']) : '',
                $this->getCurrentUser()->id,
                $reviewer,
                is_string($data['reissue'] ?? null) ? $data['reissue'] : null,
                true,
            ));
            $this->Flash->success(__('Revision submitted for review.'));

            return $this->redirect(['controller' => 'Reviews', 'action' => 'review', $id, $revision->id]);
        } catch (NamingException $e) {
            return $this->correctNaming($id, $e);
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['controller' => 'Documents', 'action' => 'index', $id, '?' => [
                'stage' => $stage, 'folder' => dirname($path) === '.' ? '' : dirname($path),
            ]]);
        }
    }

    /**
     * Carry forward one exact approved revision. No source path, filename or stage root is supplied by the browser.
     */
    public function transfer(string $id, string $revisionId): ?Response
    {
        $this->request->allowMethod(['post']);
        $revision = $this->revision($id, $revisionId);
        $target = $this->request->getData('target');
        try {
            $result = $this->transferRevision($revision, $target);
            if ($result['mode'] === 'link') {
                return $this->redirect(['controller' => 'Projects', 'action' => 'overview', $id, '?' => [
                    'stage' => $result['stage'],
                ]]);
            }

            return $this->redirect(['controller' => 'Documents', 'action' => 'document', $id, $result['document_id']]);
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['controller' => 'Reviews', 'action' => 'review', $id, $revisionId]);
        }
    }

    /**
     * Explicit authorization for a specific revision and its recorded purpose.
     */
    public function release(string $id, string $revisionId, string $state): ?Response
    {
        $this->request->allowMethod(['post']);

        return $this->authorizeRelease($id, $revisionId, $state, false);
    }

    /**
     * Withdraw only the channel and revision shown on the signed form.
     */
    public function withdraw(string $id, string $revisionId, string $state): ?Response
    {
        $this->request->allowMethod(['post']);
        $revision = $this->revision($id, $revisionId);
        try {
            $removed = $this->withdrawRevision($revision, $state, $this->request->getData());
            if ($removed) {
                $this->Flash->success($state === 'shared'
                    ? __('Withdrawn from Shared') : __('Publication revoked'));
            } else {
                $this->Flash->error(__('Withdrawn in CDE. Check the copy in project storage immediately.'));
            }
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['controller' => 'Reviews', 'action' => 'review', $id, $revisionId]);
    }

    /**
     * A receipt belongs to a publication recipient and is independent of the approval history.
     */
    public function acknowledge(string $id, string $revisionId): ?Response
    {
        $this->request->allowMethod(['post']);
        $revision = $this->revision($id, $revisionId);
        $this->acknowledgeRevision($revision);
        $this->Flash->success(__('Receipt acknowledged'));

        return $this->redirect(['controller' => 'Reviews', 'action' => 'review', $id, $revisionId]);
    }

    /**
     * Verify printed issues without opening obsolete content to site-only users.
     */
    public function check(string $id, string $revisionId): void
    {
        $this->request->allowMethod(['get']);
        $this->openProject($id);
        $this->response = $this->response->withHeader('Cache-Control', 'private, no-store');
        $this->set($this->printedIssue($revisionId) + ['id' => $id, 'project' => $this->project, 'stage' => 'PZI']);
    }
}
