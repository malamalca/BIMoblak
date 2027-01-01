<?php
declare(strict_types=1);

namespace App\Lib;

use App\Lib\Storage\StorageInterface;
use App\Lib\Storage\StorageProvider;
use App\Model\Entity\Project;
use Cake\Database\Driver\Sqlite;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Validation\Validation;
use Normalizer;

/**
 * An administrator can isolate one unexpected file from the latest inventory.
 * The browser never supplies a storage path, size or modification time.
 */
final class FileQuarantine
{
    use LocatorAwareTrait;

    public const ROOT = '_CDE_STORAGE/_QUARANTINE';

    /**
     * Private retention areas are outside the inventory and cannot be selected as sources.
     */
    public static function excluded(string $directory): bool
    {
        return in_array(strtoupper($directory), [self::ROOT, '_CDE_STORAGE/_TRASH', '_CDE_STORAGE/_WITHDRAWN'], true);
    }

    /**
     * The project row prevents new document inserts during the move. Lock the existing documents
     * as well, since submission, release and withdrawal update those rows before changing storage.
     */
    public function move(Project $project, string $file, string $actor): string
    {
        $error = new StorageException(__('Check the latest report and verify files again before moving this file.'));
        if (!Validation::uuid($file)) {
            throw $error;
        }
        $location = new Location($project->owner_id);
        $storage = StorageProvider::create($location->settings);
        $spaces = $this->fetchTable('Spaces');
        $db = $spaces->getConnection();

        return $db->transactional(function () use ($project, $file, $actor, $error, $location, $storage, $spaces, $db) {
            $query = $spaces->find()->innerJoinWith('Projects')->where([
                'Spaces.project_id' => $project->id,
                'Projects.owner_id' => $project->owner_id,
                'Projects.active' => true,
            ]);
            if (!$db->getDriver() instanceof Sqlite) {
                $query->epilog('FOR UPDATE');
            }
            $space = $query->first() ?? throw $error;
            $report = $space->integrity_report;
            $index = array_find_key($report['candidates'] ?? [], fn($item) => $item['id'] === $file);
            if ($index === null || ($report['issues'][$index][0] ?? null) !== 'unregistered') {
                throw $error;
            }
            $path = $report['issues'][$index][1];
            $version = $report['candidates'][$index];
            $stages = StageLayout::read($space->stages);
            if (
                !self::allowed($path, $stages, $version['mtime']) ||
                $this->registered($project->id, $stages, $path)
            ) {
                throw $error;
            }

            $root = $location->project($space);
            $target = self::ROOT . '/' . $file . '/' . $path;
            unset($report['candidates'][$index]);
            $report['moved'][$index] = $target;
            $spaces->updateAll(['integrity_report' => $report, 'verify_requested' => true], [
                'project_id' => $project->id,
            ]);
            // Keep storage paths out of stage feeds. Only administrators see this log in storage settings.
            (new Journal())->log($project->id, '_INTEGRITY', $actor, 'quarantined', $target);
            try {
                $storage->run(function (StorageInterface $fs) use ($root, $path, $target, $version): void {
                    $fs->moveFile(
                        $root . '/' . $path,
                        $root . '/' . dirname($target),
                        $version['size'],
                        $version['mtime'],
                    );
                });
            } catch (StorageException $e) {
                throw new StorageException(
                    __('Move not confirmed. Verify files again and check quarantine before retrying.'),
                    0,
                    $e,
                );
            }

            return $target;
        });
    }

    /**
     * Rebuild the scan boundaries from the current stage layout. Staging copies get a day to finish.
     */
    private static function allowed(string $path, array $stages, int $mtime): bool
    {
        if (!Location::validPath($path)) {
            return false;
        }
        $parts = explode('/', $path, 3);
        if ($parts[0] === '_CDE_STORAGE' && isset($parts[1])) {
            return !self::excluded($parts[0] . '/' . $parts[1]) &&
                (strtoupper($parts[1]) !== '_STAGING' || $mtime <= time() - 86400);
        }

        return isset($parts[2]) && in_array($parts[0], array_column($stages, 'folder'), true) &&
            in_array($parts[1], ['02_SHARED', '03_PUBLISHED'], true);
    }

    /**
     * Also protect inconsistent records and names that alias the same file on case-insensitive storage.
     */
    private function registered(string $project, array $stages, string $path): bool
    {
        $documents = $this->fetchTable('Documents');
        $query = $documents->find()->select([
            'Documents.stage', 'Documents.shared', 'Documents.published', 'Documents.path',
            'Documents.release_path', 'Documents.source_link', 'Documents.source_type',
            'snapshot' => 'Revisions.storage_path',
        ])->leftJoinWith('Revisions')->where(['Documents.project_id' => $project]);
        if (!$documents->getConnection()->getDriver() instanceof Sqlite) {
            $query->epilog('FOR UPDATE');
        }
        $key = static fn(string $value) => mb_convert_case(Normalizer::normalize($value), MB_CASE_FOLD);
        $source = $key($path);
        foreach ($query as $doc) {
            if ($doc->snapshot && $key($doc->snapshot) === $source) {
                return true;
            }
            $folder = $stages[$doc->stage]['folder'] ?? null;
            if (!$folder || $doc->source_link) {
                continue;
            }
            $destination = Workflow::destination($doc);
            foreach (['shared' => '02_SHARED', 'published' => '03_PUBLISHED'] as $state => $directory) {
                if ($doc->get($state) && $key($folder . '/' . $directory . '/' . $destination) === $source) {
                    return true;
                }
            }
        }

        return false;
    }
}
