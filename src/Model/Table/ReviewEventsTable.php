<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Lib\Review\ReviewHistory;
use Cake\ORM\Table;

class ReviewEventsTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_review_events');
        $this->getSchema()->setColumnType('anchor', 'json');
        $this->belongsTo('Revisions', ['className' => 'Revisions']);
    }

    /**
     * Only request revisions that passed the caller's file access check.
     * Do not load snapshots, approvals, assignments or internal decision comments.
     */
    public function discussions(array $revisionIds, bool $countOnly = false, bool $latestOnly = false): array
    {
        $threads = [];
        foreach (array_chunk($revisionIds, 500) as $ids) {
            $query = $this->find()->where(['revision_id IN' => $ids]);
            if ($countOnly) {
                $query->select(['id', 'revision_id', 'annotation_id', 'action'])->where([
                    'action IN' => ['comment', 'note_removed', 'note_resolved', 'note_reopened'],
                ]);
            } else {
                $query->selectAllExcept($this, ['snapshot'])->where([
                    'OR' => ['action' => 'comment', 'annotation_id IS NOT' => null],
                ]);
            }
            $events = $query->orderByAsc('id')->all()->groupBy('revision_id');
            foreach ($events as $rows) {
                $threads += ReviewHistory::current($rows)['threads'];
            }
        }

        // Filter after replay so pins on the same sheet keep their original numbers.
        if ($latestOnly) {
            foreach ($this->successors(array_keys($threads)) as $link) {
                unset($threads[$link->source_annotation_id]);
            }
        }

        return $threads;
    }

    /**
     * Only return identifiers for access checks. The target revision may be private.
     */
    public function successors(array $annotations): iterable
    {
        foreach (array_chunk($annotations, 500) as $ids) {
            yield from $this->find()->select(['id', 'revision_id', 'source_annotation_id', 'action'])
                ->where(['source_annotation_id IN' => $ids]);
        }
    }

    /**
     * Stream the latest snapshot for each active pin without loading all PNGs into memory.
     */
    public function withSnapshots(string $revisionId, array $notes): iterable
    {
        $bySnapshot = [];
        $roots = array_unique(array_filter(array_column($notes, 'root_annotation_id')));
        $origins = $roots ? $this->find()->select(['id', 'revision_id'])->where(['id IN' => array_values($roots)])
            ->all()->combine('id', 'revision_id')->toArray() : [];
        foreach ($notes as $note) {
            $bySnapshot[$note->snapshot_id] = $note;
        }
        $rows = $this->find()->select(['id', 'snapshot'])->where([
            'revision_id' => $revisionId, 'id IN' => array_keys($bySnapshot),
        ])->orderByAsc('id')->disableBufferedResults();
        foreach ($rows as $row) {
            $note = clone $bySnapshot[$row->id];
            $note->root_revision_id = $origins[$note->root_annotation_id ?? 0] ?? $revisionId;
            $note->snapshot = $row->snapshot;
            yield $note;
        }
    }
}
