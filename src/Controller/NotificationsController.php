<?php
declare(strict_types=1);

namespace App\Controller;

use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use Cake\I18n\DateTime;

class NotificationsController extends PortalController
{
    use StageViewTrait;

    /**
     * Show the current user’s project notifications.
     */
    public function index(string $id): void
    {
        $this->feed($id, false);
    }

    /**
     * Display the project audit trail.
     */
    public function audit(string $id): void
    {
        $this->feed($id, true);
    }

    /**
     * Load the activity feed for the selected stage and mode.
     */
    private function feed(string $id, bool $audit): void
    {
        $this->request->allowMethod('get');
        $stage = $this->openStage($id);
        if ($audit && !$this->role->managesFiles()) {
            throw new ForbiddenException();
        }
        $this->stageData($id, $stage, $audit ? 'audit' : 'notifications');
        if ($stage !== null) {
            [$events, $names, $next] = $this->activity($stage, $audit, $this->request->getQuery('before'));
            $ids = array_column($events, 'id');
            // The header counter stops at 100, so read the state of the displayed events directly.
            $new = $audit || !$ids ? [] : $this->fetchTable('Notifications')->find()->select(['activity_id'])->where([
                'user_id' => $this->getCurrentUser()->id, 'activity_id IN' => $ids,
                'seen_at IS' => null, 'status !=' => 'skipped',
            ])->all()->extract('activity_id')->toList();
            $this->set(compact('events', 'audit', 'next', 'names', 'new'));
        }
    }

    /**
     * Mark only the displayed activity IDs for this recipient, leaving later arrivals unread.
     */
    public function seen(string $id, string $stage): ?Response
    {
        $this->request->allowMethod(['post']);
        $this->openProject($id);
        $this->stage($stage);
        $ids = $this->request->getData('activities');
        if (!is_string($ids) || !preg_match('/^\d+(,\d+){0,49}$/D', $ids)) {
            throw new ForbiddenException();
        }
        $events = $this->fetchTable('ActivityLogs')->find()->select(['id'])->where([
            'project_id' => $id, 'stage' => $stage, 'id IN' => explode(',', $ids),
        ]);
        $this->fetchTable('Notifications')->updateAll(['seen_at' => DateTime::now()], [
            'user_id' => $this->getCurrentUser()->id, 'activity_id IN' => $events, 'seen_at IS' => null,
        ]);
        if ($this->request->is('ajax')) {
            return $this->response->withStatus(204);
        }

        return $this->redirect(['action' => 'index', $id, '?' => ['stage' => $stage, 'tab' => 'notifications']]);
    }
}
