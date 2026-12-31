<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Lib\CdeRole;
use App\Lib\StageLayout;
use Cake\Core\Configure;
use Dom\HTMLDocument;

/** The color scheme follows the selected stage on every project page. */
class StageColorTest extends CdeTestCase
{
    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Configure::delete('Cde.stageColors');
        parent::tearDown();
    }

    public function testEveryStageHasItsOwnCompiledScheme(): void
    {
        $colors = array_map(StageLayout::color(...), array_keys(CdeRole::stages()));
        $this->assertSame($colors, array_unique($colors));
        $css = (string)file_get_contents(WWW_ROOT . 'css/portal.css');
        foreach (array_diff([...$colors, StageLayout::color('NAD')], ['blue']) as $color) {
            $this->assertStringContainsString('[data-scheme=' . $color . ']{--accent: ', $css);
        }
    }

    public function testConfigurationAddsAndReplacesSchemes(): void
    {
        $this->assertSame('slate', StageLayout::color('NAD'));
        Configure::write('Cde.stageColors', ['NAD' => 'olive', 'PZI' => 'petrol']);
        $this->assertSame('olive', StageLayout::color('NAD'));
        $this->assertSame('petrol', StageLayout::color('PZI'));
        $this->assertSame('violet', StageLayout::color('DGD'));
    }

    public function testPagesUseTheSchemeOfTheSelectedStage(): void
    {
        $this->link();
        $register = '/documents/index/' . self::PROJECT . '?tab=catalog&stage=';
        $this->assertSame('green', $this->scheme($register . 'PZI'));
        $this->assertSame('violet', $this->scheme($register . 'DGD'));
        $this->assertSame('violet', $this->scheme('/projects/overview/' . self::PROJECT . '?stage=DGD'));
        $this->assertNull($this->scheme('/projects/overview/' . self::PROJECT));
        $this->assertNull($this->scheme('/projects'));
    }

    /**
     * Read the attribute that selects the CSS variables.
     */
    private function scheme(string $url): ?string
    {
        $this->get($url);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);

        return $page->documentElement->getAttribute('data-scheme');
    }
}
