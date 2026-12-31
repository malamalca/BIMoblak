<?php
declare(strict_types=1);

namespace App\View;

class PortalView extends AppView
{
    /**
     * @inheritDoc
     */
    public function initialize(): void
    {
        parent::initialize();
        $this->Form->setTemplates(['formGroup' => '{{label}}{{input}}']);
    }

    /**
     * Route a stage link to the controller responsible for the requested tab.
     */
    public function stageUrl(string $id, array $query): array
    {
        if (($query['tab'] ?? null) === 'overview') {
            return [
                'controller' => 'Projects', 'action' => 'overview', $id,
                '?' => ['stage' => $query['stage'] ?? null],
            ];
        }
        $route = match ($query['tab'] ?? null) {
            'documents', 'models', 'trash' => ['controller' => 'Files', 'action' => 'index'],
            'audit' => ['controller' => 'Notifications', 'action' => 'audit'],
            'notifications' => ['controller' => 'Notifications', 'action' => 'index'],
            'handovers' => ['controller' => 'Handovers', 'action' => 'index'],
            'annotations' => ['controller' => 'Reviews', 'action' => 'annotations'],
            default => ['controller' => 'Documents', 'action' => 'index'],
        };

        return $route + [$id, '?' => $query];
    }
}
