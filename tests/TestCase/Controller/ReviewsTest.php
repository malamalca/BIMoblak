<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Command\NotifyCommand;
use App\Command\ScanCommand;
use App\Lib\Review\ReviewAnnotation;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\I18n\I18n;
use Cake\TestSuite\TestEmailTransport;
use Dom\HTMLDocument;

/** Reviews, annotations, discussions and notices. */
class ReviewsTest extends CdeTestCase
{
    /**
     * Check delivery with the test transport only, including retries, duplicate runs and revoked roles.
     */
    public function testReviewMailAndAudit(): void
    {
        $this->linkLegacy();
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Review.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $this->post('/revisions/submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum, 'reviewer_id' => USER_COMMON,
        ]);
        $this->assertNoMailSent();
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $queue = $this->fetchTable('Notifications');
        $this->assertSame(1, $queue->find()->count());
        $this->assertSame(USER_COMMON, $queue->find()->firstOrFail()->user_id);
        $base = Configure::read('App.fullBaseUrl');
        Configure::write('App.fullBaseUrl', 'https://portal.example.test');
        try {
            $worker = new NotifyCommand();
            $args = new Arguments([], [], []);
            $io = $this->createStub(ConsoleIo::class);
            $this->assertSame(0, $worker->execute($args, $io));
            $this->assertSame(0, $worker->execute($args, $io));
            $this->assertMailCount(1);
            $queue->updateAll([
                'status' => 'sending', 'attempts' => 5, 'available' => new DateTime('-1 hour'),
            ], ['user_id' => USER_COMMON]);
            $this->assertSame(0, $worker->execute($args, $io));
            $this->assertSame('failed', $queue->find()->firstOrFail()->status);
            $this->assertMailCount(1);
            $this->assertMailSentTo('user@arhim.si');
            $this->assertMailSentFrom('portal@example.test');
            $this->assertSame(['portal@example.test'], array_keys(TestEmailTransport::getMessages()[0]->getReturnPath()));
            $this->assertMailContainsText('https://portal.example.test/reviews/review/' . self::PROJECT);
            $this->assertMailContainsText($revision->id);
            $this->login(USER_COMMON);
            $this->get('/notifications/audit/' . self::PROJECT . '?stage=PZI&tab=audit');
            $this->assertResponseCode(403);
            $this->get('/notifications/index/' . self::PROJECT . '?stage=PZI&tab=notifications');
            $this->assertResponseContains('Review.pdf');
            $snapshot = '/files/snapshot/' . self::PROJECT . '/' . $revision->id;
            $this->get($snapshot);
            $this->assertResponseEquals('data');
            $this->configRequest(['headers' => ['X-CDE-Preview' => 'pdf']]);
            $this->get($snapshot);
            $this->assertResponseEquals('data');
            $actions = $this->fetchTable('ActivityLogs')->find()->orderByAsc('id')
                ->all()->extract('action')->toList();
            $this->assertSame(['registered', 'submitted', 'assigned', 'download', 'preview'], $actions);
            $this->post('/reviews/decide/' . self::PROJECT . '/' . $revision->id, [
                'decision' => 'returned', 'comment' => 'Missing grid',
            ]);
            $this->assertSame(2, $queue->find()->count());
            $this->login(USER_ADMIN);
            $this->get('/notifications/audit/' . self::PROJECT . '?stage=PZI&tab=audit');
            $this->assertResponseOk();
            $this->assertResponseContains('Review.pdf');
            $this->assertResponseContains('Regular User');
            $this->get('/notifications/index/' . self::PROJECT . '?stage=PZI&tab=notifications');
            $this->assertResponseContains('Review.pdf');
            $this->fetchTable('Users')->updateAll(['active' => false], ['id' => USER_ADMIN]);
            $this->assertSame(0, $worker->execute($args, $io));
            $this->assertMailCount(1);
            $this->assertSame(1, $queue->find()->where(['status' => 'skipped'])->count());
        } finally {
            Configure::write('App.fullBaseUrl', $base);
        }
    }

    /**
     * Exercise the actual FormHelper signatures across successive saves and the final decision.
     * IntegrationTestTrait's automatic test tokens hide mismatches in the rendered form.
     */
    public function testSignedAnnotationForms(): void
    {
        $this->link();
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'review',
        ]);
        $table = $this->fetchTable('Revisions');
        $revision = $table->find()->firstOrFail();
        $review = '/reviews/review/' . self::PROJECT . '/' . $revision->id;
        $this->_securityToken = false;
        foreach (['', '', 'edit', 'move', 'remove', '', 'decide'] as $version => $operation) {
            $action = $operation === 'decide' ? 'decide' : 'mark';
            $this->get($review);
            $this->assertResponseOk();
            $html = (string)$this->_response->getBody();
            $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
            $form = $page->querySelector('[data-review-form="' . $action . '"]');
            $this->assertCount(4, $page->querySelectorAll('.review-tabs [role=tab]'));
            $count = [0, 1, 2, 2, 2, 1, 2][$version];
            $this->assertCount($count, $page->querySelectorAll('#review-notes [data-anchor]'));
            $this->assertCount($count, $page->querySelectorAll('[data-note-actions]'));
            if ($version >= 5) {
                $this->assertNull($page->querySelector('[data-number="1"], [data-jump="1"]'));
                $this->assertStringContainsString('Review 2', $page->querySelector('#review-history')->textContent);
                $this->assertNotNull($page->querySelector('[data-number="2"]'));
            }
            if ($version === 6) {
                $this->assertNotNull($page->querySelector('[data-number="3"]'));
            }
            $this->assertNotNull($page->querySelector('#review-decision [data-review-form="decide"]'));
            $this->assertNotNull($page->querySelector('#review-details [data-review-form="assign"]'));
            $this->assertNotNull($form);
            $values = [];
            foreach ($form->querySelectorAll('input[type=hidden]') as $field) {
                $name = $field->getAttribute('name');
                if (!in_array($name, ['_method', '_csrfToken'], true)) {
                    $values[$name] = $field->getAttribute('value');
                }
            }
            parse_str(http_build_query($values), $fields);
            $this->assertSame((string)$version, $fields['review_version']);
            $this->assertArrayHasKey('_Token', $fields);
            $fields['comment'] = 'Review ' . $version;
            if ($action === 'mark') {
                $fields['annotation_action'] = $operation;
                $fields['annotation_id'] = $operation === '' ? '' :
                    $page->querySelector('[data-number="1"]')->getAttribute('data-id');
                $fields['annotation'] = in_array($operation, ['edit', 'remove'], true) ? '' :
                    json_encode(['page' => $version + 1, 'x' => 0.3, 'y' => 0.5]);
                $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
            } else {
                $fields['decision'] = 'returned';
            }
            $this->post($form->getAttribute('action'), $fields);
            $this->assertResponseCode($action === 'mark' ? 204 : 302);
        }
        $this->assertSame('returned', $table->get($revision->id)->review_result);
        $this->get($review);
        $this->assertResponseNotContains('data-note-actions');
    }

    public function testAnnotationChangesAndExport(): void
    {
        $this->link();
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $decide = '/reviews/decide/' . $key;
        $export = '/reviews/bcf/' . $key;
        $review = '/reviews/review/' . $key;
        $ajax = ['headers' => ['X-Requested-With' => 'XMLHttpRequest']];
        ob_start();
        imagepng(imagecreatetruecolor(5, 5));
        $png = ob_get_clean();
        $this->post($decide, [
            'decision' => 'comment', 'comment' => 'Original', 'review_version' => '0',
            'annotation' => json_encode(['page' => 1, 'x' => 0, 'y' => 1, 'snapshot' => base64_encode($png)]),
        ]);
        $files = $this->bcfFiles($export);
        $path = array_find(array_keys($files), fn($path) => str_ends_with($path, '/markup.bcf'));
        $events = $this->fetchTable('ReviewEvents');
        $id = $events->find()->where(['action' => 'comment'])->firstOrFail()->id;
        $edit = [
            'decision' => 'comment', 'comment' => 'Edited', 'annotation_id' => (string)$id,
            'annotation_action' => 'edit', 'annotation' => '', 'review_version' => '1',
        ];
        $events->updateAll(['actor_id' => USER_COMMON], ['id' => $id]);
        $this->get($review);
        $this->assertResponseContains('data-review-form="mark"');
        $this->assertResponseNotContains('data-note-actions');
        $this->post($decide, $edit);
        $this->assertResponseCode(403);
        $events->updateAll(['actor_id' => USER_ADMIN], ['id' => $id]);
        $this->configRequest($ajax);
        $this->post($decide, $edit);
        $this->assertResponseCode(204);
        $files = $this->bcfFiles($export);
        $this->assertSame('Edited', (string)simplexml_load_string($files[$path])->Comment->Comment);
        $this->assertSame($png, $files[dirname($path) . '/snapshot.png']);
        $this->configRequest($ajax);
        $this->post($decide, $edit);
        $this->assertResponseCode(422);
        $this->configRequest($ajax);
        $this->post($decide, [
            'annotation_action' => 'move', 'review_version' => '2',
            'annotation' => '{"page":4,"x":0.2,"y":0.3}',
        ] + $edit);
        $this->assertResponseCode(204);
        $files = $this->bcfFiles($export);
        $this->assertStringContainsString('Page 4', $files[$path]);
        $this->assertArrayNotHasKey(dirname($path) . '/snapshot.png', $files);
        $this->configRequest($ajax);
        $this->post($decide, ['annotation_action' => 'remove', 'review_version' => '3'] + $edit);
        $this->assertResponseCode(204);
        $this->get($export);
        $this->assertResponseCode(404);
        $this->get($review);
        $this->assertResponseContains('Original');
        $this->assertResponseContains('Edited');
        $this->assertResponseNotContains('data-anchor=');
        $this->configRequest($ajax);
        $this->post($decide, ['review_version' => '4'] + $edit);
        $this->assertResponseCode(422);
        $this->assertSame(4, $this->fetchTable('Revisions')->get($revision->id)->review_version);
    }

    public function testMarkdownReview(): void
    {
        $this->link();
        $source = "# Načrt\n\nPrvi **odstavek**.\n\nDrugi <del> & konec.";
        $path = 'ARC/Opis.MD';
        $size = strlen($source);
        $this->tree[self::ROOT . '/ARC']['Opis.MD'] = $size;
        $this->contents[self::ROOT . '/' . $path] = $source;
        $this->get('/previews/preview/' . self::PROJECT . '/PZI?path=ARC%2FOpis.MD');
        $this->assertResponseOk();
        $this->assertResponseContains('data-markdown=');
        $this->assertResponseContains('markdown/viewer.js');
        $this->assertResponseNotContains('data-comment-selection');
        $this->assertResponseNotContains(__('Preview is not available for this file type.'));
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => $path, 'size' => (string)$size, 'mtime' => '500', 'purpose' => 'review',
            'reviewer_id' => USER_COMMON,
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $this->contents[self::ROOT . '/' . $path] = 'Changed';
        $this->get('/previews/preview-revision/' . $key);
        $this->assertResponseContains('data-markdown=');
        $this->assertResponseContains('/snapshot/' . $key);
        $this->assertResponseNotContains('data-comment-selection');
        $review = '/reviews/review/' . $key;
        $decide = '/reviews/decide/' . $key;
        $quote = "odstavek.\nDrugi <del> & konec.";
        $anchor = ['start' => 11, 'quote' => $quote];
        $note = ['decision' => 'comment', 'comment' => 'Preverite opis.'];
        $this->post($decide, $note + ['annotation' => json_encode($anchor)]);
        $this->assertResponseCode(403);
        $this->login(USER_COMMON);
        $this->get($review);
        $this->assertReviewLayout('markdown');
        $this->assertResponseContains('data-comment-selection');
        $this->configRequest(['headers' => ['X-CDE-Preview' => 'markdown']]);
        $this->get('/files/snapshot/' . $key);
        $this->assertResponseEquals($source);
        $ajax = ['headers' => ['X-Requested-With' => 'XMLHttpRequest']];
        $invalidAnchors = [
            ['page' => 1, 'x' => 0, 'y' => 0], ['start' => -1], ['start' => '0'], ['quote' => '  '],
            ['quote' => str_repeat('😀', 2001)], ['snapshot' => 'bad'],
        ];
        foreach ($invalidAnchors as $invalid) {
            $this->configRequest($ajax);
            $this->post($decide, $note + ['annotation' => json_encode($invalid + $anchor)]);
            $this->assertResponseCode(422);
        }
        $this->configRequest($ajax);
        $this->post($decide, $note + ['annotation' => json_encode($anchor)]);
        $this->assertResponseCode(204);
        $this->get($review);
        $this->assertResponseContains('Drugi &lt;del&gt; &amp; konec.');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $card = $page->querySelector('[data-anchor]');
        $this->assertSame($anchor, json_decode($card->getAttribute('data-anchor'), true));
        $this->assertSame($quote, $card->querySelector('.note-quote')->textContent);
        $files = $this->bcfFiles('/reviews/bcf/' . $key);
        $topics = array_filter(array_keys($files), fn($path) => str_ends_with($path, '/markup.bcf'));
        $topic = simplexml_load_string($files[reset($topics)]);
        $this->assertStringContainsString($quote, (string)$topic->Topic->Description);
        $this->assertSame($anchor, ReviewAnnotation::parse('x.markdown', json_encode($anchor))->anchor);
        $this->configRequest($ajax);
        $this->post($decide, $note + [
            'annotation_id' => $card->getAttribute('data-id'), 'annotation_action' => 'move',
            'review_version' => '1', 'annotation' => json_encode(['start' => 0, 'quote' => 'Načrt']),
        ]);
        $this->assertResponseCode(204);
        $this->get($review);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(1, $page->querySelectorAll('[data-anchor]'));
        $this->assertSame('Načrt', $page->querySelector('[data-anchor] .note-quote')->textContent);
        $this->assertSame('1', $page->querySelector('[data-anchor]')->getAttribute('data-number'));
    }

    public function testReviewAnnotations(): void
    {
        $this->link();
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'review',
            'reviewer_id' => USER_COMMON,
        ]);
        $table = $this->fetchTable('Revisions');
        $revision = $table->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $decide = '/reviews/decide/' . $key;
        $review = '/reviews/review/' . $key;
        $export = '/reviews/bcf/' . $key;
        $this->get($export);
        $this->assertResponseCode(404);
        $note = ['decision' => 'comment', 'comment' => 'Check <roof> & façade'];
        $point = ['page' => 3, 'x' => 0.25, 'y' => 1];
        $this->post($decide, $note + ['annotation' => json_encode($point)]);
        $this->assertResponseCode(403);
        $this->login(USER_COMMON);
        $this->get($review);
        $this->assertResponseContains('data-review-form="mark"');
        $invalid = [
            '{', [], '{"page":0,"x":1,"y":0}', '{"page":1,"x":"0","y":0}', '{"page":1,"x":2,"y":0}',
            '{"page":1,"x":1,"y":0,"snapshot":"bad"}', '{"point":[1,2,3],"eye":[4,5,6],"fov":42}',
        ];
        foreach ($invalid as $bad) {
            $this->post($decide, $note + ['annotation' => $bad]);
            $this->assertRedirect($review);
        }
        $this->assertSame(0, $table->get($revision->id)->review_version);
        ob_start();
        imagepng(imagecreatetruecolor(5, 5));
        $png = ob_get_clean();
        $first = $note + ['annotation' => json_encode($point + ['snapshot' => base64_encode($png)])];
        $ajax = ['headers' => ['X-Requested-With' => 'XMLHttpRequest']];
        $this->configRequest($ajax);
        $this->post($decide, $first);
        $this->assertResponseCode(204);
        $this->get($review);
        $this->assertResponseContains('data-anchor=');
        $this->assertResponseContains('Check &lt;roof&gt; &amp; façade');
        $this->configRequest($ajax);
        $this->post($decide, $first); // stale
        $this->assertResponseCode(422);
        $this->assertSame(1, $table->get($revision->id)->review_version);
        $this->post($decide, [
            'decision' => 'comment', 'review_version' => '1', 'comment' => 'Door',
            'annotation' => '{"page":1,"x":0.1,"y":0.4}',
        ]);
        $this->assertSame(2, $table->get($revision->id)->review_version);
        $this->assertNull($table->get($revision->id)->review_result);
        $this->get($review);
        $html = (string)$this->_response->getBody();
        $this->assertStringNotContainsString(base64_encode($png), $html);
        $pins = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('[data-anchor]');
        $this->assertCount(2, $pins);
        $this->assertSame('2', $pins[0]->getAttribute('data-number'));
        $this->assertSame('1', $pins[1]->getAttribute('data-number'));
        $this->assertSame($point, json_decode($pins[1]->getAttribute('data-anchor'), true));
        $this->post($decide, ['decision' => 'shared', 'review_version' => '2']);
        $this->assertRedirect();
        $this->get($review);
        $this->assertResponseNotContains('id="tab-decision"');
        $this->assertResponseContains('id="tab-notes"');
        $this->login(USER_ADMIN);
        $this->get($review);
        $this->assertResponseContains('Check &lt;roof&gt; &amp; façade');
        $this->assertResponseNotContains('data-review-form="mark"');
        $this->assertResponseContains('id="tab-decision"'); // A manager can still authorize publication.
        $this->assertResponseContains('id="tab-notes"');
        $files = $this->bcfFiles($export);
        $this->assertCount(6, $files);
        $this->assertSame('2.1', (string)simplexml_load_string($files['bcf.version'])['VersionId']);
        $topics = array_filter(array_keys($files), fn($path) => str_ends_with($path, '/markup.bcf'));
        $topic = simplexml_load_string($files[reset($topics)]);
        $this->assertArrayHasKey($topic->Topic['Guid'] . '/', $files);
        $this->assertSame($note['comment'], (string)$topic->Comment->Comment);
        $this->assertStringContainsString('Page 3', (string)$topic->Topic->Description);
        $this->assertSame($png, $files[$topic->Topic['Guid'] . '/snapshot.png']);
        $this->assertSame(array_keys($files), array_keys($this->bcfFiles($export)));
        $this->fetchTable('ProjectsUsers')->updateAll([
            'cde_role' => 'contributor', 'cde_discipline' => 'STR',
        ], ['user_id' => USER_COMMON]);
        $this->login(USER_COMMON);
        $this->get($review);
        $this->assertResponseOk();
        $this->assertResponseContains('data-anchor');
        $this->assertResponseNotContains('data-bcf');
        $this->assertResponseNotContains('/discuss/');
        $this->get('/reviews/annotations/' . self::PROJECT . '?stage=PZI&tab=annotations');
        $this->assertResponseContains('Check &lt;roof&gt; &amp; façade');
        $this->post('/reviews/discuss/' . $key . '/1/resolve', ['review_version' => '3']);
        $this->assertResponseCode(403);
        $this->get($export);
        $this->assertResponseCode(403);
    }

    public function testProjectDiscussionsAndUnreadNotices(): void
    {
        $this->link();
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $submit = '/revisions/submit-working/' . self::PROJECT . '/PZI';
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $fields = ['size' => '4', 'mtime' => '500', 'purpose' => 'review'];
        $this->login(USER_COMMON);
        $this->post($submit, ['path' => 'ARC/Plan.pdf'] + $fields);
        $table = $this->fetchTable('Revisions');
        $revision = $table->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $this->login(USER_ADMIN);
        $this->post('/reviews/decide/' . $key, [
            'decision' => 'comment', 'comment' => 'Check the duct', 'annotation' => '{"page":2,"x":0.2,"y":0.5}',
        ]);
        $note = $this->fetchTable('ReviewEvents')->find()->where(['action' => 'comment'])->firstOrFail();
        $this->post($submit, ['path' => 'STR/Frame.ifc'] + $fields);
        $other = $table->find()->where(['id !=' => $revision->id])->firstOrFail();
        $this->post('/reviews/decide/' . self::PROJECT . '/' . $other->id, [
            'decision' => 'comment', 'comment' => 'Check the beam',
        ]);
        $this->get('/reviews/annotations/' . self::PROJECT . '?stage=PZI&tab=annotations');
        $this->assertResponseOk();
        $this->assertResponseContains('Check the duct');
        $this->assertResponseContains('Check the beam');
        $this->assertResponseContains(__('Annotations') . ' (2)');
        $this->login(USER_COMMON);
        $this->get('/reviews/annotations/' . self::PROJECT . '?stage=PZI&tab=annotations');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Check the beam');
        $this->assertResponseContains(__('Annotations') . ' (1)');
        $this->assertResponseContains('class="notice-count">1');
        $review = '/reviews/review/' . $key . '?note=' . $note->id;
        $this->assertResponseContains($review);
        $this->get('/notifications/index/' . self::PROJECT . '?stage=PZI&tab=notifications');
        $this->assertResponseContains($review);
        $this->assertResponseContains('data-notices="1"');
        $queue = $this->fetchTable('Notifications');
        $notice = $queue->find()->where(['user_id' => USER_COMMON])->firstOrFail();
        $this->post('/notifications/seen/' . self::PROJECT . '/PZI', ['activities' => (string)$notice->activity_id]);
        $this->assertRedirect();
        $this->assertNotNull($queue->get($notice->id)->seen_at);
        $this->assertNull($queue->get($notice->id)->acknowledged);
        $this->assertSame('pending', $queue->get($notice->id)->status);
        $this->get($index . 'documents&folder=ARC');
        $this->assertResponseNotContains('class="notice-count"');
        $this->assertResponseContains('class="note-count"');
        $this->get($review);
        $this->assertResponseContains('data-focus');
        $this->assertResponseNotContains('data-review-form="decide"');
        $action = '/reviews/discuss/' . $key . '/' . $note->id . '/';
        $this->assertResponseContains($action . 'reply');
        $this->post($action . 'reply', ['comment' => 'Moved <duct>', 'review_version' => '1']);
        $this->assertRedirect($review);
        $this->post($action . 'resolve', ['review_version' => '1']);
        $this->assertSame(2, $table->get($revision->id)->review_version);
        $this->post($action . 'resolve', ['review_version' => '2']);
        $this->assertRedirect($review);
        $this->get('/reviews/annotations/' . self::PROJECT . '?stage=PZI&tab=annotations');
        $this->assertResponseContains(__('Annotations') . ' (0)');
        $this->assertResponseNotContains('Check the duct');
        $this->get('/reviews/annotations/' . self::PROJECT . '?stage=PZI&tab=annotations&status=resolved&q=Moved');
        $this->assertResponseContains('Check the duct');
        $this->get($index . 'catalog');
        $this->assertResponseContains(__('Annotations') . ' (0)');
        $this->assertResponseNotContains('class="note-count"');
        $this->get($index . 'documents&folder=ARC');
        $this->assertResponseNotContains('class="note-count"');
        $this->login(USER_ADMIN);
        $this->get($review);
        $this->assertResponseContains('Moved &lt;duct&gt;');
        $this->assertResponseContains($action . 'reopen');
        $this->assertResponseContains('class="thread-state resolved"');
        $this->assertResponseContains('class="note-card resolved"');
        $this->assertResponseContains('class="thread-replies">');
        $this->get('/reviews/annotations/' . self::PROJECT . '?stage=PZI&tab=annotations&status=');
        $this->assertResponseContains('Check the duct');
        $this->assertResponseContains('Check the beam');
        $this->assertResponseContains(__('Annotations') . ' (1)');
        $this->post($action . 'reopen', ['review_version' => '3']);
        $this->assertRedirect($review);
        $this->get('/reviews/annotations/' . self::PROJECT . '?stage=PZI&tab=annotations&status=open');
        $this->assertResponseContains(__('Annotations') . ' (2)');
        $this->assertResponseContains('Check the duct');
        $this->post('/reviews/discuss/' . self::PROJECT . '/' . $other->id . '/' . $note->id . '/resolve', [
            'review_version' => '1',
        ]);
        $this->assertResponseCode(403);
        $this->assertSame(1, $table->get($other->id)->review_version);
        $this->post('/reviews/decide/' . $key, [
            'decision' => 'comment', 'comment' => 'Second issue', 'review_version' => '4',
            'annotation' => '{"page":2,"x":0.7,"y":0.4}',
        ]);
        foreach (['Second reply', 'Latest response'] as $i => $reply) {
            $this->post($action . 'reply', ['comment' => $reply, 'review_version' => (string)($i + 5)]);
            $this->assertRedirect($review);
        }
        $this->get($review);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $cards = $page->querySelectorAll('.note-list .note-card');
        $this->assertCount(3, $page->querySelectorAll('#note-filter [data-status]'));
        $this->assertCount(2, $page->querySelectorAll('.reply button[type=button][data-cancel-reply]'));
        $this->assertSame('open', $page->querySelector('#note-filter [aria-pressed=true]')->getAttribute('data-status'));
        $this->assertCount(2, $cards);
        $this->assertSame('Check the duct', $cards[0]->querySelector('.note-body')->textContent);
        $replies = $cards[0]->querySelector('.thread-replies');
        $this->assertFalse($replies->hasAttribute('open'));
        $this->assertSame('Latest response', $replies->querySelector('li p')->textContent);
        $this->assertCount(3, $replies->querySelectorAll('li'));
        $this->assertNull($cards[1]->querySelector('.thread-replies'));
        $this->assertSame('Second issue', $cards[1]->querySelector('.note-body')->textContent);
        $this->assertNotNull($cards[0]->querySelector('.note-heading .note-author time'));
        $translator = I18n::getTranslator(locale: 'sl_SI');
        $this->assertSame('Odprta', $translator->translate('Open', ['_context' => 'annotation']));
        $this->get($index . 'documents&folder=ARC');
        $this->assertResponseContains(__('Annotations') . ' (3)');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertSame('2', trim($page->querySelector('.revision-states .note-count')->textContent));
        $this->get($index . 'catalog');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertSame('2', trim($page->querySelector('a[href*="' . $revision->id . '"] .note-count')->textContent));
    }

    public function testModelAnnotations(): void
    {
        $this->link();
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Models/House.ifc', 'size' => '4', 'mtime' => '500', 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $anchor = [
            'eye' => [500010, 500020, 13], 'point' => [500010, 500020, 3], 'guid' => '2fXc3KfK15AuRj1NL1aGcM',
            'fov' => 42, 'aspect' => 1.25, 'axis' => 'Z', 'cut' => 4.5, 'flip' => false,
        ];
        $note = ['decision' => 'comment', 'comment' => 'Floor opening'];
        foreach (['guid' => 'wrong', 'point' => [1], 'eye' => $anchor['point'], 'axis' => 'A', 'fov' => 0] as $k => $v) {
            $this->post('/reviews/decide/' . $key, $note + ['annotation' => json_encode([$k => $v] + $anchor)]);
        }
        $this->assertSame(0, $this->fetchTable('Revisions')->get($revision->id)->review_version);
        $this->post('/reviews/decide/' . $key, $note + ['annotation' => json_encode($anchor)]);
        $files = $this->bcfFiles('/reviews/bcf/' . $key);
        $this->assertCount(4, $files);
        $folder = array_keys($files)[1];
        $view = simplexml_load_string($files[$folder . 'viewpoint.bcfv']);
        $markup = simplexml_load_string($files[$folder . 'markup.bcf']);
        $this->assertSame((string)$markup->Viewpoints['Guid'], (string)$view['Guid']);
        $this->assertSame($anchor['guid'], (string)$view->Components->Selection->Component['IfcGuid']);
        $this->assertSame(500010, (int)$view->PerspectiveCamera->CameraViewPoint->X);
        $this->assertSame(-1, (int)$view->PerspectiveCamera->CameraDirection->Z);
        $this->assertEqualsWithDelta(51.27, (float)$view->PerspectiveCamera->FieldOfView, 0.1);
        $this->assertSame(4.5, (float)$view->ClippingPlanes->ClippingPlane->Location->Z);
        $this->assertEquals($anchor, ReviewAnnotation::parse('x.IFCZIP', json_encode($anchor))->anchor);
        $this->assertSame(0.5, ReviewAnnotation::parse('x.png', '{"page":1,"x":0.5,"y":0}')->anchor['x']);
    }

    /**
     * A returned or rejected copy remains readable but cannot be approved or published.
     */
    public function testAssignedReviewAndReplacement(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $this->tree[$folder] = ['A101.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Entries')->find()->firstOrFail();
        $submit = '/revisions/submit/' . self::PROJECT . '/' . $entry->id;
        $data = ['purpose' => 'review', 'checksum' => $entry->checksum, 'reviewer_id' => USER_COMMON];
        $table = $this->fetchTable('Revisions');
        $this->post($submit, $data);
        $this->assertSame(0, $table->find()->count());
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->post($submit, $data);
        $first = $table->find()->firstOrFail();
        $this->assertSame(USER_COMMON, $first->reviewer_id);
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $read = '/reviews/review/' . self::PROJECT . '/';
        $decide = '/reviews/decide/' . self::PROJECT . '/';
        $release = '/revisions/release/' . self::PROJECT . '/';
        $this->get($index . 'reviews');
        $this->assertResponseNotContains('A101.pdf');
        $this->post($release . $first->id . '/shared');
        $this->assertResponseCode(403);
        $this->post($decide . $first->id, ['decision' => 'published']);
        $this->assertResponseCode(403);
        $this->login(USER_COMMON);
        $this->get($index . 'reviews');
        $this->assertResponseContains('A101.pdf');
        $this->get($read . $first->id);
        $this->assertResponseOk();
        $this->assertResponseContains('data-pdf="');
        $this->assertResponseContains('/snapshot/' . self::PROJECT . '/' . $first->id);
        $this->assertResponseContains('name="decision"');
        $this->assertResponseNotContains('name="reviewer_id"');
        $this->assertResponseNotContains(__('Approve for publication'));
        $this->post($decide . $first->id, ['decision' => 'published']);
        $this->assertResponseCode(403);
        $this->post($decide . $first->id, ['decision' => 'assigned', 'reviewer_id' => USER_ADMIN]);
        $this->assertResponseCode(403);
        $this->post($decide . $first->id, ['decision' => 'rejected', 'comment' => '  ']);
        $this->assertNull($table->get($first->id)->review_result);
        $this->post($decide . $first->id, ['decision' => 'comment', 'comment' => 'Check <roof>']);
        $this->assertSame(1, $table->get($first->id)->review_version);
        $this->get($read . $first->id);
        $this->assertResponseContains('Check &lt;roof&gt;');
        $this->post($decide . $first->id, ['decision' => 'shared', 'review_version' => '0']);
        $this->assertNull($table->get($first->id)->shared_at);
        $this->post($decide . $first->id, [
            'decision' => 'returned', 'comment' => 'Missing dimensions', 'review_version' => '1',
        ]);
        $this->assertSame('returned', $table->get($first->id)->review_result);
        $this->get($index . 'reviews');
        $this->assertResponseNotContains('A101.pdf');
        $this->post($release . $first->id . '/shared', ['review_version' => '2']);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->get($read . $first->id);
        $this->assertResponseContains('Missing dimensions');
        $this->assertResponseNotContains('name="decision"');
        $this->post($release . $first->id . '/published');
        $this->assertNull($table->get($first->id)->published_at);
        $this->contents[$folder . '/A101.pdf'] = 'edit';
        $this->post('/projects/scan/' . self::PROJECT . '?stage=PZI');
        $this->assertTrue($this->fetchTable('Spaces')->get(self::PROJECT)->scan_requested);
        $args = new Arguments([self::PROJECT], [], ['project']);
        $this->assertSame(0, (new ScanCommand())->execute($args, $this->createStub(ConsoleIo::class)));
        $this->assertFalse($this->fetchTable('Spaces')->get(self::PROJECT)->scan_requested);
        $this->post($submit, ['checksum' => hash('sha256', 'edit')] + $data);
        $second = $table->find()->where(['number' => 2])->firstOrFail();
        $this->assertSame($first->document_id, $second->document_id);
        $this->assertSame('data', $this->contents['/Projects/Building/' . $first->storage_path]);
        $this->get($read . $first->id);
        $this->assertResponseContains('role="alert"');
        $this->get($read . $second->id);
        $this->assertResponseContains('name="reviewer_id"');
        $this->post($decide . $second->id, ['decision' => 'assigned', 'reviewer_id' => USER_ADMIN]);
        $this->login(USER_COMMON);
        $this->get($read . $second->id);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->post($decide . $second->id, [
            'decision' => 'rejected', 'comment' => 'Wrong building', 'review_version' => '1',
        ]);
        $this->assertSame('rejected', $table->get($second->id)->review_result);
        $this->get($index . 'catalog&state=rejected');
        $this->assertResponseContains('R02');
        $this->get($index . 'archive');
        $this->assertResponseContains('R01');
        $this->assertResponseNotContains('R02');
        $this->get($index . 'activity&q=A101');
        $this->assertResponseContains('R01');
        $this->assertResponseContains('R02');
        $this->get($index . 'activity&state=archive');
        $this->assertResponseContains('R01');
        $this->assertResponseNotContains('R02');
        $this->get($index . 'archive&discipline=STR');
        $this->assertResponseNotContains('A101.pdf');
    }

    public function testReviewPanelStaysBesideFilesWithoutPreview(): void
    {
        $this->link();
        Configure::write('Cde.extensions', ['pdf', 'dwg']);
        $this->tree[self::ROOT . '/ARC']['Detail.dwg'] = 4;
        $path = ['path' => 'ARC/Detail.dwg'];
        $this->get('/previews/preview/' . self::PROJECT . '/PZI?path=ARC%2FDetail.dwg');
        $this->assertResponseOk();
        $this->assertResponseContains('class="no-preview"');
        $this->post('/projects/export-folder/' . self::PROJECT . '/PZI', ['path' => 'ARC', 'enabled' => '1']);
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Entries')->find()->where($path)->firstOrFail();
        $this->post('/revisions/submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum,
        ]);
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->get('/reviews/review/' . self::PROJECT . '/' . $revision->id);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('.review-grid > .review-preview + .review-panel'));
        $this->assertNotNull($page->querySelector('.review-preview > .no-preview a[href*="/snapshot/"]'));
        $this->assertCount(1, $page->querySelectorAll('.review-preview a[href*="/snapshot/"]'));
    }
}
