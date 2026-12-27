<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server\Tools;

use KnowKit\Bridge\Mcp\Server\AuthenticatedMcpContext;
use KnowKit\Bridge\Mcp\Server\McpBackend;
use KnowKit\Bridge\Mcp\Server\McpPolicyGuard;
use KnowKit\Bridge\Mcp\Server\McpSchemaPatterns;
use KnowKit\Bridge\Mcp\Server\McpTool;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Operation;
use KnowKit\Port\AccessPolicy;
use KnowKit\Port\Clock;

final readonly class NavigateOutlineTool implements McpTool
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
        return 'knowkit.navigate_outline';
    }

    public function description(): string
    {
        return 'Read the R0 structural outline of a document revision.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['revisionId'],
            'properties' => [
                'revisionId' => [
                    'type' => 'string',
                    'pattern' => McpSchemaPatterns::ULID,
                ],
                'maxDepth' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 6,
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 64,
                ],
            ],
        ];
    }

    public function execute(AuthenticatedMcpContext $context, array $arguments): array
    {
        $revisionId = (string) $arguments['revisionId'];
        $maxDepth = isset($arguments['maxDepth']) ? (int) $arguments['maxDepth'] : 4;
        $limit = isset($arguments['limit']) ? (int) $arguments['limit'] : 24;

        $this->policy->assertDisclosureTier($context, ResolutionTier::R0Outline);
        $this->policy->authorizeRevision($context, $revisionId, Operation::Navigate, ResolutionTier::R0Outline);

        return $this->backend->navigateOutline($context, $revisionId, $maxDepth, $limit);
    }
}
