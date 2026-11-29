<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

/** Optional dual-narrowing visibility and execution guard for MCP tools. */
interface McpToolAuthorization
{
    public function isPermitted(AuthenticatedMcpContext $context): bool;
}
