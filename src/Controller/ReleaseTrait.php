<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\StorageException;
use Cake\Http\Response;

trait ReleaseTrait
{
    /**
     * A direct publication is both a review decision and a release. Enforce both permissions.
     */
    private function authorizeRelease(string $id, string $revisionId, string $state, bool $direct): ?Response
    {
        $revision = $this->revision($id, $revisionId);
        try {
            $this->releaseRevision($revision, $state, $direct, $this->request->getData());
            $this->Flash->success(__('Revision authorized.'));
        } catch (StorageException $e) {
            $this->Flash->error($e->getMessage());
        }

        return $this->redirect(['controller' => 'Reviews', 'action' => 'review', $id, $revisionId]);
    }
}
