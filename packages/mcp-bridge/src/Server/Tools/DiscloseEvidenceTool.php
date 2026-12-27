<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server\Tools;

use KnowKit\Bridge\Mcp\Server\AuthenticatedMcpContext;
use KnowKit\Bridge\Mcp\Server\McpBackend;
use KnowKit\Bridge\Mcp\Server\McpPolicyGuard;
use KnowKit\Bridge\Mcp\Server\McpTool;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Operation;
use KnowKit\Port\AccessPolicy;
use KnowKit\Port\Clock;

final readonly class DiscloseEvidenceTool implements McpTool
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
        return 'knowkit.disclose_evidence';
    }

    public function description(): string
    {
        return 'Disclose evidence fragments for a SelectionToken under fresh AccessPolicy and DisclosureMode checks.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['selectionToken'],
            'properties' => [
                'selectionToken' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => 256,
                ],
                'resolutionTier' => [
                    'type' => 'string',
                    'enum' => ['R0', 'R1', 'R2', 'R3'],
                ],
                'maxFragments' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 32,
                ],
            ],
        ];
    }

    public function execute(AuthenticatedMcpContext $context, array $arguments): array
    {
        $selectionToken = (string) $arguments['selectionToken'];
        $tierValue = isset($arguments['resolutionTier']) ? (string) $arguments['resolutionTier'] : ResolutionTier::R2Propositions->value;
        $tier = ResolutionTier::from($tierValue);
        $maxFragments = isset($arguments['maxFragments']) ? (int) $arguments['maxFragments'] : 8;

        $this->policy->assertDisclosureTier($context, $tier);
        $this->policy->authorizeKb($context, Operation::Disclose, $tier);

        return $this->backend->discloseEvidence($context, $selectionToken, $tier, $maxFragments);
    }
}
