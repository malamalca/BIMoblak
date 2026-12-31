<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use App\Lib\DocumentMetadata;
use Cake\ORM\Entity;
use PHPUnit\Framework\TestCase;

final class DocumentMetadataTest extends TestCase
{
    public function testFilenameDefaults(): void
    {
        $examples = [
            ['ARC/A.01.01 - Tloris pritličja.pdf', 'A.01.01', 'Tloris pritličja'],
            ['A-101 – Prerez A-A - jug.dwg', 'A-101', 'Prerez A-A - jug'],
            ['TP — Tehnično poročilo.pdf', 'TP', 'Tehnično poročilo'],
            ['A101 Tloris 1. nadstropja.pdf', 'A101', 'Tloris 1. nadstropja'],
            ['01_Tloris_kleti.pdf', '01', 'Tloris kleti'],
            ['01_Tloris_1_nadstropja.pdf', '01_Tloris_1_nadstropja', ''],
            ['2201_ARC_TL_001.pdf', '2201_ARC_TL_001', ''],
            ['24-012_PZI_ARC_A101.dwg', '24-012_PZI_ARC_A101', ''],
            ['VILA2_ARH_01_DR_A_0101.ifc', 'VILA2_ARH_01_DR_A_0101', ''],
            ['2201_ARC_TL_001 - Tloris kleti.pdf', '2201_ARC_TL_001', 'Tloris kleti'],
            ['VILA-ARH-01-00-DR-A-0101.ifc', 'VILA-ARH-01-00-DR-A-0101', ''],
            ['Tehnično poročilo.pdf', 'Tehnično poročilo', ''],
            ['Plan.pdf', 'Plan', ''],
        ];
        foreach ($examples as [$path, $number, $title]) {
            $metadata = DocumentMetadata::defaults($path);
            $this->assertSame($number, $metadata['document_no'], $path);
            $this->assertSame($title, $metadata['title'], $path);
        }
    }

    public function testHistoricalLabelStaysAsSubmitted(): void
    {
        $snapshot = ['document_no' => 'A101 - Plan', 'title' => '', 'location' => 'North'];
        $revision = new Entity(['document_metadata' => $snapshot]);
        $this->assertSame(['document_no' => 'A101 - Plan', 'title' => ''], DocumentMetadata::submitted($revision));
        $this->assertSame($snapshot, $revision->document_metadata);
    }
}
