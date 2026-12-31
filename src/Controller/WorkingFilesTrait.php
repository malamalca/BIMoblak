<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\CdeRole;
use App\Lib\Location;
use App\Lib\Register;
use App\Lib\Storage\PathNotFoundException;
use App\Lib\Storage\StorageInterface;
use App\Lib\Storage\StorageProvider;
use App\Lib\StorageException;
use Cake\Http\Exception\ForbiddenException;

/** WIP is also the landing page for project members who can work on files. */
trait WorkingFilesTrait
{
    /**
     * Prepare the working folder, model viewer or trash for the stage.
     */
    private function workingFiles(string $id, ?string $stage, string $tab): void
    {
        if (!$this->canWork || !in_array($tab, ['documents', 'models', 'trash'], true)) {
            throw new ForbiddenException();
        }
        $this->stageData($id, $stage, $tab);
        if ($stage === null) {
            return;
        }
        $this->stageDocuments($id, $stage, $tab);
        $folder = $this->request->getQuery('folder', $this->role === CdeRole::Contributor ? $this->discipline : '');
        if (!is_string($folder)) {
            throw new ForbiddenException();
        }
        $visible = [];
        $uploadFolder = null;
        if ($folder !== '' ? !$this->permits($stage, $folder, true) : !$this->role->managesFiles()) {
            throw new ForbiddenException();
        }
        $recursive = $tab !== 'documents' || $this->request->getQuery('q', '') !== '' ||
            $this->request->getQuery('all') === '1';
        try {
            $location = new Location($this->project->owner_id);
            $root = $this->fileRoot($stage, $tab === 'trash');
            [$folder, $visible] = StorageProvider::run(function (StorageInterface $fs) use (
                $location,
                $root,
                $stage,
                $folder,
                $recursive,
            ): array {
                $register = new Register($fs, $location);
                $layout = $this->stages[$stage];
                $items = $register->browse($root, $layout, $folder, $recursive);
                if (!$recursive && $folder === '') {
                    $folders = array_filter($items, function ($item) use ($stage) {
                        return $item->is_folder && $this->permits($stage, $item->path, true);
                    });
                    if (count($folders) === 1) {
                        $folder = reset($folders)->path;
                        $items = $register->browse($root, $layout, $folder, false);
                    }
                }

                return [$folder, $items];
            });
            if (!$recursive && $folder !== '') {
                $uploadFolder = $folder;
            }
        } catch (StorageException $e) {
            // The protected mirror is created on the first move to Trash.
            if ($tab !== 'trash' || !$e instanceof PathNotFoundException) {
                $this->Flash->error($e->getMessage());
            }
        }
        $this->set(compact('folder', 'visible', 'uploadFolder'));
    }
}
