<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

/**
 * Post-authentication MCP request middleware executed strictly AFTER McpScopeAuthenticator::authenticate().
 */
interface McpMiddleware
{
    /**
     * @param array<string, mixed> $params
     * @param \Closure(AuthenticatedMcpContext, string, array<string, mixed>): array<string, mixed> $next
     * @return array<string, mixed>
     */
    public function handle(
        AuthenticatedMcpContext $context,
        string $method,
        array $params,
        \Closure $next,
    ): array;
}
