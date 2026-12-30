<?php
declare(strict_types=1);

namespace App\Controller;

use App\Lib\Viewer\IfcViewer;
use App\Lib\Viewer\ViewerRegistry;

trait ViewerTrait
{
    /**
     * The primary file can be a draft. Additional coordination layers are current, readable releases.
     */
    private function prepareViewer(string $stage, ?string $filename, ?string $primaryChecksum = null): void
    {
        $viewer = $filename !== null ? ViewerRegistry::resolve($filename) : null;
        $this->set('viewer', $viewer);
        if (!$viewer instanceof IfcViewer) {
            return;
        }
        $layers = [];
        $query = $this->fetchTable('Revisions')->find()->contain(['Documents'])
            ->where([
                'Documents.project_id' => $this->project->id, 'Documents.stage' => $stage,
                'OR' => ['Revisions.shared_at IS NOT' => null, 'Revisions.published_at IS NOT' => null],
            ])->orderByDesc('Revisions.number');
        foreach ($query as $revision) {
            $doc = $revision->document;
            if (
                $revision->checksum === $primaryChecksum || isset($layers[$revision->checksum]) ||
                !in_array($revision->number, [$doc->shared, $doc->published], true) ||
                !$viewer->supports($revision->storage_path) ||
                !$this->canReadRevision($revision)
            ) {
                continue;
            }
            $layers[$revision->checksum] = $revision;
        }
        $this->set('layers', $layers);
    }
}
