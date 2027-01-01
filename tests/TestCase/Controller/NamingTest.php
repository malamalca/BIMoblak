<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Lib\NamingRules;
use App\Lib\StorageException;
use Cake\Core\Configure;
use Cake\Http\TestSuite\HttpClientTrait;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;

/** Project rules for document numbers and classification. */
class NamingTest extends CdeTestCase
{
    use HttpClientTrait;

    private const FIELDS = "Projekt: VILA\r\nStroka: ARC, STR\r\n\r\nŠtevilka: ###";
    private const SETUP = '/projects/setup/' . self::PROJECT;
    private const CARD = '/documents/document/' . self::PROJECT . '/';

    private function rules(string $fields = self::FIELDS, string $system = 'Uniclass', bool $required = true): void
    {
        $this->get(self::SETUP);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->post(self::SETUP, [
            'version' => $page->querySelector('[name=version]')->getAttribute('value'),
            'stages' => ['PZI' => 'PZI', 'DGD' => 'DGD'],
            'disciplines' => ['PZI' => ['ARC', 'STR'], 'DGD' => ['ARC', 'STR']],
            'number_separator' => '-', 'number_fields' => $fields, 'classification_system' => $system,
            'classification_required' => (string)(int)$required,
        ]);
        $this->assertRedirect();
    }

    private function submit(string $path = 'ARC/Plan.pdf', string $stage = 'PZI'): void
    {
        $this->post('/revisions/submit-working/' . self::PROJECT . '/' . $stage, [
            'path' => $path, 'size' => '4', 'mtime' => '500', 'purpose' => 'review',
        ]);
    }

    private function correct(string $id, string $number, string $classification): void
    {
        $doc = $this->fetchTable('Documents')->get($id);
        $this->post(self::CARD . $id, [
            'edit_version' => (string)$doc->edit_version, 'document_no' => $number, 'title' => 'Tloris',
            'document_type' => 'drawing', 'classification' => $classification,
        ]);
        $this->assertRedirect(self::CARD . $id);
    }

    private function document(string $path): object
    {
        return $this->fetchTable('Documents')->find()->where(['path' => $path])->firstOrFail();
    }

    public function testSubmissionWithoutRules(): void
    {
        $this->link();
        $this->assertNull($this->fetchTable('Spaces')->get(self::PROJECT)->naming);
        $this->submit();
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->assertArrayNotHasKey('naming', $revision->document_metadata);
        $this->get(self::CARD . $revision->document_id);
        $this->assertResponseNotContains('name="classification"');
        $this->tree[self::ROOT . '/STR']['Plan.pdf'] = 4;
        $this->submit('STR/Plan.pdf');
        $this->assertSame(2, $this->fetchTable('Revisions')->find()->count());
    }

    public function testRefusedSubmissionOpensTheCard(): void
    {
        $this->link();
        $this->rules();
        $this->submit();
        $doc = $this->document('ARC/Plan.pdf');
        $this->assertRedirect(self::CARD . $doc->id . '?edit=1');
        $this->assertSame(0, $this->fetchTable('Revisions')->find()->count());
        $this->assertSame([], $this->contents);
        $this->get(self::CARD . $doc->id . '?edit=1');
        $this->assertResponseContains('name="classification"');
        $this->assertResponseContains('Stroka: ARC, STR');

        foreach (['VILA-ELE-001', 'VILA-ARC-01', 'VILA-ARC-0011', 'vila-ARC-001', 'VILA-ARC', 'VILA--001'] as $number) {
            $this->correct($doc->id, $number, 'PM_40_40_34');
            $this->submit();
            $this->assertSame(0, $this->fetchTable('Revisions')->find()->count(), $number);
        }
        $this->correct($doc->id, 'VILA-ARC-001', ' ');
        $this->submit();
        $this->assertSame(0, $this->fetchTable('Revisions')->find()->count());
        $this->correct($doc->id, 'VILA-ARC-001', 'PM_40_40_34');
        $this->submit();
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->assertSame('PM_40_40_34', $revision->document_metadata['classification']);
        $this->assertSame([
            'fields' => ['Projekt' => 'VILA', 'Stroka' => 'ARC', 'Številka' => '001'], 'system' => 'Uniclass',
        ], $revision->document_metadata['naming']);
        $this->get('/reviews/review/' . self::PROJECT . '/' . $revision->id);
        $this->assertResponseContains('Uniclass PM_40_40_34');

        // Later rules and card edits leave the issued metadata unchanged.
        $this->rules('Oznaka: *', '');
        $this->correct($doc->id, 'A1', '');
        $saved = $this->fetchTable('Revisions')->get($revision->id);
        $this->assertSame($revision->document_metadata, $saved->document_metadata);
    }

