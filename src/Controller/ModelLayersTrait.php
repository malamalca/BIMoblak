<?php
declare(strict_types=1);

namespace App\Controller;

trait ModelLayersTrait
{
    /**
     * The primary file can be a draft. Additional coordination layers are current, readable releases.
     */
    private function modelLayers(string $stage, string $filename, ?string $primaryChecksum = null): void
    {
        $ifc = in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['ifc', 'ifczip'], true);
        $this->set('ifc', $ifc);
        if (!$ifc) {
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
                !in_array(strtolower(pathinfo($revision->storage_path, PATHINFO_EXTENSION)), ['ifc', 'ifczip'], true) ||
                !$this->canReadRevision($revision)
            ) {
                continue;
            }
            $layers[$revision->checksum] = $revision;
        }
        $this->set('layers', $layers);
    }
}
