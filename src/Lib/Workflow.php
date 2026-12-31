<?php
declare(strict_types=1);

namespace App\Lib;

use App\Lib\Review\ReviewHistory;
use App\Lib\Review\ReviewService;
use App\Lib\Review\ReviewWorkflow;
use App\Lib\Storage\FileExistsException;
use App\Lib\Storage\FileTransfer;
use App\Lib\Storage\StorageInterface;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Utility\Text;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Working paths identify registrations. Only explicit submissions create protected files.
 */
final class Workflow
{
    use LocatorAwareTrait;

    /**
     * All storage paths are relative to the linked project, never a browser-supplied NAS root.
     */
    public function __construct(private StorageInterface $station, private string $projectRoot)
    {
    }

    /**
     * Registration is independent of the transient export index.
     */
    public function register(
        string $projectId,
        string $stage,
        string $path,
        string $actor,
        bool $newOnly = false,
    ): EntityInterface {
        $documents = $this->fetchTable('Documents');
        $key = ['project_id' => $projectId, 'path_key' => hash('sha256', $stage . '/' . $path)];
        $document = $documents->find()->where($key)->first();
        if ($document && $newOnly) {
            throw new StorageException(__('This file already has a document ID.'));
        }
        if (!$document) {
            $document = $documents->newEmptyEntity();
            $document->patch($key + [
                'stage' => $stage, 'path' => $path, 'latest' => 0, 'shared' => 0, 'published' => 0, 'edit_version' => 0,
            ] + DocumentMetadata::defaults($path));
            $documents->getConnection()->transactional(function () use ($documents, $document, $actor): void {
                $documents->saveOrFail($document, ['atomic' => false]);
                (new Journal())->log(
                    $document->project_id,
                    $document->stage,
                    $actor,
                    'registered',
                    $document->path,
                    $document->id,
                );
            });
        }

        return $document;
    }

    /**
     * Verify both sides of the transfer. Never reuse an existing registration or overwrite a working file.
     * The transfer precedes the transaction. A failed registration leaves an ordinary unregistered WIP file.
     */
    public function carry(
        EntityInterface $revision,
        string $stage,
        string $wip,
        string $path,
        string $actor,
    ): EntityInterface {
        $table = $this->fetchTable('Documents');
        $target = $wip . '/' . $path;
        $stream = $this->content($revision);
        try {
            $this->station->uploadStream(dirname($target), basename($target), $stream);
            $this->verifyUpload($target, $revision->size, $revision->checksum);
        } finally {
            fclose($stream);
        }

        return $table->getConnection()->transactional(function () use (
            $revision,
            $stage,
            $path,
            $actor,
            $table,
        ): EntityInterface {
            $id = $revision->document->project_id;
            $doc = $this->register($id, $stage, $path, $actor, true);
            $meta = DocumentMetadata::submitted($revision);
            $fields = array_flip(['document_no', 'title', 'document_type', 'classification']);
            $doc->patch(array_intersect_key($meta, $fields));
            $doc->origin_revision_id = $revision->id;
            $table->saveOrFail($doc);
            (new Journal())->log($id, $stage, $actor, 'copied', $path, $doc->id);

            return $doc;
        });
    }

    /**
     * Preserve the original filename. Reserve a single SMB destination for a document
     * even if files with the same name appear in different export subfolders.
     */
    public static function destination(EntityInterface $document, ?array $stage = null): string
    {
        if ($document->source_link) {
            return $document->source_type;
        }
        if ($document->release_path) {
            return $document->release_path;
        }
        if (!$document->latest && $stage !== null && Register::isExport($document->path, $stage)) {
            $discipline = DocumentMetadata::discipline($document->path, $stage);

            return ltrim($discipline . '/' . basename($document->path), '/');
        }
        // Preserve the original destination for older releases without a stored release_path.
        $first = explode('/', $document->path, 2)[0];
        $prefix = !str_contains($document->path, '/') || in_array($first, ['EXPORT', '05_EXPORT'], true)
            ? '' : $first . '/';

        return $prefix . basename($document->path);
    }

