<?php
declare(strict_types=1);

namespace App\Mcp;

use App\Lib\CdeRole;
use App\Lib\FileCache;
use App\Lib\Issue;
use App\Lib\Journal;
use App\Lib\Location;
use App\Lib\PopplerTools;
use App\Lib\Register;
use App\Lib\Storage\FileTransfer;
use App\Lib\Storage\PathNotFoundException;
use App\Lib\Storage\StorageInterface;
use App\Lib\StorageException;
use App\Lib\Workflow;
use App\Mcp\Exception\ToolException;
use Cake\Cache\Cache;
use Cake\Http\Exception\ForbiddenException;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use RuntimeException;

trait FileToolsTrait
{
    /**
     * Browse only the permitted live subtree. Trash can be absent until the first move.
     */
    private function files(string $stage, array $args): array
    {
        $folder = $args['folder'] ?? ($this->role === CdeRole::Contributor ? $this->discipline : '');
        if ($folder !== '' ? !$this->permits($stage, $folder, true) : !$this->role->managesFiles()) {
            throw new ForbiddenException();
        }
        $trash = $args['trash'] ?? false;
        $root = $this->fileRoot($stage, $trash);
        $location = new Location($this->project->owner_id);
        try {
            $items = $this->withStorage(fn(StorageInterface $fs) => (new Register($fs, $location))
                ->browse($root, $this->stages[$stage], $folder, $args['recursive'] ?? false));
        } catch (PathNotFoundException $e) {
            if (!$trash) {
                throw $e;
            }
            $items = [];
        }

        return compact('folder', 'trash') + $this->page($items, $args);
    }

    /**
     * Index eligible export entries by their relative working path.
     */
    private function exportEntries(string $stage): array
    {
        if (!$this->role->managesFiles() && $this->role !== CdeRole::Contributor) {
            throw new ForbiddenException();
        }
        $entries = [];
        $query = $this->fetchTable('Entries')->find()->where([
            'project_id' => $this->project->id, 'stage' => $stage, 'is_folder' => false,
        ])->orderByAsc('path');
        foreach ($query as $item) {
            if (
                $this->permits($stage, $item->path) && Register::workingFile($item->path) &&
                Register::isExport($item->path, $this->stages[$stage])
            ) {
                $entries[$item->path] = $item;
            }
        }

        return $entries;
    }

    /**
     * Expose scan results without the internal path keys.
     */
    private function exports(string $stage): array
    {
        $rows = [];
        foreach ($this->exportEntries($stage) as $entry) {
            $rows[] = ['entry_id' => $entry->id] + $entry->extract([
                'path', 'size', 'mtime', 'ready', 'checksum', 'read_failed',
            ]);
        }

        return $rows;
    }

