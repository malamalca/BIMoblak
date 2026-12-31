<?php
declare(strict_types=1);

namespace App\Mcp;

use App\Lib\StorageException;
use App\Mcp\Exception\ToolException;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use stdClass;
use Throwable;

/**
 * Database-only changes use the server's rollback. NAS operations must stop before any external write.
 */
final class CdeTool
{
    private string $title;
    private array $properties;
    private array $required;
    private bool $readOnly;
    private bool $destructive;

    /**
     * Define the tool schema, access requirements and preview mode.
     */
    public function __construct(
        private string $name,
        private string $description,
        array $required,
        array $optional = [],
        bool $write = false,
        bool $external = false,
        private bool $admin = false,
    ) {
        $this->title = str_replace('Cde', 'CDE', ucwords(str_replace('_', ' ', $name)));
        $this->properties = $required + $optional;
        $this->required = array_keys($required);
        $this->readOnly = !$write;
        $this->destructive = $external;
    }

    /**
     * Largest file accepted in one call. Larger files go through the portal or SMB.
     */
    public static function uploadLimit(): int
    {
        return min(
            (int)Configure::read('Cde.maxUploadBytes'),
            (int)Configure::read('Mcp.maxUploadBytes', 20 * 1024 * 1024),
        );
    }

    /**
     * Return the tool identifier used in MCP requests.
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * @inheritDoc
     */
    public function title(): string
    {
        return $this->title;
    }

    /**
     * @inheritDoc
     */
    public function description(): string
    {
        return $this->readOnly ? $this->description : $this->description . ' Writing tool: dry_run is true by '
            . 'default (nothing is stored, the result is only shown); show it to the user and repeat with '
            . 'dry_run=false only after they approve.';
    }

    /**
     * @inheritDoc
     */
    public function inputSchema(): array
    {
        $properties = $this->properties;
        if (!$this->readOnly) {
            $properties['dry_run'] = [
                'type' => 'boolean',
                'default' => true,
                'description' => 'When true (the default) nothing is stored: the tool reports what the call '
                    . 'would do. Repeat with dry_run=false only after the user approved.',
            ];
        }

        return [
            'type' => 'object',
            'properties' => $properties === [] ? new stdClass() : $properties,
            'required' => $this->required,
        ];
    }

    /**
     * @inheritDoc
     */
    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    /**
     * @inheritDoc
     */
    public function isDestructive(): bool
    {
        return $this->destructive;
    }

    /**
     * Return the additional administrator requirement, if any.
     */
    public function requiredRole(): ?string
    {
        return $this->admin ? 'admin' : null;
    }

    /**
     * Validate the entire request before passing it to the transaction or NAS preview.
     *
     * @return list<array<string, string>> MCP content blocks. The first one is the JSON result.
     */
    public function run(array $args, McpContext $context): array
    {
        $user = $context->user();
        if ($this->admin && !$user->isAdmin()) {
            throw new ToolException('CDE access denied.');
        }
        foreach ($this->required as $key) {
            if (!isset($args[$key]) || $args[$key] === '') {
                throw new ToolException("Missing CDE argument $key.");
            }
        }
        $properties = $this->inputSchema()['properties'];
        foreach ($args as $key => $value) {
            $spec = $properties[$key] ?? [];
            $valid = match ($spec['type'] ?? '') {
                'string' => is_string($value) && mb_check_encoding($value, 'UTF-8'),
                'boolean' => is_bool($value),
                'integer' => is_int($value) && $value >= ($spec['minimum'] ?? 0)
                    && $value <= ($spec['maximum'] ?? PHP_INT_MAX),
                'array' => is_array($value) && array_is_list($value),
                'object' => is_array($value) && !array_is_list($value),
                default => false,
            };
            if (!$valid || (isset($spec['enum']) && !in_array($value, $spec['enum'], true))) {
                throw new ToolException("Invalid CDE argument $key.");
            }
        }
        if ($this->destructive && ($args['dry_run'] ?? true)) {
            $context->requireWrite();
            unset($args['dry_run']);
            $preview = $this->execute($args + ['_preview' => true], $context);
            unset($args['base64']);

            return $this->output(['arguments' => $args, 'preview' => $preview], true);
        }

        if ($this->readOnly) {
            return $this->output($this->execute($args, $context), false);
        }
        $context->requireWrite();
        $preview = $args['dry_run'] ?? true;
        unset($args['dry_run']);
        if (!$preview) {
            return $this->output($this->execute($args, $context), false);
        }

        $connection = ConnectionManager::get('default');
        if (!$connection instanceof Connection) {
            throw new ToolException('Database previews require a transactional connection.');
        }
        $connection->begin();
        try {
            return $this->output($this->execute($args, $context), true);
        } finally {
            $connection->rollback();
        }
    }

    /**
     * Encode the result with a preview flag for write operations. A rendered page becomes image content.
     */
    private function output(array $result, bool $preview): array
    {
        $image = $result['image'] ?? null;
        unset($result['image']);
        $data = $this->readOnly ? $result : ['dry_run' => $preview, 'result' => $result];

        $content = [['type' => 'text', 'text' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]];
        if ($image !== null) {
            $content[] = ['type' => 'image', 'data' => base64_encode($image), 'mimeType' => 'image/png'];
        }

        return $content;
    }

    /**
     * Resolve a fresh workspace for every call and keep internal exception details off the wire.
     */
    private function execute(array $args, McpContext $context): array
    {
        try {
            $workspace = new Workspace($context->user(), !$this->readOnly, $args['_preview'] ?? false);
            unset($args['_preview']);

            return $workspace->run($this->name, $args);
        } catch (StorageException $e) {
            throw new ToolException($e->getMessage());
        } catch (ForbiddenException | NotFoundException | RecordNotFoundException) {
            throw new ToolException('CDE item not found or action not permitted.');
        } catch (ToolException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Database errors and transport exceptions may contain internal paths or connection details.
            throw new ToolException('CDE operation failed. Refresh the project before retrying.', 0, $e);
        }
    }
}
