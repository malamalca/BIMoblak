<?php
declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\Exception\ToolException;
use ArrayObject;
use Cake\Event\Event;
use Cake\Event\EventManager;

final class ToolRegistry
{
    /**
     * Collect tools registered for the current user’s role.
     */
    private function available(McpContext $context): array
    {
        $tools = new ArrayObject();
        EventManager::instance()->dispatch(new Event('App.Mcp.tools', $this, [$tools]));
        $allowed = [];
        foreach ($tools as $tool) {
            if ($tool->requiredRole() && !$context->user()->isAdmin()) {
                continue;
            }
            if ($tool->isReadOnly() || $context->scope === 'write') {
                $allowed[$tool->name()] = $tool;
            }
        }

        return $allowed;
    }

    /**
     * Resolve a permitted tool by its protocol name.
     */
    public function get(string $name, McpContext $context): CdeTool
    {
        return $this->available($context)[$name] ?? throw new ToolException('Tool unavailable.');
    }

    /**
     * Describe available tools for the MCP client.
     */
    public function descriptors(McpContext $context): array
    {
        $result = [];
        foreach ($this->available($context) as $tool) {
            $result[] = [
                'name' => $tool->name(), 'title' => $tool->title(), 'description' => $tool->description(),
                'inputSchema' => $tool->inputSchema(),
                'annotations' => ['readOnlyHint' => $tool->isReadOnly(), 'destructiveHint' => $tool->isDestructive()],
            ];
        }

        return $result;
    }
}
