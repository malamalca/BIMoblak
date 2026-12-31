<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Dom\HTMLDocument;

class ReviewCarryTest extends CdeTestCase
{
    private function submitPlan(string $contents, ?string $reviewer = null): string
    {
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = $contents;
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'review',
            'reviewer_id' => $reviewer ?? '',
        ]);
        $this->assertResponseCode(302);

        return $this->fetchTable('Revisions')->find()->orderByDesc('number')->firstOrFail()->id;
    }

    private function addComment(string $revision, int $version, string $text, bool $pin = false): int
    {
        $this->post('/reviews/decide/' . self::PROJECT . '/' . $revision, [
            'decision' => 'comment', 'comment' => $text, 'review_version' => (string)$version,
        ] + ($pin ? ['annotation' => '{"page":1,"x":0.1,"y":0.4}'] : []));

        return $this->fetchTable('ReviewEvents')->find()->where(['comment' => $text])->firstOrFail()->id;
    }

    /**
     * Submit the actual signed form, including its original version and candidate list.
     */
    private function carryForm(string $revision, int $source): array
    {
        $this->get('/reviews/review/' . self::PROJECT . '/' . $revision);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $form = $page->querySelector('[data-review-form="carry-' . $source . '"]');
        $this->assertNotNull($form);
        $values = [];
        foreach ($form->querySelectorAll('input') as $field) {
            $name = $field->getAttribute('name');
            if (!in_array($name, ['_method', '_csrfToken'], true)) {
                $values[$name] = $field->getAttribute('value') ?? '';
            }
        }
        parse_str(http_build_query($values), $fields);
        if ($form->querySelector('textarea')) {
            $fields['comment'] = '';
        }

        return [$form->getAttribute('action'), $fields];
    }

    public function testCarriedPinsKeepTopicAndHistoryAcrossThreeReviews(): void
    {
        $this->link();
        $first = $this->submitPlan('data');
        $root = $this->addComment($first, 0, 'Height', true);
        $this->post('/reviews/discuss/' . self::PROJECT . '/' . $first . '/' . $root . '/reply', [
            'comment' => 'See elevation', 'review_version' => '1',
        ]);
        $bcf = '/reviews/bcf/' . self::PROJECT . '/';
        $files = $this->bcfFiles($bcf . $first);
        $topic = array_find(array_keys($files), fn($path) => str_ends_with($path, '/markup.bcf'));
        $second = $this->submitPlan('edit');
        $this->_securityToken = false;
        [$url, $fields] = $this->carryForm($second, $root);
        $this->assertResponseContains('data-review-warning');
        $this->assertResponseContains('See elevation');
        $fields['operation'] = 'place';
        $fields['annotation'] = '{"page":2,"x":0.1,"y":0.4}';
        $this->post($url, $fields);
        $this->assertResponseCode(302);
        $events = $this->fetchTable('ReviewEvents');
        $copy = $events->find()->where(['source_annotation_id' => $root])->firstOrFail();
        $this->assertSame($root, $copy->root_annotation_id);
        $this->assertSame(2, $copy->anchor['page']);
        $this->assertSame(1, $events->get($root)->anchor['page']);
        $this->post($url, $fields);
        $this->assertSame(1, $events->find()->where(['revision_id' => $second])->count());
        $this->get('/reviews/review/' . self::PROJECT . '/' . $second);
        $this->assertResponseNotContains('data-review-warning');
        $this->assertResponseContains('See elevation');
        $this->assertStringContainsString('Page 2', $this->bcfFiles($bcf . $second)[$topic]);
        $this->get('/projects/overview/' . self::PROJECT . '?stage=PZI');
        $this->assertResponseContains('data-count="notes">1<');
        $this->enableSecurityToken();
        $third = $this->submitPlan('next');
        $this->_securityToken = false;
        [$url, $fields] = $this->carryForm($third, $copy->id);
        $this->post($url, ['operation' => 'carry'] + $fields);
        $this->assertResponseCode(302);
        $this->assertTrue($events->exists(['revision_id' => $third]));
        $last = $events->find()->where(['source_annotation_id' => $copy->id])->firstOrFail();
        $this->assertTrue($last->needs_location);
        $this->assertNull($last->anchor);
        $this->assertSame($root, $last->root_annotation_id);
        [$url, $fields] = $this->carryForm($third, $last->id);
        $this->assertResponseContains('See elevation');
        $this->post($url, ['operation' => 'locate', 'annotation' => '{"page":3,"x":0,"y":1}'] + $fields);
        $this->assertResponseCode(302);
        $this->assertStringContainsString('Page 3', $this->bcfFiles($bcf . $third)[$topic]);
        $this->get('/reviews/review/' . self::PROJECT . '/' . $third);
        $this->assertResponseNotContains('data-review-form="carry-');
    }

    public function testBulkAndSeparateDecisionsSkipClosedAndDetectStaleSource(): void
    {
        $this->link();
        $first = $this->submitPlan('data');
        $verified = $this->addComment($first, 0, 'Corrected text', true);
        $dismissed = $this->addComment($first, 1, 'Obsolete');
        $third = $this->addComment($first, 2, 'Open question');
        $fourth = $this->addComment($first, 3, 'Pin', true);
        $resolved = $this->addComment($first, 4, 'Closed question');
        $discuss = '/reviews/discuss/' . self::PROJECT . '/' . $first . '/';
        $this->post($discuss . $resolved . '/resolve', ['review_version' => '5']);
        $second = $this->submitPlan('edit');
        [$url, $stale] = $this->carryForm($second, 0);
        $this->assertResponseNotContains('Closed question');
        $this->post($discuss . $third . '/reply', ['comment' => 'Wait', 'review_version' => '6']);
        $this->_securityToken = false;
        $this->post($url, ['operation' => 'carry'] + $stale);
        $events = $this->fetchTable('ReviewEvents');
        $this->assertFalse($events->exists(['revision_id' => $second]));
        foreach ([$verified => 'verify', $dismissed => 'dismiss', 0 => 'carry'] as $id => $operation) {
            [$url, $fields] = $this->carryForm($second, $id);
            if ($operation === 'dismiss') {
                $fields['comment'] = 'Scope changed';
            }
            $this->post($url, compact('operation') + $fields);
            $this->assertResponseCode(302);
            if ($operation === 'verify') {
                $active = $events->discussions([$first], false, true);
                $this->assertArrayNotHasKey($verified, $active);
                $this->assertSame(2, $active[$fourth]->pin_number);
            }
        }
        $this->assertTrue($events->exists(['action' => 'note_dismissed', 'comment' => 'Scope changed']));
        $this->assertTrue($events->exists(['action' => 'note_verified', 'source_annotation_id' => $verified]));
        $this->assertTrue($events->exists(['source_annotation_id' => $fourth, 'needs_location' => true]));
        $this->assertCount(2, $events->discussions([$second]));
        $this->assertCount(5, $events->discussions([$first]));
        $this->get('/reviews/review/' . self::PROJECT . '/' . $first);
        $this->assertResponseContains(__('Correction verified'));
        $this->assertResponseContains(__('Annotation dismissed'));
        $this->get('/projects/overview/' . self::PROJECT . '?stage=PZI');
        $this->assertResponseContains('data-count="notes">2<');
    }

    public function testAssignmentDoesNotGrantAccessToEarlierPrivateReview(): void
    {
        $this->link();
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $first = $this->submitPlan('data');
        $note = $this->addComment($first, 0, 'Earlier private comment');
        $second = $this->submitPlan('edit', USER_COMMON);
        $url = '/reviews/carry/' . self::PROJECT . '/' . $second;
        $fields = ['source' => (string)$note, 'operation' => 'carry', 'review_version' => '0'];
        $this->post($url, $fields);
        $this->assertResponseCode(403);
        $this->login(USER_COMMON);
        $this->get('/reviews/review/' . self::PROJECT . '/' . $second);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Earlier private comment');
        $this->assertResponseNotContains('data-review-warning');
        $this->post($url, $fields);
        $this->assertFalse($this->fetchTable('ReviewEvents')->exists(['source_annotation_id' => $note]));
    }
}