    /**
     * Verify indexed exports against their scan. Direct WIP submissions hash the checked live stream.
     * Transfer to a staging folder first. The transaction only moves the verified copy within protected storage,
     * so the document stays locked for a moment instead of the whole transfer.
     */
    public function submit(
        EntityInterface $entry,
        array $stage,
        string $purpose,
        string $author,
        ?string $reviewer = null,
        ?string $reissue = null,
        bool $direct = false,
    ): EntityInterface {
        $documents = $this->fetchTable('Documents');
        $revisions = $this->fetchTable('Revisions');
        $code = Issue::code($entry->stage, $purpose);
        $source = $this->projectRoot . '/' . $stage['folder'] . '/01_WIP/' . $entry->path;
        $staged = null;
        $stream = $this->station->download($source, $entry->size, $entry->mtime);
        try {
            $checksum = FileTransfer::checksum($stream, $entry->size);
            if ($direct) {
                $entry->checksum = $checksum;
            } elseif ($checksum !== $entry->checksum) {
                throw new StorageException(__('The export changed. Scan again before submitting.'));
            }
            $known = $documents->find()->where([
                'project_id' => $entry->project_id, 'path_key' => hash('sha256', $entry->stage . '/' . $entry->path),
            ])->first();
            $this->previousRevision($known, $entry, $code, $reissue);
            $naming = new NamingRules();
            $rules = $naming->load($entry->project_id);
            if ($rules) {
                // Register the file before the check, so a refused submission has a card to correct.
                $known ??= $this->register($entry->project_id, $entry->stage, $entry->path, $author);
                $naming->submission($known, $rules);
            }
            $staged = $this->projectRoot . '/_CDE_STORAGE/_STAGING/' . str_replace('-', '', Text::uuid()) . '/' .
                basename($known ? self::destination($known, $stage) : $entry->path);
            $this->station->uploadStream(dirname($staged), basename($staged), $stream, true);
            $this->verifyUpload($staged, $entry->size, $entry->checksum);
            [, $stagedTime] = $this->station->metadata($staged);

            return $documents->getConnection()->transactional(function () use (
                $entry,
                $stage,
                $documents,
                $revisions,
                $staged,
                $stagedTime,
                $purpose,
                $code,
                $reissue,
                $author,
                $reviewer,
                $naming,
                $rules,
            ): EntityInterface {
                $rules = $rules ? $naming->load($entry->project_id, true) : [];
                $doc = $this->register($entry->project_id, $entry->stage, $entry->path, $author);
                $metadata = $naming->submission($doc, $rules);
                // Another submission may have finished during the transfer.
                $this->previousRevision($doc, $entry, $code, $reissue);
                $target = self::destination($doc, $stage);
                $stem = pathinfo($target, PATHINFO_FILENAME);
                if (!Location::validName($stem) || !Location::validPath($target)) {
                    throw new StorageException(__('Check the document name and submission purpose.'));
                }
                $directory = $doc->stage . '/' . (dirname($target) === '.' ? '' : dirname($target) . '/') . $stem;
                $targetKey = hash('sha256', mb_strtolower($doc->stage . '/' . $target));
                if (
                    $documents->exists([
                        'project_id' => $doc->project_id, 'target_key' => $targetKey, 'id !=' => $doc->id,
                    ])
                ) {
                    throw new StorageException(__('Another document already uses this export name.'));
                }
                $number = $doc->latest + 1;
                // Serialize competing submissions before placing the permanent, non-overwriting copy.
                if (
                    !$documents->updateAll(
                        ['latest' => $number, 'target_key' => $targetKey, 'release_path' => $target],
                        ['id' => $doc->id, 'latest' => $doc->latest, 'edit_version' => $doc->edit_version],
                    )
                ) {
                    throw new StorageException(__('Document changed. Reload and try again.'));
                }
                $path = '_CDE_STORAGE/' . $directory . sprintf('/R%02d/', $number) . basename($target);
                $revision = $revisions->newEmptyEntity();
                $revision->patch([
                    'document_id' => $doc->id, 'number' => $number, 'storage_path' => $path,
                    'size' => $entry->size, 'mtime' => $entry->mtime, 'checksum' => $entry->checksum,
                    'author_id' => $author, 'created' => DateTime::now(), 'purpose' => $purpose,
                    'purpose_code' => $code,
                    'document_metadata' => $metadata, 'reviewer_id' => $reviewer,
                ]);
                $revisions->saveOrFail($revision, ['atomic' => false]);
                (new Journal())->revision($revision->id, $author, 'submitted');
                if ($reviewer) {
                    (new ReviewHistory())->record($revision, $author, 'assigned', '', $reviewer);
                }
                $copy = $this->projectRoot . '/' . $path;
                $this->place($copy, $revision, function () use ($staged, $copy, $entry, $stagedTime): void {
                    $this->station->moveFile($staged, dirname($copy), $entry->size, $stagedTime);
                });

                return $revision;
            });
        } finally {
            fclose($stream);
            if ($staged) {
                $this->discard($staged);
            }
        }
    }

