<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\I18n\DateTime;

/** Discussions, exports and rendered pages over MCP. */
class McpReviewToolsTest extends CdeTestCase
{
    private const WRITE = ['dry_run' => false];

    private function submit(string $contents = 'data', array $extra = []): array
    {
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = $contents;
        $this->tree[self::ROOT . '/ARC']['Plan.pdf'] = strlen($contents);
        $result = $this->cdeCall('submit_cde_file', self::WRITE + $extra + [
            'stage' => 'PZI', 'path' => 'ARC/Plan.pdf', 'size' => strlen($contents), 'mtime' => 500,
            'purpose' => 'review',
        ])['result'];

        return ['revision_id' => $result['revision_id']];
    }

    private function member(string $role, ?string $discipline = null): void
    {
        $this->cdeCall('set_cde_member', self::WRITE + [
            'user_id' => USER_COMMON, 'role' => $role, 'stages' => ['PZI'],
        ] + ($discipline ? compact('discipline') : []));
    }

    public function testAnnotateDiscussAndExport(): void
    {
        $this->link();
        $rev = $this->submit();
        $add = $rev + [
            'operation' => 'add', 'review_version' => 0, 'comment' => 'Check height',
            'anchor' => ['page' => 1, 'x' => 0.25, 'y' => 0.5],
        ];
        $this->assertTrue($this->cdeCall('annotate_cde_revision', $add)['dry_run']);
        $this->assertSame(0, $this->cdeCall('list_cde_annotations')['total']);
        $this->denied('annotate_cde_revision', self::WRITE + ['anchor' => ['page' => 1, 'x' => 2, 'y' => 0]] + $add);
        $this->denied('annotate_cde_revision', self::WRITE + ['anchor' => [1, 2]] + $add);
        $this->denied('annotate_cde_revision', self::WRITE + ['annotation_id' => 1] + $add);
        $this->denied('annotate_cde_revision', array_diff_key($add, ['anchor' => true]));
        $this->denied('annotate_cde_revision', $add, USER_ADMIN, 'read');
        $this->assertSame(1, $this->cdeCall('annotate_cde_revision', self::WRITE + $add)['result']['review_version']);
        $this->denied('annotate_cde_revision', self::WRITE + $add);
        $note = $this->cdeCall('list_cde_annotations', ['q' => 'height'])['items'][0];
        $this->assertSame(['page' => 1, 'x' => 0.25, 'y' => 0.5], $note['anchor']);
        $this->assertSame('Admin User', $note['author']);
        $this->assertTrue($note['own']);
        $this->assertSame(1, $note['pin_number']);
        $this->assertSame(1, $note['review_version']);
        $id = ['annotation_id' => $note['annotation_id']];

        // A move without a comment keeps the text.
        $this->cdeCall('annotate_cde_revision', self::WRITE + $rev + $id + [
            'operation' => 'move', 'review_version' => 1, 'anchor' => ['page' => 2, 'x' => 0, 'y' => 1],
        ]);
        $edit = $rev + $id + ['operation' => 'edit', 'review_version' => 2];
        $this->denied('annotate_cde_revision', self::WRITE + $edit);
        $this->assertSame('Check height', $this->cdeCall('list_cde_annotations')['items'][0]['comment']);
        $this->cdeCall('annotate_cde_revision', self::WRITE + $edit + ['comment' => 'Check width']);

        $reply = $rev + $id + ['operation' => 'reply', 'review_version' => 3];
        $this->denied('discuss_cde_annotation', self::WRITE + $reply);
        $this->cdeCall('discuss_cde_annotation', self::WRITE + $reply + ['comment' => 'See section']);
        $resolve = $rev + $id + ['operation' => 'resolve', 'review_version' => 4];
        $this->denied('discuss_cde_annotation', ['operation' => 'reopen'] + $resolve);
        $this->cdeCall('discuss_cde_annotation', self::WRITE + $resolve);
        $this->assertSame(0, $this->cdeCall('list_cde_annotations')['total']);
        $filter = $rev + ['status' => 'resolved', 'stage' => 'PZI'];
        $note = $this->cdeCall('list_cde_annotations', $filter)['items'][0];
        $this->assertSame('Check width', $note['comment']);
        $this->assertSame(2, $note['anchor']['page']);
        $this->assertSame('See section', $note['replies'][0]['comment']);
        $this->assertSame(0, $this->cdeCall('list_cde_annotations', ['stage' => 'DGD', 'status' => 'all'])['total']);

        // The archive is stable, so it can be read in parts.
        $bytes = '';
        $part = ['next_offset' => 0];
        while ($part['next_offset'] !== null) {
            if ($part['next_offset'] === 400) {
                // ZIP timestamps have a resolution of two seconds.
                sleep(2);
            }
            $part = $this->cdeCall('export_cde_bcf', $rev + [
                'offset' => $part['next_offset'], 'length' => 400,
            ] + array_intersect_key($part, ['checksum' => true]));
            $bytes .= base64_decode($part['data']);
        }
        $this->assertGreaterThan(400, strlen($bytes));
        $this->assertSame($part['checksum'], hash('sha256', $bytes));
        $this->assertSame('Plan-R01.bcfzip', $part['filename']);
        $this->denied('export_cde_bcf', $rev + ['checksum' => str_repeat('0', 64)]);

        $this->cdeCall('discuss_cde_annotation', self::WRITE + $rev + $id + [
            'operation' => 'reopen', 'review_version' => 5,
        ]);
        $this->cdeCall('annotate_cde_revision', self::WRITE + $rev + $id + [
            'operation' => 'remove', 'review_version' => 6,
        ]);
        $this->assertSame(0, $this->cdeCall('list_cde_annotations', ['status' => 'all'])['total']);
        $this->denied('export_cde_bcf', $rev);
    }