    public function testOptionalClassificationAndLegacySettings(): void
    {
        $this->link();
        $this->rules('', 'Uniclass', false);
        $settings = $this->cdeCall('get_cde_settings');
        $this->assertFalse($settings['classification_required']);
        $this->assertSame('Uniclass', $settings['classification_system']);
        $write = ['dry_run' => false, 'stages' => []];
        $this->cdeCall('configure_cde_space', $write + [
            'version' => $settings['version'], 'number_fields' => 'Name: *',
        ]);
        $this->submit();
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->assertSame('', $revision->document_metadata['classification']);
        $this->assertSame('Uniclass', $revision->document_metadata['naming']['system']);

        $settings = $this->cdeCall('get_cde_settings');
        $this->assertFalse($settings['classification_required']);
        $this->cdeCall('configure_cde_space', $write + [
            'version' => $settings['version'], 'classification_required' => true,
        ]);
        $this->assertTrue($this->cdeCall('get_cde_settings')['classification_required']);
        $this->get(self::SETUP);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('input[name=classification_required][checked]'));
        $this->assertTrue(NamingRules::requiresClassification(['system' => 'Legacy']));
        $this->assertFalse(NamingRules::requiresClassification(['system' => '']));
        $this->tree[self::ROOT . '/STR']['Other.pdf'] = 4;
        $this->submit('STR/Other.pdf');
        $this->assertSame(1, $this->fetchTable('Revisions')->find()->count());
    }

    public function testSuggestionsAndRevisionUseTheirOwnSystem(): void
    {
        $this->link();
        $this->rules('', 'Uniclass');
        $this->submit();
        $doc = $this->document('ARC/Plan.pdf');
        $this->get(self::CARD . $doc->id);
        $this->assertResponseContains('list="classification-codes"');
        $this->assertResponseContains('value="PM_40_40_34"');
        $this->correct($doc->id, 'Plan', 'PM_40_40_34');
        $this->submit();
        $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
        $this->rules('', 'Custom');
        $this->get(self::CARD . $doc->id);
        $this->assertResponseNotContains('list="classification-codes"');
        $this->assertResponseNotContains('Uniclass PM_40_40_34');
        $this->get('/reviews/review/' . self::PROJECT . '/' . $revision->id);
        $this->assertResponseContains('Uniclass PM_40_40_34 – ' . __('General arrangement drawings'));
    }

    public function testNumberIsUniqueWithinStageAndFormat(): void
    {
        $this->link();
        // Issued before the rules, so its number has never been checked.
        $this->submit();
        $first = $this->document('ARC/Plan.pdf');
        $this->rules('Oznaka: *', '');
        $this->tree[self::ROOT . '/STR'] += ['plan.pdf' => 4, 'Plan.dwg' => 4];
        $this->submit('STR/plan.pdf');
        $second = $this->document('STR/plan.pdf');
        $this->assertRedirect(self::CARD . $second->id . '?edit=1');
        $this->submit('STR/Plan.dwg');
        $this->tree['/Projects/Building/02_DGD/01_WIP/ARC'] = ['Plan.pdf' => 4];
        $this->submit('ARC/Plan.pdf', 'DGD');
        $revisions = $this->fetchTable('Revisions');
        $this->assertSame(3, $revisions->find()->count());

        // The document itself keeps its number in the next revision.
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'next';
        $this->submit();
        $this->assertSame(2, $revisions->find()->where(['document_id' => $first->id])->count());
        $this->correct($second->id, 'Plan2', '');
        $this->submit('STR/plan.pdf');
        $this->assertSame(1, $revisions->find()->where(['document_id' => $second->id])->count());
    }

    public function testSettingsKeepAndRemoveRules(): void
    {
        $this->link();
        $spaces = $this->fetchTable('Spaces');
        $this->rules();
        $saved = $spaces->get(self::PROJECT)->naming;
        $this->assertSame(['VILA'], $saved['fields']['Projekt']);
        $this->assertSame($saved, NamingRules::parse(...array_values(NamingRules::values($saved))));
        $this->rules('Projekt: A-B', '');
        $this->assertSame($saved, $spaces->get(self::PROJECT)->naming);

        $settings = $this->cdeCall('get_cde_settings');
        $this->assertSame("Projekt: VILA\nStroka: ARC, STR\nŠtevilka: ###", $settings['number_fields']);
        $write = ['dry_run' => false, 'stages' => []];
        $this->cdeCall('configure_cde_space', $write + ['version' => $settings['version']]);
        $this->assertSame($saved, $spaces->get(self::PROJECT)->naming);
        $this->cdeCall('configure_cde_space', $write + [
            'version' => $settings['version'], 'classification_system' => 'Custom',
        ]);
        $changed = $spaces->get(self::PROJECT)->naming;
        $this->assertSame('Custom', $changed['system']);
        $this->assertSame($saved['fields'], $changed['fields']);
        $this->denied('configure_cde_space', $write + ['version' => $settings['version'], 'number_fields' => '']);
        $this->rules('', '');
        $this->assertNull($spaces->get(self::PROJECT)->naming);
    }

    public function testMcpSubmissionAndCorrection(): void
    {
        $this->link();
        $this->rules();
        $file = ['stage' => 'PZI', 'path' => 'ARC/Plan.pdf'];
        $submit = ['dry_run' => false, 'size' => 4, 'mtime' => 500, 'purpose' => 'review'] + $file;
        $this->denied('submit_cde_file', $submit);
        $this->assertSame(0, $this->fetchTable('Revisions')->find()->count());
        $doc = $this->document('ARC/Plan.pdf');
        $this->cdeCall('update_cde_document', [
            'dry_run' => false, 'document_id' => $doc->id, 'edit_version' => $doc->edit_version,
            'document_no' => 'VILA-ARC-001', 'classification' => 'PM_40_40_34',
        ]);
        $this->cdeCall('submit_cde_file', $submit);
        $this->assertSame(1, $this->fetchTable('Revisions')->find()->count());
        $details = $this->cdeCall('get_cde_document', ['document_id' => $doc->id]);
        $this->assertSame('PM_40_40_34', $details['metadata']['classification']);
    }

    public function testLinkedDocumentWaitsForCorrection(): void
    {
        $this->link();
        $this->rules();
        Configure::write('Bimcomposites.url', 'https://composites.test');
        $link = '33333333-aaaa-4444-8111-aaaaaaaaaaaa';
        $this->mockClientGet('https://composites.test/bimoblak/feed', $this->newClientResponse(200, [], json_encode([
            'link' => $link, 'project' => '33333333-aaaa-4444-8111-bbbbbbbbbbbb', 'phase' => 'PZI', 'revisions' => [[
                'number' => 1, 'id' => '33333333-aaaa-4444-8111-cccccccccccc',
                'description' => 'Izdaja', 'date' => '2026-12-30', 'author' => 'Projektant',
            ]],
        ])));
        $manage = '/bimcomposites/manage/' . self::PROJECT . '/PZI';
        try {
            $this->post($manage, ['token' => str_repeat('b', 64), 'number' => 'A-10', 'discipline' => 'ARC']);
            $doc = $this->fetchTable('Documents')->find()->where(['source_link' => $link])->firstOrFail();
            $this->assertRedirect(self::CARD . $doc->id . '?edit=1');
            $this->assertSame(0, $doc->latest);
            $this->correct($doc->id, 'VILA-ARC-010', 'PM_40_40_34');
            $this->post($manage . '?from=document', ['operation' => 'refresh', 'link' => $link]);
            $revision = $this->fetchTable('Revisions')->find()->firstOrFail();
            $this->assertSame('010', $revision->document_metadata['naming']['fields']['Številka']);
            $this->assertSame('Projektant', $revision->document_metadata['source']['author']);
        } finally {
            $this->fetchTable('SourceLinks')->deleteAll(['id' => $link]);
            Configure::delete('Bimcomposites.url');
        }
    }

    #[DataProvider('invalidRules')]
    public function testInvalidRules(mixed $separator, mixed $fields): void
    {
        $this->expectException(StorageException::class);
        NamingRules::parse($separator, $fields, '');
    }

    public static function invalidRules(): array
    {
        return [
            ['-', 'Projekt'], ['-', 'Projekt:'], ['-', ': A'], ['-', 'Projekt: A,,B'], ['-', 'Projekt: A-B'],
            ['-', "Projekt: A\nProjekt: B"], ['/', 'Projekt: A'], ['', 'Projekt: A'], ['-', 'Projekt: A(1)'],
            ['-', ['Projekt: A']], [null, 'Projekt: A'],
        ];
    }
}