    /**
     * Return the latest revision unless the submission is outdated or repeats its content.
     */
    private function previousRevision(
        ?EntityInterface $doc,
        EntityInterface $entry,
        string $code,
        ?string $reissue,
    ): ?EntityInterface {
        $last = $doc?->latest ? $this->fetchTable('Revisions')->find()->where([
            'document_id' => $doc->id, 'number' => $doc->latest,
        ])->firstOrFail() : null;
        if ($reissue !== null && (!$last || $last->id !== $reissue)) {
            throw new StorageException(__('Document changed. Reload and try again.'));
        }
        if (
            $last && $last->checksum === $entry->checksum &&
            !ReviewWorkflow::canResubmit($last, $doc) && (!$reissue || $code === $last->purpose_code)
        ) {
            throw new StorageException(__('Identical content is already in review or issued for this purpose.'));
        }

        return $last;
    }

    /**
     * Clean up after a move or a failed submission. An error here must not hide the result of the submission.
     */
    private function discard(string $staged): void
    {
        try {
            $this->station->discardStaged($staged);
        } catch (StorageException | ExceptionInterface $e) {
            // The integrity check reports the leftover file after a day.
            Log::warning(sprintf('Staged CDE copy was not removed: %s', $e->getMessage()));
        }
    }

    /**
     * Read a copy back from the NAS and compare its content.
     */
    private function verifyCopy(string $path, int $size, string $checksum): void
    {
        $copy = $this->station->download($path, $size, null);
        try {
            if (FileTransfer::checksum($copy, $size) !== $checksum) {
                throw new StorageException(__('The saved revision failed verification.'));
            }
        } finally {
            fclose($copy);
        }
    }

    /**
     * Verify a new copy. Explain the refusal when the server itself changed the file.
     */
    private function verifyUpload(string $path, int $size, string $checksum): void
    {
        if (!$this->station->rewrites($path)) {
            $this->verifyCopy($path, $size, $checksum);

            return;
        }
        // Use the stored size, so that a changed file is not taken for an interrupted download.
        [$stored] = $this->station->metadata($path);
        $copy = $this->station->download($path, $stored, null);
        try {
            if ($stored !== $size || FileTransfer::checksum($copy, $stored) !== $checksum) {
                throw new StorageException(__(
                    'SharePoint changes Word and Excel files, so they cannot become revisions. Submit a PDF instead.',
                ));
            }
        } finally {
            fclose($copy);
        }
    }

