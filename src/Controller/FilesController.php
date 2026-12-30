<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\FileCache;
use App\Lib\FileStation;
use App\Lib\ImagePreview;
use App\Lib\Journal;
use App\Lib\PopplerTools;
use App\Lib\StorageException;
use App\Lib\Workflow;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

class FilesController extends PortalController
{
    use FileResponseTrait;
    use StageViewTrait;
    use WorkingFilesTrait;

    /**
     * Show working files for the selected project stage.
     */
    public function index(string $id): void
    {
        $this->request->allowMethod('get');
        $stage = $this->openStage($id);
        $tab = $this->request->getQuery('tab', 'documents');
        if (!is_string($tab)) {
            throw new ForbiddenException();
        }
        $this->workingFiles($id, $stage, $tab);
    }

    /**
     * Accept new files only in an authorized WIP directory.
     */
    public function upload(string $id, string $code): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $stage = $this->stage($code);
        $this->requireActive($code);
        $folder = $this->request->getData('folder');
        if (!is_string($folder) || !$this->permits($code, $folder, true)) {
            throw new ForbiddenException();
        }
        try {
            $file = $this->request->getData('file');
            if (!$file instanceof UploadedFileInterface) {
                throw new StorageException(__('Select a file.'));
            }
            $path = $this->stageRoot($stage) . '/01_WIP/' . $folder;
            (new FileStation())->run(fn(FileStation $fs) => $fs->upload($path, $file));
            (new Journal())->log(
                $id,
                $code,
                $this->getCurrentUser()->id,
                'uploaded',
                $folder . '/' . $file->getClientFilename(),
            );
            $this->Flash->success(__('Uploaded to WIP.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $code, 'folder' => $folder]]);
    }

    /**
     * Move one current file to Trash or restore it at its original relative path.
     */
    public function recycle(string $id, string $code, string $operation): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $data = $this->request->getData();
        $path = $this->workingPath($code, $data['path'] ?? null);
        $restore = $operation === 'restore';
        $size = filter_var($data['size'] ?? null, FILTER_VALIDATE_INT);
        $mtime = filter_var($data['mtime'] ?? null, FILTER_VALIDATE_INT);
        if ((!$restore && $operation !== 'trash') || !$size || $size < 1 || $mtime === false) {
            throw new ForbiddenException();
        }
        try {
            $this->moveWorking($code, $path, $size, $mtime, $restore);
            $this->Flash->success($restore ? __('Restored to WIP') : __('Moved to Trash'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }
        $back = match ($data['from'] ?? '') {
            'exports' => ['tab' => 'catalog'],
            'models', 'trash' => ['tab' => $data['from']],
            'all' => ['tab' => 'documents', 'all' => 1],
            default => ['tab' => 'documents', 'folder' => dirname($path) === '.' ? '' : dirname($path)],
        };

        $controller = $back['tab'] === 'catalog' ? 'Documents' : 'Files';

        return $this->redirect([
            'controller' => $controller, 'action' => 'index', $id,
            '?' => ['stage' => $code] + $back,
        ]);
    }

    /**
     * Serve a live WIP file without requiring an index entry.
     */
    public function download(string $id, string $code): ?Response
    {
        $this->request->allowMethod(['get']);
        $this->openProject($id);
        $path = $this->workingPath($code, $this->request->getQuery('path'));
        try {
            $source = $this->fileRoot($code, $this->request->getQuery('trash') === '1') . '/' . $path;
            $thumbnail = $this->request->getHeaderLine('X-CDE-Preview') === 'thumbnail';
            $metadataKey = 'meta_' . hash('sha256', $source);
            $known = $thumbnail ? Cache::read($metadataKey, 'cde_index') : null;
            $response = $known ? $this->savedThumbnail($source, ...$known) : null;
            $response ??= (new FileStation())->run(function (FileStation $fs) use (
                $source,
                $thumbnail,
                $metadataKey,
            ): Response {
                $size = $this->request->getQuery('size');
                $mtime = $this->request->getQuery('mtime');
                if ($thumbnail || ($size === null && $mtime === null)) {
                    // Never use client-supplied metadata to validate a cached thumbnail.
                    [$size, $mtime] = $fs->metadata($source);
                    $seconds = (int)Configure::read('Cde.metadataSeconds', 0);
                    if ($thumbnail && $seconds > 0) {
                        Cache::pool('cde_index')->set($metadataKey, [$size, $mtime], $seconds);
                    }
                }

                return $this->attachment(
                    $source,
                    (int)$size,
                    (int)$mtime,
                    fn() => $fs->download($source, (int)$size, (int)$mtime),
                );
            });

            if ($response->getStatusCode() !== 204) {
                (new Journal())->log($id, $code, $this->getCurrentUser()->id, $this->transferAction(), $path);
            }

            return $response;
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect(['controller' => 'Documents', 'action' => 'index', $id, '?' => ['stage' => $code]]);
        }
    }

    /**
     * Download a verified protected copy, even after WIP has moved or changed.
     */
    public function snapshot(string $id, string $revisionId): ?Response
    {
        $this->request->allowMethod(['get']);
        $revision = $this->revision($id, $revisionId);
        if ($revision->source_revision) {
            return $this->redirect(['controller' => 'Previews', 'action' => 'previewRevision', $id, $revisionId]);
        }
        $code = $revision->document->stage;
        try {
            $root = dirname($this->stageRoot($this->stage($code)));
            $response = $this->attachment(
                $revision->storage_path,
                $revision->size,
                $revision->checksum,
                fn() => (new FileCache())->remember(
                    $revision->checksum,
                    $revision->size,
                    fn() => (new FileStation())->run(
                        fn(FileStation $fs) => (new Workflow($fs, $root))->content($revision),
                    ),
                ),
            );
            $actor = $this->getCurrentUser()->id;
            if (
                in_array($response->getStatusCode(), [204, 416], true) || ($response->getStatusCode() === 206 &&
                !$this->firstRead($actor, $revision->size, $revision->checksum))
            ) {
                return $response;
            }

            (new Journal())->log(
                $id,
                $code,
                $actor,
                $this->transferAction(),
                Workflow::destination($revision->document),
                $revision->document_id,
                $revision->id,
            );

            return $response;
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());

            return $this->redirect([
                'controller' => 'Documents', 'action' => 'index', $id,
                '?' => ['stage' => $code, 'tab' => 'activity'],
            ]);
        }
    }

    /**
     * Check the cache only after authorization. Defer the full download until needed.
     *
     * @param callable(): resource $download
     */
    private function attachment(
        string $path,
        int $size,
        int|string $version,
        callable $download,
    ): Response {
        $thumbnail = $this->request->getHeaderLine('X-CDE-Preview') === 'thumbnail';
        $saved = $thumbnail ? $this->savedThumbnail($path, $size, $version) : null;
        if ($saved) {
            return $saved;
        }
        $response = $this->privateResponse();
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $viewer = $this->isModel($path) && $this->request->getHeaderLine('X-CDE-Preview') === 'ifc';
        if ($thumbnail && ($extension === 'pdf' || ImagePreview::supports($path))) {
            $cache = Cache::pool('cde_thumbnails');
            $key = $this->thumbnailKey($path);
            $stream = $download();
            try {
                $png = $extension === 'pdf'
                    ? (new PopplerTools())->thumbnail($stream) : ImagePreview::thumbnail($stream, $size);
                $cache->set($key, ['version' => [$size, $version], 'png' => $png]);

                return $response->withType('png')->withStringBody($png);
            } catch (RuntimeException) {
                // Fall back to the browser decoder or PDF.js.
                rewind($stream);
            }
        } else {
            $stream = $download();
        }

        if ($viewer) {
            $checksum = $version;
            if (is_int($version)) {
                $checksum = FileStation::checksum($stream, $size);
                $response = $response->withHeader('X-CDE-Checksum', $checksum);
            }
            if ($this->request->getHeaderLine('X-CDE-Capture') === '1' && function_exists('imagecreatefromstring')) {
                $cache = Cache::pool('cde_thumbnails');
                if (is_int($version)) {
                    $cache->set($this->modelCacheKey([$path, $size, $version]), $checksum);
                }
                $key = $this->modelCacheKey([$checksum]);
                if (!$cache->has($key)) {
                    $ticket = bin2hex(random_bytes(24));
                    $cache->set('capture_' . $ticket, [
                        'user' => $this->getCurrentUser()->id, 'project' => $this->project->id, 'key' => $key,
                    ], 600);
                    $response = $response->withHeader('X-CDE-Capture', $ticket);
                }
            }
        }

        return $this->sendFile($response, $stream, $path, $size, is_string($version) ? $version : null);
    }

    /**
     * Project files must never stay in a shared cache.
     */
    private function privateResponse(): Response
    {
        return $this->response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * Models have a captured still instead of a rendered first page.
     */
    private function isModel(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['ifc', 'ifczip'], true);
    }

    /**
     * Thumbnails belong to one location in one project.
     */
    private function thumbnailKey(string $path): string
    {
        return hash('sha256', $this->project->id . "\0" . $this->linkedSpace()->location_key . "\0" . $path);
    }

    /**
     * Return a cached thumbnail, an empty answer for a model without a still, or null when it must be rendered.
     */
    private function savedThumbnail(string $path, int $size, int|string $version): ?Response
    {
        $response = $this->privateResponse();
        $cache = Cache::pool('cde_thumbnails');
        if ($this->isModel($path)) {
            $checksum = is_int($version) ? $cache->get($this->modelCacheKey([$path, $size, $version])) : $version;
            $png = $checksum ? $cache->get($this->modelCacheKey([$checksum])) : null;

            return $png ? $response->withType('png')->withStringBody($png) : $response->withStatus(204);
        }
        $cached = $cache->get($this->thumbnailKey($path));

        return ($cached['version'] ?? null) === [$size, $version]
            ? $response->withType('png')->withStringBody($cached['png']) : null;
    }

    /**
     * Share the still for identical WIP and revision bytes, only within the capturing user's project.
     */
    private function modelCacheKey(array $source): string
    {
        return 'ifc_' . hash('sha256', serialize([
            $this->getCurrentUser()->id, $this->project->id, $this->linkedSpace()->location_key, $source,
        ]));
    }

    /**
     * Record the requested delivery mode, not a claim that the client finished reading.
     */
    private function transferAction(): string
    {
        return match ($this->request->getHeaderLine('X-CDE-Preview')) {
            'pdf', 'image', 'markdown' => 'preview',
            'thumbnail' => 'thumbnail',
            'ifc' => 'model',
            default => 'download',
        };
    }
}
