<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server\Tools;

use KnowKit\Bridge\Mcp\Server\AuthenticatedMcpContext;
use KnowKit\Bridge\Mcp\Server\EvidenceDocumentAuthorizer;
use KnowKit\Bridge\Mcp\Server\McpBackend;
use KnowKit\Bridge\Mcp\Server\McpTool;
use KnowKit\Bridge\Mcp\Server\McpValidationException;
use KnowKit\Bridge\Mcp\Server\StatelessMcpServer;
use KnowKit\Contracts\EvidenceAclChecker;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Operation;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\ResourceRef;
use KnowKit\Port\AccessPolicy;

final readonly class DiscloseEvidenceTool implements McpTool
{
    public function __construct(
        private McpBackend $backend,
        private ?AccessPolicy $accessPolicy = null,
        private ?EvidenceAclChecker $aclChecker = null,
    ) {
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

        if (!$context->disclosureMode->allowsTier($tier)) {
            throw new DomainFailure(
                Outcome::Denied,
                $tier === ResolutionTier::R3Verbatim ? 'verbatim_disclosure_forbidden' : 'disclosure_tier_forbidden',
            );
        }

        if ($this->accessPolicy === null) {
            throw new DomainFailure(Outcome::Denied, 'policy_denied');
        }
        $resource = new ResourceRef($context->scope->tenantId, 'knowledge_base', $context->scope->kbId);
        $receipt = $this->accessPolicy->decide(
            $context->scope,
            $resource,
            Operation::Disclose,
        );
        $receipt->requireAuthorized($context->scope, Operation::Disclose, $resource);
        $receipt->requireTier($tier);
        if ($this->aclChecker === null) {
            throw new DomainFailure(Outcome::Denied, 'acl_checker_required');
        }
        $this->aclChecker->assertPermitted($context->scope, $resource, Operation::Disclose, $tier);

        $disclosed = $this->backend->discloseEvidence($context, $selectionToken, $tier, $maxFragments);
        foreach (array_keys($disclosed) as $topLevelKey) {
            if (!in_array((string) $topLevelKey, ['selectionToken', 'tier', 'resultType', 'fragments'], true)) {
                throw new DomainFailure(Outcome::Denied, 'unexpected_evidence_payload');
            }
        }
        if (!isset($disclosed['fragments']) || !is_array($disclosed['fragments']) || !array_is_list($disclosed['fragments'])) {
            throw new DomainFailure(Outcome::Denied, 'invalid_evidence_envelope');
        }
        $response = ['selectionToken' => $selectionToken, 'tier' => $tier->value, 'fragments' => []];
        if (isset($disclosed['resultType'])) {
            if (!in_array($disclosed['resultType'], StatelessMcpServer::MRTR_RESULT_TYPES, true)) {
                throw new McpValidationException('invalid_result_type');
            }
            $response['resultType'] = $disclosed['resultType'];
        }

        /** @var array<int, list<ResourceRef>> $fragmentRefs */
        $fragmentRefs = [];
        /** @var array<string, ResourceRef> $uniqueRefs */
        $uniqueRefs = [];
        foreach ($disclosed['fragments'] as $index => $fragment) {
            if (!is_array($fragment)) {
                continue;
            }
            $refs = EvidenceDocumentAuthorizer::extractDocumentRefs($context->scope, $fragment);
            if ($refs === []) {
                continue;
            }
            $fragmentRefs[$index] = $refs;
            foreach ($refs as $ref) {
                $uniqueRefs[$ref->key()] = $ref;
            }
        }

        if ($uniqueRefs === []) {
            return $response;
        }

        $decisions = EvidenceDocumentAuthorizer::decideBatch(
            $context->scope,
            array_values($uniqueRefs),
            Operation::Disclose,
            $tier,
            $this->accessPolicy,
            $this->aclChecker,
        );

        foreach ($disclosed['fragments'] as $index => $fragment) {
            if (!isset($fragmentRefs[$index]) || !is_array($fragment)) {
                continue;
            }
            $permitted = true;
            foreach ($fragmentRefs[$index] as $ref) {
                if (($decisions[$ref->key()] ?? false) !== true) {
                    $permitted = false;
                    break;
                }
            }
            if ($permitted) {
                $response['fragments'][] = $fragment;
            }
        }

        return $response;
    }
}
