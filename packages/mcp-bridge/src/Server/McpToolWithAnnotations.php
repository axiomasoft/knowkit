<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

/** Optional MCP tool annotations metadata (readOnlyHint, destructiveHint, idempotentHint, openWorldHint). */
interface McpToolWithAnnotations
{
    /**
     * @return array<string, bool>
     */
    public function annotations(): array;
}
