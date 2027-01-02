<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\ImagePreview;
use App\Lib\Register;
use App\Lib\Review\ReviewWorkflow;
use App\Lib\StageLayout;
use App\Lib\StorageException;
use App\Model\Table\ActivityLogsTable;
use Cake\Cache\Cache;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use RuntimeException;

class PreviewsController extends PortalController
{
    use ViewerTrait;

    /**
     * The browser fetches bytes separately through the normal guarded download action.
     */
    public function preview(string $id, string $code): void
    {
        $this->request->allowMethod(['get']);
        $this->openProject($id);
        $path = $this->workingPath($code, $this->request->getQuery('path'));
        $query = ['path' => $path];
        if ($this->request->getQuery('from') === 'trash') {
            $query['trash'] = '1';
        }
        foreach (['size', 'mtime'] as $key) {
            $value = $this->request->getQuery($key);
            if (is_string($value) && ctype_digit($value)) {
                $query[$key] = $value;
            }
        }
        $formOnly = $this->request->getQuery('submission') === '1';
        $key = ['project_id' => $id, 'path_key' => hash('sha256', $code . '/' . $path)];
        $last = isset($query['trash']) ? null : $this->fetchTable('Revisions')->find()->contain(['Documents'])
            ->where([
                'Documents.project_id' => $id, 'Documents.stage' => $code, 'Documents.path_key' => $key['path_key'],
                'Revisions.number = Documents.latest',
            ])->first();
        $draft = $last && $this->fetchTable(ActivityLogsTable::class)
            ->pendingUploads($id, $code, [$last->document_id => $last]);
        try {
            $submission = $this->workingSubmission($code, $query, $key, $last, $draft);
        } catch (StorageException $e) {
            // A metadata failure must not block opening the preview or download link.
            $submission = null;
        }
        $this->set(compact('submission'));
        if ($formOnly) {
            if (!$submission) {
                throw new NotFoundException();
            }
            $this->response = $this->response->withHeader('Cache-Control', 'private, no-store');
            $this->viewBuilder()->disableAutoLayout()->setTemplate('submission');
            $this->set(['id' => $id, 'stage' => $code]);

            return;
        }
        if ($last && !$draft && $this->canReadRevision($last)) {
            $this->handoverStatuses($code, [$last]);
        }
        $this->set(compact('draft', 'last'));
        $this->prepareViewer($code, $path, $last);
        $this->set([
            'id' => $id, 'project' => $this->project, 'stage' => $code, 'path' => $path,
            'download' => ['controller' => 'Files', 'action' => 'download', $id, $code, '?' => $query],
        ]);
    }

    /**
     * Register rows without a working copy preview the exact readable snapshot.
     */
    public function previewRevision(string $id, string $revisionId): void
    {
        $this->request->allowMethod(['get']);
        $revision = $this->revision($id, $revisionId);
        $doc = $revision->document;
        $stage = $doc->stage;
        $events = $this->fetchTable('ReviewEvents')->find()->select(['action'])
            ->where(['revision_id' => $revisionId, 'action IN' => ['revoked', 'unshared']])->all()->toList();
        $this->set(compact('id', 'revision', 'doc', 'stage', 'events') + [
            'project' => $this->project,
            'download' => ['controller' => 'Files', 'action' => 'snapshot', $id, $revisionId],
        ]);
        $this->linkedContent($revision);
        $this->prepareViewer($stage, $revision);
    }

    /**
     * A short-lived ticket binds the rendered frame to a user, project and verified IFC version.
     */
    public function capture(string $id): Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $cache = Cache::pool('cde_thumbnails');
        $ticket = $this->request->getData('ticket');
        if (!is_string($ticket) || !preg_match('/^[a-f0-9]{48}$/D', $ticket)) {
            throw new ForbiddenException();
        }
        $grant = $cache->get('capture_' . $ticket);
        if (!$grant || $grant['user'] !== $this->getCurrentUser()->id || $grant['project'] !== $id) {
            throw new ForbiddenException();
        }
        $file = $this->request->getUploadedFile('image');
        if (!$file || $file->getError() !== UPLOAD_ERR_OK || !$file->getSize() || $file->getSize() > 1048576) {
            return $this->response->withStatus(400);
        }
        try {
            $png = ImagePreview::capture((string)$file->getStream());
        } catch (RuntimeException) {
            return $this->response->withStatus(400);
        }
        $cache->delete('capture_' . $ticket);
        $cache->set($grant['key'], $png);

        return $this->response->withStatus(204);
    }

    /**
     * Bind the signed form and the preview download to the same working file version.
     * Register rows without a scan request this form only when the user expands the action.
     */
    private function workingSubmission(
        string $stage,
        array &$query,
        array $key,
        ?EntityInterface $last,
        bool &$draft,
    ): ?array {
        if (isset($query['trash']) || !$this->project->active || !StageLayout::active($this->stages[$stage])) {
            return null;
        }
        $path = $query['path'];
        if (!isset($query['size'], $query['mtime'])) {
            $source = $this->fileRoot($stage, false) . '/' . $path;
            [$query['size'], $query['mtime']] = $this->withStorage(fn($fs) => $fs->metadata($source));
        }
        $size = (int)$query['size'];
        $mtime = (int)$query['mtime'];
        $draft = $draft || ($last && ($last->size !== $size || $last->mtime !== $mtime));
        $entry = null;
        if (Register::isExport($path, $this->stages[$stage])) {
            $entry = $this->fetchTable('Entries')->find()->where($key + ['is_folder' => false])->first();
            if (
                $entry && (!$entry->ready || $entry->read_failed || !$entry->checksum ||
                $entry->size !== $size || $entry->mtime !== $mtime)
            ) {
                return null;
            }
            if ($entry && $last) {
                $draft = $last->checksum !== $entry->checksum;
            }
        }
        if ($size < 1 || ($last && !$draft && !ReviewWorkflow::canResubmit($last, $last->document))) {
            return null;
        }
        $item = $entry ?? (object)compact('path', 'size', 'mtime');

        return compact('item', 'last') + ['direct' => !$entry, 'reviewers' => $this->participants($stage)];
    }
}
