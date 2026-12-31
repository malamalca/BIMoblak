<?php
declare(strict_types=1);

namespace App\Mcp;

use App\Lib\ImagePreview;
use App\Lib\Journal;
use App\Lib\LinkedDocuments;
use App\Lib\PopplerTools;
use App\Lib\StorageException;
use App\Lib\Viewer\CompositeViewer;
use App\Lib\Viewer\ImageViewer;
use App\Lib\Viewer\PdfViewer;
use App\Lib\Viewer\QuantsViewer;
use App\Lib\Viewer\ViewerRegistry;
use App\Mcp\Exception\ToolException;
use App\Model\Table\DocumentsTable;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Routing\Router;
use RuntimeException;

trait DocumentToolsTrait
{
    /**
     * Longest side of a rendered page in pixels.
     */
    private const int VIEW_EDGE = 1568;

    /**
     * Render one page of an authorized file. The image itself leaves the server as MCP image content.
     */
    private function viewFile(array $args): array
    {
        [
            'stream' => $stream, 'path' => $path, 'size' => $size, 'checksum' => $checksum,
            'stage' => $stage, 'revision' => $r,
        ] = $this->source($args);
        try {
            $viewer = ViewerRegistry::resolve($path);
            $page = $args['page'] ?? 1;
            $edge = $args['edge'] ?? self::VIEW_EDGE;
            if (!$viewer instanceof PdfViewer && (!$viewer instanceof ImageViewer || $page !== 1)) {
                throw new ToolException('Only PDF pages and single images can be viewed. Read other files instead.');
            }
            try {
                $image = $viewer instanceof PdfViewer
                    ? (new PopplerTools())->page($stream, $page, $edge)
                    : ImagePreview::thumbnail($stream, $size, $edge);
            } catch (RuntimeException) {
                throw new ToolException('Could not render this page. Check the page number or read the file instead.');
            }
            if (strlen($image) > 4 * 1024 * 1024) {
                throw new ToolException('The rendered page is too large. Request a smaller edge.');
            }
            if (Journal::firstRead($this->user->id, $checksum, $page === 1)) {
                (new Journal())
                    ->log($this->project->id, $stage, $this->user->id, 'preview', $path, $r?->document_id, $r?->id);
            }

            return compact('stage', 'path', 'page', 'checksum', 'image');
        } finally {
            fclose($stream);
        }
    }

    /**
     * Read an issue from BIMcomposites or BIMquants. Each row carries the anchor for an annotation.
     */
    private function linkedRevision(array $args): array
    {
        $r = $this->readableRevision($args['revision_id']);
        if (!$r->source_revision) {
            throw new ToolException('This revision is a stored file. Use read_cde_revision.');
        }
        $viewer = ViewerRegistry::resolve($r);
        $content = (new LinkedDocuments($r->document->source_type))->content($r);
        $source = $r->document_metadata['source'] ?? [];
        $priced = (bool)($source['with_prices'] ?? false);
        $rows = match (true) {
            $viewer instanceof CompositeViewer => self::compositeRows($viewer, $content),
            $viewer instanceof QuantsViewer => self::quantityRows($viewer, $content, $priced),
            default => throw new ForbiddenException(),
        };

        return ['source_type' => $r->document->source_type, 'source' => $source] + $this->page($rows, $args);
    }

    /**
     * Number the layers as in the printed issue. Headings have no number and no anchor.
     */
    private static function compositeRows(CompositeViewer $viewer, array $content): array
    {
        $rows = [];
        foreach ($content as $index => $item) {
            $targets = $viewer->targets($item, $index);
            $layers = [];
            $position = 0;
            foreach ($item['layers'] as $layer) {
                $layers[] = isset($layer['heading']) ? ['heading' => $layer['heading']] :
                    self::fields($layer, ['code', 'text', 'thickness']) + ['anchor' => $targets[++$position]];
            }
            $rows[] = self::fields($item, ['code', 'name', 'thickness', 'changed']) +
                ['anchor' => $targets[0], 'layers' => $layers];
        }

        return $rows;
    }

    /**
     * The source sends prices even for an unpriced schedule. Return them only for a priced estimate.
     */
    private static function quantityRows(QuantsViewer $viewer, array $content, bool $priced): array
    {
        $rows = [];
        foreach ($content as $index => $chapter) {
            $rows[] = self::fields($chapter, [
                'level', 'no', 'title', 'descript', 'revision_no', ...($priced ? ['total'] : []),
            ]) + ['anchor' => $viewer->target($chapter, $index + 1)];
            foreach ($chapter['items'] as $position => $item) {
                $rows[] = self::fields($item, [
                    'no', 'title', 'descript', 'unit', 'qty', ...($priced ? ['price', 'amount'] : []),
                ]) + ['anchor' => $viewer->target($chapter, $index + 1, $position + 1)];
            }
        }

        return $rows;
    }

    /**
     * Pass on only the named fields of a remote record.
     */
    private static function fields(array $row, array $names): array
    {
        return array_intersect_key($row, array_flip($names));
    }

    /**
     * Load new issues of a linked document or stop the automatic import. Connecting needs a key from the portal.
     */
    private function updateSource(array $args): array
    {
        $doc = $this->fetchTable('Documents')->find()->where([
            'project_id' => $this->project->id, 'id' => $args['document_id'], 'source_link IS NOT' => null,
        ])->firstOrFail();
        $this->requireActive($doc->stage);
        if (!$this->role->managesFiles()) {
            throw new ForbiddenException();
        }
        $links = $this->fetchTable('SourceLinks');
        $link = $links->get($doc->source_link);
        $result = ['document_id' => $doc->id, 'operation' => $args['operation']];
        if ($args['operation'] === 'pause') {
            $links->updateAll(['active' => false], ['id' => $link->id]);

            return $result;
        }
        if (!$link->active) {
            throw new StorageException(__('Samodejni uvoz je ustavljen.'));
        }
        (new LinkedDocuments($doc->source_type))->synchronize($link);

        return $result + [
            'previous' => $doc->latest, 'latest' => $this->fetchTable('Documents')->get($doc->id)->latest,
        ];
    }

    /**
     * Show the import state and the public address to project managers only.
     */
    private function managedDetails(EntityInterface $doc): array
    {
        if (!$this->role->managesFiles()) {
            return [];
        }
        if ($doc->source_link) {
            $link = $this->fetchTable('SourceLinks')->find()->where(['id' => $doc->source_link])->first();

            return ['source' => ['type' => $doc->source_type] + ($link?->extract(['active', 'synced']) ?? [])];
        }

        return ['public_link' => $this->publicUrl($doc)];
    }

    /**
     * Never show an address before the link exists, because a preview discards it.
     */
    private function publicLink(array $args): array
    {
        $r = $this->readableRevision($args['revision_id']);
        $this->changePublicLink($r, $args['operation'], $this->preview);
        $result = ['document_id' => $r->document_id, 'number' => $r->number, 'operation' => $args['operation']];

        return $this->preview ? $result : $result + [
            'public_link' => $this->publicUrl($this->fetchTable('Documents')->get($r->document_id)),
        ];
    }

    /**
     * Build the same address as the document page.
     */
    private function publicUrl(EntityInterface $doc): ?string
    {
        $token = DocumentsTable::publicToken($doc);

        return $token === null ? null : Router::url([
            'controller' => 'Links', 'action' => 'download', $doc->id, $token,
        ], true);
    }
}
