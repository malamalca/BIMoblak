<?php
declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\Exception\ToolException;
use App\Model\Entity\User;

final readonly class McpContext
{
    /**
     * Bind the authenticated account and token scope to this request.
     */
    public function __construct(private User $actor, public string $scope)
    {
    }

    /**
     * Return the account on whose behalf the tool runs.
     */
    public function user(): User
    {
        return $this->actor;
    }

    /**
     * Reject writes made with a read-only token.
     */
    public function requireWrite(): void
    {
        if ($this->scope !== 'write') {
            throw new ToolException('Write scope required.');
        }
    }
}
