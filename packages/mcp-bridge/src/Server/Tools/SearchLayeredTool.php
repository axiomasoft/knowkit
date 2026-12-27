<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server\Tools;

use KnowKit\Bridge\Mcp\Server\AuthenticatedMcpContext;
use KnowKit\Bridge\Mcp\Server\McpBackend;
use KnowKit\Bridge\Mcp\Server\McpPolicyGuard;
use KnowKit\Bridge\Mcp\Server\McpSchemaPatterns;
use KnowKit\Bridge\Mcp\Server\McpTool;
use KnowKit\Domain\Operation;
use KnowKit\Port\AccessPolicy;
use KnowKit\Port\Clock;

final readonly class SearchLayeredTool implements McpTool
{
    private McpPolicyGuard $policy;

    public function __construct(
        private McpBackend $backend,
        ?AccessPolicy $accessPolicy = null,
        ?Clock $clock = null,
    ) {
        $this->policy = new McpPolicyGuard($accessPolicy, $clock);
    }

    public function name(): string
    {
        return 'knowkit.search_layered';
    }

    public function description(): string
    {
        return 'Search authorized knowledge layers and return an opaque SelectionToken with metadata only.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['query'],
            'properties' => [
                'query' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => 4096,
                ],
                'stackId' => [
                    'type' => 'string',
                    'pattern' => McpSchemaPatterns::ULID,
                ],
                'topK' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 64,
                ],
            ],
        ];
    }

    public function execute(AuthenticatedMcpContext $context, array $arguments): array
    {
        $query = (string) $arguments['query'];
        $stackId = isset($arguments['stackId']) ? (string) $arguments['stackId'] : null;
        $topK = isset($arguments['topK']) ? (int) $arguments['topK'] : 10;

        $this->policy->authorizeKb($context, Operation::Retrieve, authorizeQuery: true);

        $result = $this->backend->searchLayered($context, $query, $stackId, $topK);

        // Enforce ARCH-MCP-BOUNDARY: search_layered returns ONLY selectionToken and safe metadata (0 bytes of chunk text).
        $sanitizedMeta = [];
        foreach ($result['candidatesMeta'] as $meta) {
            unset($meta['text'], $meta['body'], $meta['content'], $meta['verbatim'], $meta['snippet'], $meta['chunkText']);
            $sanitizedMeta[] = $meta;
        }

        return [
            'selectionToken' => $result['selectionToken'],
            'candidatesMeta' => $sanitizedMeta,
        ];
    }
}
