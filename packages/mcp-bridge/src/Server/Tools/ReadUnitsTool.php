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

final readonly class ReadUnitsTool implements McpTool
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
        return 'knowkit.read_units';
    }

    public function description(): string
    {
        return 'Read verbatim source units when DisclosureMode::VerbatimAllowed is active.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['revisionId', 'unitIds'],
            'properties' => [
                'revisionId' => [
                    'type' => 'string',
                    'pattern' => McpSchemaPatterns::ULID,
                ],
                'unitIds' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 16,
                    'items' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 128,
                    ],
                ],
            ],
        ];
    }

    public function execute(AuthenticatedMcpContext $context, array $arguments): array
    {
        $this->policy->assertDirectRead($context);

        $revisionId = (string) $arguments['revisionId'];
        /** @var list<string> $unitIds */
        $unitIds = array_values(array_map('strval', (array) $arguments['unitIds']));

        $this->policy->authorizeRevision($context, $revisionId, Operation::Disclose, requireDirectRead: true);

        return $this->backend->readUnits($context, $revisionId, $unitIds);
    }
}
