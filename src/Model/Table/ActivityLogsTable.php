<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class ActivityLogsTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_activity_logs');
        $this->belongsTo('Revisions', ['className' => 'Revisions', 'joinType' => 'LEFT']);
    }

    /**
     * A replacement can have the same size and timestamp. Use event order, even when the
     * upload and submission happened in the same second. Release paths can differ from WIP.
     *
     * @return array<string, true> Working paths uploaded since their last submission.
     */
    public function pendingUploads(string $project, string $stage, array $latest): array
    {
        if (!$latest) {
            return [];
        }
        $paths = [];
        foreach ($latest as $revision) {
            $paths[$revision->document->path] = $revision->document_id;
        }
        $events = $this->find()->select(['document_id', 'action', 'path'])
            ->where([
                'project_id' => $project, 'stage' => $stage,
                'created >=' => min(array_column($latest, 'created')),
                'action IN' => ['submitted', 'uploaded', 'trashed', 'restored', 'relinked'],
            ])->orderByDesc('id')->disableHydration();
        $pending = [];
        foreach ($events as $event) {
            if ($event['action'] === 'submitted') {
                $revision = $latest[$event['document_id']] ?? null;
                if ($revision) {
                    unset($paths[$revision->document->path]);
                }
            } elseif (isset($paths[$event['path']])) {
                if ($event['action'] === 'uploaded') {
                    $pending[$event['path']] = true;
                }
                unset($paths[$event['path']]);
            }
            if (!$paths) {
                break;
            }
        }

        return $pending;
    }
}
