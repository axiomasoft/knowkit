<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

/** Pluggable MCP resource provider (implementations MUST enforce McpPolicyGuard on every read/list). */
interface McpResourceProvider
{
    /**
     * @return list<array{uriTemplate: string, name: string, description: string, mimeType: string}>
     */
    public function templates(): array;

    /**
     * @return list<array{uri: string, name: string, mimeType: string, description: string}>
     */
    public function list(AuthenticatedMcpContext $context): array;

    /**
     * @return array{contents: list<array{uri: string, mimeType: string, text: string}>}
     */
    public function read(AuthenticatedMcpContext $context, string $uri): array;
}