    /**
     * Verify the selected version before returning a bounded page of its bytes or text.
     */
    private function readFile(array $args): array
    {
        $id = $this->project->id;
        $r = null;
        $mtime = null;
        $cache = new FileCache();
        if (isset($args['revision_id'])) {
            $r = $this->readableRevision($args['revision_id']);
            if ($r->source_revision) {
                throw new StorageException(__('Povezani dokument odprite v BIMoblaku.'));
            }
            $stage = $r->document->stage;
            $path = Workflow::destination($r->document);
            $size = $r->size;
            $root = dirname($this->stageRoot($this->stage($stage)));
            $checksum = $r->checksum;
            $stream = $cache->remember($checksum, $size, fn() => $this->withStorage(
                fn(StorageInterface $fs) => (new Workflow($fs, $root))->content($r),
            ));
        } else {
            $stage = $args['stage'];
            $path = $this->workingPath($stage, $args['path']);
            $source = $this->fileRoot($stage, $args['trash'] ?? false) . '/' . $path;
            $location = $this->linkedSpace()->location_key;
            [$stream, $size, $mtime, $checksum] = $this->withStorage(function (StorageInterface $fs) use (
                $source,
                $args,
                $cache,
                $location,
            ): array {
                [$size, $mtime] = $fs->metadata($source);
                if (($args['size'] ?? $size) !== $size || ($args['mtime'] ?? $mtime) !== $mtime) {
                    throw new ToolException('The working file changed. Refresh and try again.');
                }

                $checksum = $cache->working($location, $source, $size, $mtime);
                $stream = $checksum ? $cache->open($checksum, $size) : null;
                if (!$stream) {
                    $stream = $fs->download($source, $size, $mtime);
                    $checksum = FileTransfer::checksum($stream, $size);
                    $cache->working($location, $source, $size, $mtime, $checksum);
                    $cache->store($checksum, $stream, $size);
                }

                return [$stream, $size, $mtime, $checksum];
            });
        }
        try {
            if (($args['checksum'] ?? $checksum) !== $checksum) {
                throw new ToolException('File checksum changed. Restart the download.');
            }
            $offset = $args['offset'] ?? 0;
            $length = $args['length'] ?? 24576;
            $format = $args['format'] ?? 'base64';
            if ($format === 'base64') {
                if ($offset > $size || fseek($stream, $offset) !== 0) {
                    throw new ToolException('Invalid file offset.');
                }
                $bytes = stream_get_contents($stream, $length);
                $data = base64_encode($bytes);
                $next = $offset + strlen($bytes);
                $total = $size;
            } else {
                if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf') {
                    try {
                        $text = Cache::remember('text_' . $checksum, static fn(): string => implode(
                            "\f",
                            (new PopplerTools())->extractPages(stream_get_meta_data($stream)['uri']),
                        ), 'cde_index');
                    } catch (RuntimeException) {
                        throw new ToolException('Could not extract PDF text. Read the file as base64.');
                    }
                } else {
                    if ($size > 16 * 1024 * 1024) {
                        throw new ToolException('Use base64 chunks for text files over 16 MiB.');
                    }
                    $text = stream_get_contents($stream);
                }
                if (!mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
                    throw new ToolException('Not UTF-8 text. Use base64.');
                }
                $data = mb_substr($text, $offset, $length);
                $next = $offset + mb_strlen($data);
                $total = mb_strlen($text);
            }
            // A large file takes many calls. Record the read, not every part of it.
            if (Journal::firstRead($this->user->id, $checksum, $offset === 0)) {
                (new Journal())->log($id, $stage, $this->user->id, 'download', $path, $r?->document_id, $r?->id);
            }

            return compact('stage', 'path', 'size', 'mtime', 'checksum', 'format', 'offset', 'data', 'total') +
                ['next_offset' => $next < $total ? $next : null];
        } finally {
            fclose($stream);
        }
    }

    /**
     * Keep all new files and registrations within the selected active WIP area.
     */
    private function workingFile(string $name, array $args): array
    {
        $stage = $args['stage'];
        $this->requireActive($stage);
        $id = $this->project->id;
        $actor = $this->user->id;
        $root = $this->fileRoot($stage, false);
        if (isset($args['folder'])) {
            $folder = $args['folder'];
            if (!$this->permits($stage, $folder, true)) {
                throw new ForbiddenException();
            }
            if ($name === 'set_cde_export_folder') {
                if (!$this->role->managesFiles() || substr_count($folder, '/') > 48) {
                    throw new ForbiddenException();
                }
                if (!$this->preview) {
                    $location = new Location($this->project->owner_id);
                    $this->withStorage(fn(StorageInterface $fs) => (new Register($fs, $location))
                        ->setExportFolder($this->linkedSpace(), $stage, $folder, $args['enabled']));
                }

                return $args;
            }
            if (strlen($args['base64']) > 4 * ceil(CdeTool::uploadLimit() / 3)) {
                throw new ToolException('Upload exceeds CDE size limit.');
            }
            $bytes = base64_decode($args['base64'], true);
            if ($bytes === false || $bytes === '') {
                throw new ToolException('Invalid or empty base64 upload.');
            }
            $path = $this->workingPath($stage, $folder . '/' . $args['filename']);
            $stream = new Stream('php://temp', 'w+b');
            $stream->write($bytes);
            $stream->rewind();
            $file = new UploadedFile($stream, strlen($bytes), UPLOAD_ERR_OK, $args['filename']);
            FileTransfer::validate($file);
            if (!$this->preview) {
                $target = $root . '/' . $folder;
                $this->withStorage(fn(StorageInterface $fs) => FileTransfer::upload($fs, $target, $file));
                (new Journal())->log($id, $stage, $actor, 'uploaded', $path);
            }

            return compact('stage', 'path') + ['size' => strlen($bytes), 'checksum' => hash('sha256', $bytes)];
        }
        $path = $this->workingPath($stage, $args['path']);
        if ($name === 'move_cde_file') {
            if (!$this->preview) {
                $this->moveWorking($stage, $path, $args['size'], $args['mtime'], $args['operation'] === 'restore');
            }

            return $args;
        }
        $doc = $this->withStorage(function (StorageInterface $fs) use ($root, $id, $stage, $path, $actor) {
            $fs->metadata($root . '/' . $path);

            return (new Workflow($fs, dirname($root, 2)))->register($id, $stage, $path, $actor);
        });

        return compact('stage', 'path') + ['document_id' => $doc->id, 'edit_version' => $doc->edit_version];
    }

    /**
     * Use a transient entry for WIP and require the selected checksum for indexed exports.
     */
    private function submit(array $args): array
    {
        $id = $this->project->id;
        $entries = $this->fetchTable('Entries');
        $direct = !isset($args['entry_id']);
        if ($direct) {
            $entry = $entries->newEmptyEntity();
            $fields = array_intersect_key($args, array_flip(['stage', 'path', 'size', 'mtime']));
            $entry->patch(['project_id' => $id] + $fields);
        } else {
            $entry = $entries->find()->where([
                'id' => $args['entry_id'], 'project_id' => $id, 'is_folder' => false,
            ])->firstOrFail();
        }
        $stage = $entry->stage;
        $path = $this->workingPath($stage, $entry->path);
        $layout = $this->stages[$stage];
        if (
            !$direct &&
            (!Register::isExport($path, $layout) || !$entry->ready || $entry->checksum !== $args['checksum'])
        ) {
            throw new StorageException(__('The export changed. Scan again before submitting.'));
        }
        $purpose = Issue::code($stage, $args['purpose']);
        $reviewer = $this->reviewer($stage, false, $args['reviewer_id'] ?? null);
        $root = dirname($this->stageRoot($layout['folder']));
        $result = compact('stage', 'path', 'purpose') + ['reviewer_id' => $reviewer];
        if ($this->preview) {
            return $result;
        }
        $r = $this->withStorage(fn(StorageInterface $fs) => (new Workflow($fs, $root))->submit(
            $entry,
            $layout,
            $purpose,
            $this->user->id,
            $reviewer,
            $args['reissue'] ?? null,
            $direct,
        ));

        return $result + ['revision_id' => $r->id, 'document_id' => $r->document_id, 'number' => $r->number];
    }
}