    public function testDiscussionFollowsRevisionAccess(): void
    {
        $this->link();
        $rev = $this->submit();
        $this->cdeCall('annotate_cde_revision', self::WRITE + $rev + [
            'operation' => 'add', 'review_version' => 0, 'comment' => 'Private',
            'anchor' => ['page' => 1, 'x' => 0, 'y' => 0],
        ]);
        $note = $this->cdeCall('list_cde_annotations')['items'][0];
        $reply = self::WRITE + $rev + [
            'annotation_id' => $note['annotation_id'], 'operation' => 'reply', 'review_version' => 1, 'comment' => 'Hi',
        ];
        $this->member('reviewer');
        $this->assertSame(0, $this->cdeCall('list_cde_annotations', [], USER_COMMON)['total']);
        $this->denied('list_cde_annotations', $rev, USER_COMMON);
        $this->denied('discuss_cde_annotation', $reply, USER_COMMON);
        $this->denied('export_cde_bcf', $rev, USER_COMMON);
        $this->denied('view_cde_revision', $rev, USER_COMMON);

        // A contributor of the discipline may reply, but cannot change another member's annotation.
        $this->member('contributor', 'ARC');
        $this->cdeCall('discuss_cde_annotation', $reply, USER_COMMON);
        $edit = self::WRITE + $rev + [
            'annotation_id' => $note['annotation_id'], 'operation' => 'edit', 'review_version' => 2, 'comment' => 'X',
        ];
        $this->denied('annotate_cde_revision', $edit, USER_COMMON);

        // Release-only readers see the discussion without joining it.
        $this->cdeCall('share_cde_revision', self::WRITE + $rev + ['review_version' => 2]);
        $this->member('contributor', 'STR');
        $this->assertSame(1, $this->cdeCall('list_cde_annotations', [], USER_COMMON)['total']);
        $this->denied('discuss_cde_annotation', ['review_version' => 3] + $reply, USER_COMMON);
        $this->denied('export_cde_bcf', $rev, USER_COMMON);
        $this->member('viewer');
        $this->assertSame(0, $this->cdeCall('list_cde_annotations', [], USER_COMMON)['total']);
    }