    /**
     * Adopt a leftover copy after rollback only if size and checksum match.
     *
     * @param callable(): void $write Refuses to replace an existing file with FileExistsException.
     */
    private function place(string $target, EntityInterface $revision, callable $write): void
    {
        try {
            $write();

            return;
        } catch (FileExistsException) {
            // Check the existing copy below.
        }
        try {
            $this->verifyCopy($target, $revision->size, $revision->checksum);
        } catch (StorageException | ExceptionInterface) {
            throw new StorageException(__(
                'Existing file could not be verified. Ask an administrator to reconcile {0} before retrying.',
                substr($target, strlen($this->projectRoot) + 1),
            ));
        }
    }

    /**
     * Downloads and releases always read the authoritative copy, never WIP or an SMB mirror.
     *
     * @return resource
     */
    public function content(EntityInterface $revision)
    {
        if ($revision->source_revision) {
            throw new StorageException(__('Invalid revision path.'));
        }
        $path = $revision->storage_path;
        if (!str_starts_with($path, '_CDE_STORAGE/') || !Location::validPath($path)) {
            throw new StorageException(__('Invalid revision path.'));
        }
        $stream = $this->station->download($this->projectRoot . '/' . $path, $revision->size, null);
        if (FileTransfer::checksum($stream, $revision->size) !== $revision->checksum) {
            fclose($stream);
            throw new StorageException(__('The saved revision failed verification.'));
        }

        return $stream;
    }

    /**
     * Resolve the live copy from the registered release path for both issuance and withdrawal.
     */
    private function mirrorPath(EntityInterface $doc, string $folder, string $state): string
    {
        $directory = match ($state) {
            'shared' => '02_SHARED',
            'published' => '03_PUBLISHED',
            default => throw new StorageException(__('This revision cannot be released.')),
        };
        $path = self::destination($doc);
        if (!Location::validPath($path)) {
            throw new StorageException(__('Invalid revision path.'));
        }

        return $this->projectRoot . '/' . $folder . '/' . $directory . '/' . $path;
    }

    /**
     * Compare the live copy with the revision before the withdrawal locks the document.
     *
     * @return int Modification time that identifies the verified copy.
     */
    public function verifyMirror(EntityInterface $revision, string $folder, string $state): int
    {
        $source = $this->mirrorPath($revision->document, $folder, $state);
        [$size, $mtime] = $this->station->metadata($source);
        if ($size !== $revision->size) {
            throw new StorageException(__('The saved revision failed verification.'));
        }
        $this->verifyCopy($source, $size, $revision->checksum);

        return $mtime;
    }

    /**
     * Move only the verified mirror, outside both live folders and the restorable WIP trash.
     */
    public function retireMirror(EntityInterface $revision, string $folder, string $state, int $mtime): void
    {
        $source = $this->mirrorPath($revision->document, $folder, $state);
        $destination = $this->projectRoot . '/_CDE_STORAGE/_WITHDRAWN/' . $revision->id . '/' . $state;
        // An edit after the check changes the size or the time and stops the move.
        $this->station->moveFile($source, $destination, $revision->size, $mtime);
    }

    /**
     * Advance one current pointer and record its authorization once.
     * Hold the document lock during the upload on purpose: without it two releases could leave the content of one
     * and the pointer of the other. A staged copy could also keep the access rules of protected storage after a move.
     */
    public function release(
        EntityInterface $revision,
        string $folder,
        string $state,
        string $actor,
        string $comment = '',
        bool $confirmed = false,
        bool $direct = false,
        mixed $confirmedNewer = null,
    ): void {
        $doc = $revision->document;
        $target = $this->mirrorPath($doc, $folder, $state);
        $stream = $this->content($revision);
        try {
            (new ReviewService())->release(
                $revision,
                $state,
                $actor,
                $comment,
                $confirmed,
                $direct,
                $confirmedNewer,
                function (bool $replace) use ($target, $revision, $stream): void {
                    $this->place($target, $revision, function () use ($target, $stream, $replace): void {
                        $this->station->uploadStream(dirname($target), basename($target), $stream, true, $replace);
                    });
                },
            );
        } finally {
            fclose($stream);
        }
    }
}
