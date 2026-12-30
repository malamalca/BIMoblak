<?php
declare(strict_types=1);

namespace App\Lib;

use App\Lib\Review\ReviewHistory;
use Cake\Cache\Cache;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Append-only portal actions. No SMB editor is inferred from a scan.
 */
final class Journal
{
    use LocatorAwareTrait;

    // Scheduled scans have no signed-in actor. Never attribute a NAS edit to a project member.
    public const SCANNER = '00000000-0000-0000-0000-000000000000';
    public const ANONYMOUS = '00000000-0000-0000-0000-000000000001';

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'uploaded' => __('Uploaded to WIP'),
            'trashed' => __('Moved to Trash'),
            'restored' => __('Restored to WIP'),
            'registered' => __('Registered'),
            'edited' => __('Metadata updated'),
            'relinked' => __('Working file relinked'),
            'submitted' => __('Submitted for review'),
            'download' => __('Download'),
            'link_created' => __('Public link created'),
            'link_revoked' => __('Public link revoked'),
            'public_download' => __('Public download'),
            'thumbnail' => __('Document thumbnail'),
            'preview' => __('Document preview'),
            'model' => __('IFC preview'),
            'copied' => __('Copied to WIP'),
            'linked' => __('Stage reference added'),
            'acknowledged' => __('Receipt acknowledged'),
            'mirror_failed' => __('File Station withdrawal not confirmed'),
        ] + ReviewHistory::labels();
    }

    /**
     * Whether to log this read. Later parts of a file count once a day per reader, the first part always.
     */
    public static function firstRead(string $actor, string $checksum, bool $start): bool
    {
        return Cache::add('read_' . hash('sha256', $actor . "\0" . $checksum), true, 'cde_index') || $start;
    }

    /**
     * A path is relative to the stage. Never log service credentials or physical storage paths.
     */
    public function log(
        string $project,
        string $stage,
        string $actor,
        string $action,
        string $path,
        ?string $documentId = null,
        ?string $revisionId = null,
        ?int $annotationId = null,
    ): EntityInterface {
        $table = $this->fetchTable('ActivityLogs');
        $event = $table->newEmptyEntity();
        $event->patch([
            'project_id' => $project, 'stage' => $stage, 'actor_id' => $actor, 'action' => $action,
            'path' => $path, 'document_id' => $documentId, 'revision_id' => $revisionId,
            'annotation_id' => $annotationId,
            'created' => DateTime::now(),
        ]);

        return $table->saveOrFail($event);
    }

    /**
     * Read the new authorization inside the workflow transaction. Queue only, never send from a POST.
     */
    public function revision(string $revisionId, string $actor, string $action, ?int $annotationId = null): void
    {
        $revision = $this->fetchTable('Revisions')->find()->contain(['Documents'])
            ->where(['Revisions.id' => $revisionId])->firstOrFail();
        $doc = $revision->document;
        $event = $this->log(
            $doc->project_id,
            $doc->stage,
            $actor,
            $action,
            Workflow::destination($doc),
            $doc->id,
            $revisionId,
            $annotationId,
        );
        $queue = $this->fetchTable('Notifications');
        foreach ((new Audience())->recipients($event, $revision) as $recipient) {
            $notification = $queue->newEmptyEntity();
            $notification->patch([
                'activity_id' => $event->id, 'user_id' => $recipient->id, 'available' => DateTime::now(),
            ]);
            $queue->saveOrFail($notification, ['atomic' => false]);
        }
    }
}