    public function testCarryAnnotationsToNextRevision(): void
    {
        $this->link();
        $first = $this->submit();
        foreach (['Pin', 'Verified', 'Obsolete'] as $version => $comment) {
            $this->cdeCall('annotate_cde_revision', self::WRITE + $first + [
                'operation' => 'add', 'review_version' => $version, 'comment' => $comment,
                'anchor' => ['page' => 1, 'x' => 0.1, 'y' => 0.1],
            ]);
        }
        $second = $this->submit('edit');
        $details = $this->cdeCall('get_cde_revision', $second);
        $this->assertSame(['Pin', 'Verified', 'Obsolete'], array_column($details['pending_annotations'], 'comment'));
        [$pin, $verified, $obsolete] = array_column($details['pending_annotations'], 'annotation_id');
        $carry = $second + ['review_version' => 0, 'check' => $details['pending_check']];
        $this->denied('carry_cde_annotations', self::WRITE + ['check' => 'stale', 'operation' => 'carry'] + $carry);
        $this->denied('carry_cde_annotations', self::WRITE + ['operation' => 'verify'] + $carry);
        $this->assertTrue($this->cdeCall('carry_cde_annotations', ['operation' => 'carry'] + $carry)['dry_run']);
        $this->cdeCall('carry_cde_annotations', self::WRITE + $carry + [
            'operation' => 'verify', 'annotation_id' => $verified,
        ]);
        $this->denied('carry_cde_annotations', self::WRITE + $carry + [
            'operation' => 'dismiss', 'annotation_id' => $obsolete,
        ]);
        $steps = [
            ['operation' => 'dismiss', 'annotation_id' => $obsolete, 'comment' => 'Out of scope'],
            ['operation' => 'carry', 'annotation_id' => $pin],
        ];
        foreach ($steps as $step) {
            $details = $this->cdeCall('get_cde_revision', $second);
            $this->cdeCall('carry_cde_annotations', self::WRITE + $second + $step + [
                'review_version' => $details['review_version'], 'check' => $details['pending_check'],
            ]);
        }
        $details = $this->cdeCall('get_cde_revision', $second);
        $this->assertSame([], $details['pending_annotations']);
        $open = $this->cdeCall('list_cde_annotations');
        $this->assertSame(1, $open['total']);
        $this->assertTrue($open['items'][0]['needs_location']);
        $this->cdeCall('carry_cde_annotations', self::WRITE + $second + [
            'operation' => 'locate', 'annotation_id' => $open['items'][0]['annotation_id'],
            'review_version' => $details['review_version'], 'anchor' => ['page' => 3, 'x' => 0.5, 'y' => 0.5],
        ]);
        $located = $this->cdeCall('list_cde_annotations')['items'][0];
        $this->assertFalse($located['needs_location']);
        $this->assertSame(3, $located['anchor']['page']);
        $this->assertSame('Pin', $located['comment']);
    }

    public function testViewRenderedPages(): void
    {
        $this->link();
        $pdf = file_get_contents(dirname(__DIR__, 2) . '/plan.pdf');
        $rev = $this->submit($pdf);
        $page = $this->cdeCall('view_cde_revision', $rev + ['edge' => 600]);
        $this->assertArrayNotHasKey('image', $page);
        $this->assertSame(600, max(array_slice(getimagesizefromstring(base64_decode((string)$this->image)), 0, 2)));
        $file = ['stage' => 'PZI', 'path' => 'ARC/Plan.pdf'];
        $this->cdeCall('view_cde_file', $file);
        $this->assertSame(1568, max(array_slice(getimagesizefromstring(base64_decode((string)$this->image)), 0, 2)));
        $this->assertTrue($this->fetchTable('ActivityLogs')->exists([
            'action' => 'preview', 'revision_id' => $rev['revision_id'],
        ]));
        $this->denied('view_cde_revision', $rev + ['page' => 99]);
        $this->denied('view_cde_revision', $rev + ['edge' => 5000]);
        $this->denied('view_cde_file', ['path' => '../Plan.pdf'] + $file);
        $this->denied('view_cde_file', ['path' => 'STR/Frame.ifc'] + $file);

        $image = imagecreatetruecolor(800, 400);
        ob_start();
        imagepng($image);
        $png = (string)ob_get_clean();
        $this->contents[self::ROOT . '/ARC/Site.png'] = $png;
        $this->tree[self::ROOT . '/ARC']['Site.png'] = strlen($png);
        $this->cdeCall('view_cde_file', ['path' => 'ARC/Site.png', 'edge' => 400] + $file);
        $this->assertSame([400, 200], array_slice(getimagesizefromstring(base64_decode((string)$this->image)), 0, 2));
        $this->denied('view_cde_file', ['path' => 'ARC/Site.png', 'page' => 2] + $file);
    }

