<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use App\Lib\StorageException;

/**
 * The standard folders of a project and its stages. The layout is the same on every storage server.
 */
final class ProjectFolders
{
    /**
     * Use the session of the surrounding operation.
     */
    public function __construct(private StorageInterface $storage)
    {
    }

    /**
     * Parents precede children so a newly created subtree needs no additional lookups.
     *
     * @return list<string>
     */
    private function stagePaths(array $stage): array
    {
        $folder = $stage['folder'];
        $paths = [$folder, $folder . '/01_WIP', $folder . '/02_SHARED', $folder . '/03_PUBLISHED'];
        foreach ($stage['disciplines'] as $discipline) {
            $paths[] = $folder . '/01_WIP/' . $discipline;
            $paths[] = $folder . '/02_SHARED/' . $discipline;
        }

        return $paths;
    }

    /**
     * Only request missing directories. Remember which standard paths CDE can later clean up.
     */
    public function provision(string $project, array $stages, ?array $existing = null): array
    {
        $common = ['00_PROJECT', '04_CONSTRUCTION', '06_HANDOVER', '_CDE_STORAGE'];
        $candidates = $existing === null ? array_fill_keys($common, null) : [];
        foreach ($stages as $code => $stage) {
            $paths = $this->stagePaths($stage);
            $previous = isset($existing[$code]) ? $this->stagePaths($existing[$code]) : [];
            $stages[$code]['managed'] = array_values(array_intersect($existing[$code]['managed'] ?? [], $paths));
            foreach (array_diff($paths, $previous) as $path) {
                $candidates[$path] = $code;
            }
        }
        $listings = $missing = [];
        foreach ($candidates as $path => $code) {
            $full = $project . '/' . $path;
            $parent = dirname($full);
            if (!isset($listings[$parent])) {
                $listings[$parent] = [];
                foreach ($this->storage->listing($parent) as $entry) {
                    $listings[$parent][mb_strtolower($entry->name)] = $entry;
                }
            }
            $entry = $listings[$parent][mb_strtolower(basename($full))] ?? null;
            if ($entry !== null) {
                if (!$entry->isFolder || $entry->path !== $full) {
                    throw new StorageException(__('Unexpected storage entry.'));
                }
                continue;
            }
            $listings[$full] = [];
            $missing[] = $full;
            if ($code !== null) {
                $stages[$code]['managed'][] = $path;
            }
        }
        $this->storage->createFolders($missing);

        return $stages;
    }

    /**
     * Visit only previously configured directories, children first. Never enumerate arbitrary
     * subtrees for removal or touch project-wide folders.
     */
    public function removeUnused(string $project, array $previous, array $stages): void
    {
        foreach ($previous as $code => $old) {
            $known = array_intersect($this->stagePaths($old), $old['managed'] ?? []);
            $keep = isset($stages[$code]) ? $this->stagePaths($stages[$code]) : [];
            $removed = array_diff($known, $keep);
            usort($removed, static fn($a, $b) => substr_count($b, '/') <=> substr_count($a, '/'));
            foreach ($removed as $path) {
                $this->storage->removeEmptyFolder($project . '/' . $path);
            }
        }
    }
}
