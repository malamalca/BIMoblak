<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Test\TestCase\RenderedFormTrait;
use Cake\Datasource\EntityInterface;
use Dom\HTMLDocument;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;

/** Approval of a set of revisions and the decision of the client. */
class HandoversTest extends CdeTestCase
{
    use RenderedFormTrait;

    private const PAGE = '/handovers/index/' . self::PROJECT . '?stage=PZI';
    private const APPROVE = '/handovers/approve/' . self::PROJECT . '/';
    private const DECIDE = '/handovers/decide/' . self::PROJECT . '/';

    private function member(string $role = 'reviewer', array $stages = ['PZI']): void
    {
        $this->login(USER_ADMIN);
        $this->post('/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => $role, 'cde_stages' => $stages, 'cde_discipline' => 'ARC',
        ]);
        $this->assertRedirect();
    }

    private function publish(string $path, string $purpose = 'tender'): EntityInterface
    {
        $this->login(USER_ADMIN);
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => $path, 'size' => '4', 'mtime' => '500', 'purpose' => $purpose,
        ]);
        $revisions = $this->fetchTable('Revisions');
        $revision = $revisions->find()->contain(['Documents'])->where(['Documents.path' => $path])
            ->orderByDesc('Revisions.number')->firstOrFail();
        $release = '/revisions/release/' . self::PROJECT . '/' . $revision->id;
        $this->post($release . '/shared');
        $this->post($release . '/published', ['construction' => $purpose === 'construction' ? '1' : '0']);
        $this->assertNotNull($revisions->get($revision->id)->published_at);

        return $revision;
    }

    private function approve(array $revisions, array $changes = []): ?EntityInterface
    {
        $this->login(USER_ADMIN);
        $this->post(self::APPROVE . 'PZI', $changes + [
            'title' => 'PZI za razpis', 'criteria' => "EIR 4.2\n<b>PDF</b>", 'client_id' => USER_COMMON,
            'revisions' => array_column($revisions, 'id'),
        ]);

        return $this->fetchTable('Handovers')->find()->orderByDesc('approved')->first();
    }

    public function testApprovalAndAcceptance(): void
    {
        $this->link();
        $this->get(self::PAGE);
        $this->assertResponseContains(__('This stage has no published revisions.'));
        $plan = $this->publish('ARC/Plan.pdf');
        $model = $this->publish('STR/Frame.ifc');
        $this->login(USER_ADMIN);
        $this->get(self::PAGE);
        $this->assertResponseContains(__('Add the client to the project as a reviewer of this stage.'));
        $this->member();
        $this->get(self::PAGE);
        $this->assertResponseOk();
        // The rendered form also proves that the signed fields match.
        $this->submitRenderedForm('form[action*="/handovers/approve/"]', [
            'title' => 'PZI za razpis', 'criteria' => "EIR 4.2\n<b>PDF</b>", 'client_id' => USER_COMMON,
            'revisions' => [$plan->id, $model->id],
        ]);
        $this->assertRedirect(self::PAGE);
        $handover = $this->fetchTable('Handovers')->find()->firstOrFail();
        $this->assertSame([$plan->id, $model->id], $handover->revisions);
        $this->assertSame(USER_ADMIN, $handover->approved_by);
        $this->assertNull($handover->decision);

        // The approver sees the record but cannot decide for the client.
        $this->get(self::PAGE);
        $this->assertResponseContains('&lt;b&gt;PDF&lt;/b&gt;');
        $this->assertResponseNotContains('/handovers/decide/');
        $this->enableSecurityToken();
        $this->post(self::DECIDE . $handover->id, ['decision' => 'accepted']);
        $this->assertResponseCode(403);

        $this->login(USER_COMMON);
        $this->get('/documents/index/' . self::PROJECT . '?stage=PZI&tab=shared');
        $this->assertResponseContains(__('Handovers') . ' (1)');
        $this->get(self::PAGE);
        $this->assertResponseNotContains('/handovers/approve/');
        $this->assertResponseContains('/reviews/review/' . self::PROJECT . '/' . $plan->id);
        $this->submitRenderedForm('form[action*="/handovers/decide/"]', ['decision' => 'accepted', 'comment' => '']);
        $this->assertRedirect(self::PAGE);
        $saved = $this->fetchTable('Handovers')->get($handover->id);
        $this->assertSame('accepted', $saved->decision);
        $this->assertNotNull($saved->decided);

        // The decision is final and a new revision leaves the record unchanged.
        $this->enableSecurityToken();
        $this->post(self::DECIDE . $handover->id, ['decision' => 'rejected', 'comment' => 'Pozno']);
        $this->assertEquals($saved, $this->fetchTable('Handovers')->get($handover->id));
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'next';
        $next = $this->publish('ARC/Plan.pdf');
        $this->assertSame(2, $next->number);
        $this->login(USER_COMMON);
        $this->get(self::PAGE);
        $this->assertResponseContains('Plan · R01');
        $this->assertResponseNotContains('Plan · R02');
        $this->assertResponseContains(__('No longer published'));
        $this->assertSame([$plan->id, $model->id], $this->fetchTable('Handovers')->get($handover->id)->revisions);

        // Only the superseded drawing has lost its publication, even in the same handover.
        $this->login(USER_ADMIN);
        $this->get('/documents/index/' . self::PROJECT . '?stage=PZI&tab=activity');
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $link = $page->querySelector('.revision-states a[href$="/' . $plan->id . '"]');
        $this->assertNotNull($link?->parentElement->querySelector('.archive use[href="#revision-archive"]'));
        $status = $link->parentElement->querySelector('button.revision-status');
        $archive = $page->getElementById($status->getAttribute('popovertarget'));
        $this->assertStringContainsString(__('No current authorization for use.'), $archive->textContent);
        $this->assertCount(3, $archive->querySelectorAll('.revision-events time'));
        $icon = $link->parentElement->querySelector('.handover-icon.is-unpublished');
        $this->assertNotNull($icon);
        $this->assertSame('', trim($icon->textContent));
        $detail = $page->getElementById($icon->getAttribute('popovertarget'));
        $this->assertTrue($detail->hasAttribute('popover'));
        $this->assertStringContainsString('R01 · ' . __('Accepted'), $detail->textContent);
        $this->assertStringContainsString(__('No longer published'), $detail->textContent);
        $this->assertStringContainsString('PZI za razpis', $detail->textContent);
        $this->assertNotNull($detail->querySelector('time'));
        $modelLink = $page->querySelector('.revision-states a[href$="/' . $model->id . '"]');
        $this->assertNotNull($modelLink->parentElement->querySelector('.handover-icon.is-accepted'));
        $status = $modelLink->parentElement->querySelector('button.revision-status');
        $current = $page->getElementById($status->getAttribute('popovertarget'));
        $this->assertStringContainsString(__('Shared and published'), $current->textContent);
        $this->assertStringContainsString(__('Tender'), $current->textContent);
        $this->assertStringContainsString($this->fetchTable('Users')->get(USER_ADMIN)->name, $current->textContent);
        $this->assertSame(2, $page->querySelectorAll('.handover-icon')->length);
        $this->assertNull($page->querySelector('.handover-status:not([popover])'));
        $this->get('/documents/index/' . self::PROJECT . '?stage=PZI&tab=catalog');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $states = $page->querySelector('.revision-states a[href$="/' . $next->id . '"]')->parentElement->parentElement;
        $numbers = $states->querySelectorAll('.open-label.revision');
        $this->assertSame('R01', trim($numbers->item(0)->textContent));
        $this->assertSame('R02', trim($numbers->item(1)->textContent));
        $this->assertCount(1, $states->querySelectorAll('.handover-empty'));
        $this->assertCount(1, $states->querySelectorAll('.handover-icon'));
    }

    public function testRejectionNeedsReason(): void
    {
        $this->link();
        $this->member();
        $plan = $this->publish('ARC/Plan.pdf');
        $handover = $this->approve([$plan]);
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'next';
        $next = $this->publish('ARC/Plan.pdf');
        $handovers = $this->fetchTable('Handovers');
        $this->login(USER_COMMON);
        // Revision 1 has been replaced, so the approved set is no longer valid.
        $this->get(self::PAGE);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNull($page->querySelector('.decision-actions button[value="accepted"]'));
        $this->assertNotNull($page->querySelector('.decision-actions button[value="rejected"]'));
        $this->assertNotNull($page->querySelector('.handover-record textarea[required]'));
        foreach ([['accepted', 'V redu'], ['rejected', ' '], ['other', 'x'], [['accepted'], 'x']] as $data) {
            $this->post(self::DECIDE . $handover->id, ['decision' => $data[0], 'comment' => $data[1]]);
            $this->assertRedirect(self::PAGE);
            $this->assertNull($handovers->get($handover->id)->decision);
        }
        $this->post(self::DECIDE . $handover->id, ['decision' => 'rejected', 'comment' => 'Manjka prerez']);
        $this->assertSame('Manjka prerez', $handovers->get($handover->id)->comment);

        // The corrected set is a separate record with its own decision.
        $this->approve([$next]);
        $second = $handovers->find()->where(['decision IS' => null])->firstOrFail();
        $this->login(USER_COMMON);
        $this->post(self::DECIDE . $second->id, ['decision' => 'accepted']);
        $this->assertSame('rejected', $handovers->get($handover->id)->decision);
        $this->assertSame('accepted', $handovers->get($second->id)->decision);
        $this->login(USER_ADMIN);
        $this->get('/previews/preview-revision/' . self::PROJECT . '/' . $next->id);
        $this->assertResponseOk();
        $this->assertResponseContains('R02 · ' . __('Accepted'));
        $this->assertResponseNotContains('Manjka prerez');
        $this->get('/documents/index/' . self::PROJECT . '?stage=PZI&tab=published');
        $this->assertResponseContains('R02 · ' . __('Accepted'));
        $this->assertResponseNotContains('Manjka prerez');
    }

    public function testMoreThanOneHandoverAndNoDisclosureToSiteViewers(): void
    {
        $this->link();
        $this->member();
        $plan = $this->publish('ARC/Plan.pdf', 'construction');
        $first = $this->approve([$plan]);
        $this->login(USER_COMMON);
        $this->post(self::DECIDE . $first->id, ['decision' => 'rejected', 'comment' => 'Dodajte prilogo']);
        $this->approve([$plan], ['title' => 'Nova predaja s prilogo']);
        $url = '/previews/preview-revision/' . self::PROJECT . '/' . $plan->id;
        $this->get($url);
        $this->assertResponseNotContains('Dodajte prilogo');
        $this->assertResponseContains('Nova predaja s prilogo');
        $this->assertResponseContains(__('Awaiting the client'));
        $second = $this->fetchTable('Handovers')->find()->where(['decision IS' => null])->firstOrFail();
        $this->login(USER_COMMON);
        $this->get(self::PAGE);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(2, $page->querySelectorAll('.handover-group'));
        $this->assertSame('handover-' . $second->id, $page->querySelector('.handover-record')->id);
        $this->assertNotNull($page->querySelector('.handover-record[open] .decision-actions'));
        $this->assertNotNull($page->querySelector('.handover-record:not([open]) .client-note.is-rejected'));
        $this->post(self::DECIDE . $second->id, ['decision' => 'accepted', 'comment' => 'Prejeto']);
        $this->get('/documents/index/' . self::PROJECT . '?stage=PZI&tab=published');
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $button = $page->querySelector('.revision-button');
        $this->assertNotNull($button);
        $this->assertSame(1, $button->querySelectorAll('.handover-icon')->length);
        $icon = $button->querySelector('.handover-icon.is-accepted');
        $this->assertNotNull($icon);
        $detail = $page->getElementById($icon->getAttribute('popovertarget'));
        $this->assertStringContainsString('Prejeto', $detail->textContent);
        $this->assertResponseNotContains('Dodajte prilogo');
        $this->get($url);
        $this->assertResponseContains('R01 · ' . __('Accepted'));
        $this->assertResponseNotContains('Dodajte prilogo');
        $this->get(self::PAGE);
        $this->assertResponseContains('Dodajte prilogo');
        $this->assertResponseContains('Nova predaja s prilogo');
        $this->member('viewer');
        $this->login(USER_COMMON);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Dodajte prilogo');
        $this->assertResponseNotContains('Nova predaja s prilogo');
        $this->assertResponseNotContains('handover-status');
    }

    public function testHandoverStatusAndReplacementAtTheSamePath(): void
    {
        $this->link();
        $this->member();
        $plan = $this->publish('ARC/Plan.pdf');
        $handover = $this->approve([$plan]);
        $index = '/documents/index/' . self::PROJECT . '?stage=PZI';
        $working = '/files/index/' . self::PROJECT . '?stage=PZI&folder=ARC';
        $preview = '/previews/preview/' . self::PROJECT . '/PZI?path=ARC%2FPlan.pdf';
        $snapshot = '/previews/preview-revision/' . self::PROJECT . '/' . $plan->id;
        $published = $index . '&tab=published';
        $catalog = $index . '&tab=catalog';
        $this->get($catalog);
        $this->assertResponseContains(__('Awaiting the client'));
        $this->assertResponseContains('handover-icon is-waiting');
        $this->login(USER_COMMON);
        $this->post(self::DECIDE . $handover->id, ['decision' => 'rejected', 'comment' => "Manjka <prerez>\nDrugi razlog"]);
        $this->assertRedirect(self::PAGE);
        $this->login(USER_ADMIN);
        $card = '/documents/document/' . self::PROJECT . '/' . $plan->document_id;
        $review = '/reviews/review/' . self::PROJECT . '/' . $plan->id;
        foreach ([$working, $catalog, $published, $card, $preview, $snapshot, $review] as $url) {
            $this->get($url);
            $this->assertResponseOk();
            $this->assertResponseContains('#handover-' . $handover->id);
            $this->assertResponseContains('R01 · ' . __('Rejected'));
            $this->assertResponseContains("Manjka &lt;prerez&gt;\nDrugi razlog");
            $this->assertResponseNotContains('Manjka <prerez>');
        }

        // The replacement has different bytes but an identical path, size and timestamp.
        $file = ['path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500'];
        $this->post('/files/recycle/' . self::PROJECT . '/PZI/trash', $file);
        $this->assertRedirect();
        $stream = new Stream('php://temp', 'w+b');
        $stream->write('next');
        $stream->rewind();
        $upload = new UploadedFile($stream, 4, UPLOAD_ERR_OK, 'Plan.pdf');
        $this->configRequest(['files' => ['file' => $upload]]);
        $this->post('/files/upload/' . self::PROJECT . '/PZI', ['folder' => 'ARC', 'file' => $upload]);
        $this->assertRedirect();
        $this->replaceRequest([]);
        $this->assertSame('next', $this->contents[self::ROOT . '/ARC/Plan.pdf']);
        foreach ([$working, $catalog, $preview] as $url) {
            $this->get($url);
            $this->assertResponseOk();
            $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
            $this->assertSame(__('In preparation'), $page->querySelector('.revision-states .wip')?->textContent);
            $this->assertNull($page->querySelector('.revision-states a'));
            $this->assertResponseNotContains('Drugi razlog');
            $this->assertResponseContains(__('Submit revision'));
        }
        $this->get($published);
        $this->assertResponseContains('Drugi razlog');
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', $file + [
            'reissue' => $plan->id, 'purpose' => 'tender',
        ]);
        $next = $this->fetchTable('Revisions')->find()->where(['number' => 2])->firstOrFail();
        $this->assertSame($plan->document_id, $next->document_id);
        $this->get($working);
        $this->assertFileLinks([[$next, ['In review']]]);
        $this->assertResponseNotContains('Drugi razlog');
        $this->get($preview);
        $this->assertResponseNotContains('Drugi razlog');
        $this->get($snapshot);
        $this->assertResponseContains('Drugi razlog');
    }

    public function testInvalidApprovals(): void
    {
        $this->link();
        $this->member();
        $plan = $this->publish('ARC/Plan.pdf');
        $this->post('/revisions/submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'STR/Frame.ifc', 'size' => '4', 'mtime' => '500', 'purpose' => 'tender',
        ]);
        $draft = $this->fetchTable('Revisions')->find()->where(['id !=' => $plan->id])->firstOrFail();
        foreach (
            [
                ['title' => ' '], ['title' => ['x']], ['title' => str_repeat('x', 256)], ['revisions' => []],
                ['revisions' => ''], ['revisions' => [$plan->id, $draft->id]], ['revisions' => [['x']]],
                ['client_id' => USER_ADMIN], ['client_id' => ''], ['client_id' => ['x']],
                ['criteria' => str_repeat('x', 4001)],
            ] as $changes
        ) {
            $this->assertNull($this->approve([$plan], $changes), json_encode($changes));
            $this->assertRedirect(self::PAGE);
        }
        $this->post(self::APPROVE . 'XXX', ['title' => 'x']);
        $this->assertResponseCode(403);
        $this->login(USER_COMMON);
        $this->post(self::APPROVE . 'PZI', ['title' => 'x']);
        $this->assertResponseCode(403);
        $this->assertSame(0, $this->fetchTable('Handovers')->find()->count());
    }

    public function testAccessFollowsStageAndRole(): void
    {
        $this->link();
        $this->member();
        $handover = $this->approve([$this->publish('ARC/Plan.pdf')]);
        $this->member('reviewer', ['DGD']);
        $this->login(USER_COMMON);
        $this->get(self::PAGE);
        $this->assertResponseCode(403);
        $this->post(self::DECIDE . $handover->id, ['decision' => 'accepted']);
        $this->assertResponseCode(403);
        $this->member('viewer');
        $this->login(USER_COMMON);
        $this->get(self::PAGE);
        $this->assertResponseCode(403);
        $this->post(self::DECIDE . $handover->id, ['decision' => 'accepted']);
        $this->assertResponseCode(403);
        $this->member('contributor');
        $this->login(USER_COMMON);
        $this->get(self::PAGE);
        $this->assertResponseOk();
        $this->assertNull($this->fetchTable('Handovers')->get($handover->id)->decision);
    }
}