    public function testPublicLinkAndSeenNotifications(): void
    {
        $this->link();
        $this->member('contributor', 'ARC');
        $rev = $this->submit();
        $create = $rev + ['operation' => 'create'];
        $this->denied('set_cde_public_link', $create);
        $this->cdeCall('share_cde_revision', self::WRITE + $rev + ['review_version' => 0]);
        $this->denied('set_cde_public_link', self::WRITE + $create, USER_COMMON);
        $this->denied('set_cde_public_link', ['operation' => 'revoke'] + $create);
        $preview = $this->cdeCall('set_cde_public_link', $create);
        $this->assertArrayNotHasKey('public_link', $preview['result']['preview']);
        $doc = ['document_id' => $preview['result']['preview']['document_id']];
        $this->assertNull($this->cdeCall('get_cde_document', $doc)['public_link']);
        $url = $this->cdeCall('set_cde_public_link', self::WRITE + $create)['result']['public_link'];
        $this->assertSame($url, $this->cdeCall('get_cde_document', $doc)['public_link']);
        $this->assertArrayNotHasKey('public_link', $this->cdeCall('get_cde_document', $doc, USER_COMMON));
        $this->get(parse_url($url, PHP_URL_PATH));
        $this->assertResponseOk();
        $this->assertResponseEquals('data');
        $revoked = $this->cdeCall('set_cde_public_link', self::WRITE + ['operation' => 'revoke'] + $create);
        $this->assertNull($revoked['result']['public_link']);
        $this->get(parse_url($url, PHP_URL_PATH));
        $this->assertResponseCode(404);

        $stage = ['stage' => 'PZI'];
        $event = $this->cdeCall('list_cde_activity', $stage, USER_COMMON)['items'][0];
        $this->assertSame('shared', $event['action']);
        $this->assertTrue($event['new']);
        $seen = $stage + ['activity_ids' => [$event['id']]];
        $this->denied('mark_cde_activity_seen', self::WRITE + ['activity_ids' => ['1']] + $stage, USER_COMMON);
        $this->denied('mark_cde_activity_seen', self::WRITE + ['activity_ids' => []] + $stage, USER_COMMON);
        $this->assertSame(1, $this->cdeCall('mark_cde_activity_seen', $seen, USER_COMMON)['result']['marked']);
        $this->assertTrue($this->cdeCall('list_cde_activity', $stage, USER_COMMON)['items'][0]['new']);
        $this->assertSame(0, $this->cdeCall('mark_cde_activity_seen', self::WRITE + $seen)['result']['marked']);
        $this->cdeCall('mark_cde_activity_seen', self::WRITE + $seen, USER_COMMON);
        $this->assertFalse($this->cdeCall('list_cde_activity', $stage, USER_COMMON)['items'][0]['new']);
        $audit = $this->cdeCall('list_cde_activity', $stage + ['audit' => true])['items'][0];
        $this->assertArrayNotHasKey('new', $audit);
    }

    public function testImageContentReachesTheClient(): void
    {
        $this->link();
        $rev = $this->submit(file_get_contents(dirname(__DIR__, 2) . '/plan.pdf'));
        $token = 'bim_' . bin2hex(random_bytes(32));
        $tokens = $this->fetchTable('McpTokens');
        $row = $tokens->newEmptyEntity();
        foreach (['user_id' => USER_ADMIN, 'digest' => hash('sha256', $token), 'scope' => 'read'] as $key => $value) {
            $row->set($key, $value);
        }
        $row->set('name', 'Test');
        $row->set('expires', new DateTime('+1 day'));
        $tokens->saveOrFail($row);
        $this->configRequest(['headers' => [
            'Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token,
        ]]);
        $this->post('/mcp', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'view_cde_revision', 'arguments' => $rev + ['project_id' => self::PROJECT, 'edge' => 300],
        ]]));
        $tokens->deleteAll(['user_id' => USER_ADMIN]);
        $this->assertResponseOk();
        $result = json_decode((string)$this->_response->getBody(), true)['result'];
        $this->assertFalse($result['isError']);
        $this->assertSame(['text', 'image'], array_column($result['content'], 'type'));
        $this->assertSame('image/png', $result['content'][1]['mimeType']);
    }
}
