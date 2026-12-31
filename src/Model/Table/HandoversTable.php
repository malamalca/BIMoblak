<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Lib\StorageException;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Table;

/** Approved sets of published revisions. Neither the set nor a decision ever changes. */
class HandoversTable extends Table
{
    use LocatorAwareTrait;

    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_handovers');
        $this->getSchema()->setColumnType('revisions', 'json');
    }

    /**
     * Record the approval. The caller resolves the revisions and the client from permitted lists.
     *
     * @param list<string> $revisions
     */
    public function approve(
        string $project,
        string $stage,
        mixed $title,
        mixed $criteria,
        array $revisions,
        string $client,
        string $actor,
    ): EntityInterface {
        $title = is_string($title) ? trim($title) : '';
        if ($title === '' || mb_strlen($title) > 255 || preg_match('/[\x00-\x1f\x7f]/', $title)) {
            throw new StorageException(__('Enter a handover title.'));
        }
        if (!$revisions) {
            throw new StorageException(__('Select at least one published revision.'));
        }
        $handover = $this->newEmptyEntity();
        $handover->patch([
            'project_id' => $project, 'stage' => $stage, 'title' => $title,
            'criteria' => $this->text($criteria), 'revisions' => $revisions,
            'approved_by' => $actor, 'approved' => DateTime::now(), 'client_id' => $client,
        ]);

        return $this->saveOrFail($handover);
    }

    /**
     * Save the only decision of the client. A withdrawn or replaced revision can no longer be accepted.
     */
    public function decide(EntityInterface $handover, mixed $decision, mixed $comment): void
    {
        $comment = $this->text($comment);
        if (!in_array($decision, ['accepted', 'rejected'], true)) {
            throw new StorageException(__('Choose a decision.'));
        }
        if ($decision === 'rejected' && $comment === null) {
            throw new StorageException(__('Enter the reason for rejection.'));
        }
        if ($decision === 'accepted') {
            $published = $this->fetchTable('Revisions')->find()->contain(['Documents'])->where([
                'Revisions.id IN' => $handover->revisions, 'Revisions.number = Documents.published',
            ])->count();
            if ($published !== count($handover->revisions)) {
                throw new StorageException(__(
                    'Some revisions are no longer published. Reject this handover and request a new one.',
                ));
            }
        }
        $saved = $this->updateAll(
            ['decision' => $decision, 'comment' => $comment, 'decided' => DateTime::now()],
            ['id' => $handover->id, 'decision IS' => null],
        );
        if (!$saved) {
            throw new StorageException(__('This handover already has a decision.'));
        }
    }

    /**
     * Read an optional note.
     */
    private function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';
        if (mb_strlen($value) > 4000) {
            throw new StorageException(__('Enter at most 4000 characters.'));
        }

        return $value === '' ? null : $value;
    }
}
