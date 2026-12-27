<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

/** Pluggable MCP prompt provider (implementations MUST enforce McpPolicyGuard on every list/get). */
interface McpPromptProvider
{
    /**
     * @return list<array{name: string, description: string, arguments: list<mixed>}>
     */
    public function list(AuthenticatedMcpContext $context): array;

    /**
     * @return array<string, mixed>
     */
    public function get(AuthenticatedMcpContext $context, string $name): array;
}
