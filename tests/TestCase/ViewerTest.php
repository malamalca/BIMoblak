<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use App\Lib\Review\ReviewAnnotation;
use App\Lib\StorageException;
use App\Lib\Viewer\AnnotatableInterface;
use App\Lib\Viewer\AnnotationMode;
use App\Lib\Viewer\ViewerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ViewerTest extends TestCase
{
    public function testRegistryChoosesTheElementAndAnnotationMode(): void
    {
        $cases = [
            ['ARC/Plan.PDF', 'pdf', AnnotationMode::Page],
            ['Plan.JpEg', 'image', AnnotationMode::Point],
            ['Plan.avif', 'image', AnnotationMode::Point],
            ['Model.ifc', 'ifc', AnnotationMode::Model],
            ['Model.IFCZIP', 'ifc', AnnotationMode::Model],
            ['Readme.md', 'markdown', AnnotationMode::Text],
            ['Readme.Markdown', 'markdown', AnnotationMode::Text],
        ];
        foreach ($cases as [$path, $element, $mode]) {
            $viewer = ViewerRegistry::resolve($path);
            $this->assertInstanceOf(AnnotatableInterface::class, $viewer);
            $this->assertSame($element, $viewer->element());
            $this->assertSame($mode, $viewer->mode());
        }
        foreach (['drawing.pdf.exe', 'folder.md/file', 'picture.svg', 'file.zip'] as $path) {
            $this->assertNull(ViewerRegistry::resolve($path));
        }
    }

    public function testExistingAnchorsKeepTheirBcfDescriptions(): void
    {
        $pin = ['page' => 3, 'x' => 0, 'y' => 0.125];
        $text = ['start' => 2, 'quote' => 'A & B'];
        $model = ['point' => [1, 2, 3], 'eye' => [4, 5, 6], 'guid' => null, 'fov' => 60, 'aspect' => 1];
        $cases = [
            ['x.pdf', $pin, 'Page 3 · X 0.000% · Y 12.500% (top left)'],
            ['x.png', ['page' => 1] + $pin, 'Page 1 · X 0.000% · Y 12.500% (top left)'],
            ['x.md', $text, 'Markdown · 2 · “A & B”'],
            ['x.ifczip', $model, 'IFC (m) · 1, 2, 3'],
        ];
        foreach ($cases as [$path, $data, $label]) {
            $annotation = ReviewAnnotation::parse($path, json_encode($data, JSON_THROW_ON_ERROR));
            $this->assertSame($data, $annotation->anchor);
            $this->assertNull($annotation->snapshot);
            $this->assertSame($label, ViewerRegistry::resolve($path)->annotationLabel($annotation->anchor));
        }
    }

    public static function invalidAnnotations(): array
    {
        $pin = '{"page":2,"x":1,"y":0}';

        return [
            'unknown file' => ['x.svg', $pin],
            'single page' => ['x.png', $pin],
            'model' => ['x.ifc', $pin],
            'selection' => ['x.md', $pin],
            'quote on sheet' => ['x.pdf', '{"start":0,"quote":"Sample"}'],
            'invalid snapshot' => ['x.pdf', '{"page":1,"x":0,"y":0,"snapshot":"!"}'],
            'numeric string' => ['x.pdf', '{"page":1,"x":"0","y":0}'],
            'non-object' => ['x.md', 'null'],
            'truncated' => ['x.pdf', '{'],
        ];
    }

    #[DataProvider('invalidAnnotations')]
    public function testRejectsIncompatibleInput(string $path, string $input): void
    {
        $this->expectException(StorageException::class);
        ReviewAnnotation::parse($path, $input);
    }
}
