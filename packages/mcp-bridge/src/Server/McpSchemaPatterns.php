<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

/** Shared regex patterns for MCP tool input schemas. */
final class McpSchemaPatterns
{
    public const ULID = '^[0-7][0-9A-HJKMNP-TV-Z]{25}$';
}
