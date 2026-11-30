<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server\Tools;

use KnowKit\Bridge\Mcp\Server\AuthenticatedMcpContext;
use KnowKit\Bridge\Mcp\Server\McpBackend;
use KnowKit\Bridge\Mcp\Server\McpTool;
use KnowKit\Bridge\Mcp\Server\McpToolAuthorization;
use KnowKit\Contracts\EvidenceAclChecker;
use KnowKit\Domain\DocumentRevisionId;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Operation;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\ResourceRef;
use KnowKit\Port\AccessPolicy;

final readonly class ReadUnitsTool implements McpTool, McpToolAuthorization
{
    private const ULID_PATTERN = '^[0-7][0-9A-HJKMNP-TV-Z]{25}$';

    public function __construct(
        private McpBackend $backend,
        private ?AccessPolicy $accessPolicy = null,
        private ?EvidenceAclChecker $aclChecker = null,
    ) {
    }

    public function isPermitted(AuthenticatedMcpContext $context): bool
    {
        return $context->disclosureMode->allowsDirectRead();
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
                    'pattern' => self::ULID_PATTERN,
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
        if (!$context->disclosureMode->allowsDirectRead()) {
            throw new DomainFailure(Outcome::Denied, 'verbatim_disclosure_forbidden');
        }

        $revisionId = (string) $arguments['revisionId'];
        /** @var list<string> $unitIds */
        $unitIds = array_values(array_map('strval', (array) $arguments['unitIds']));

        if ($this->accessPolicy === null) {
            throw new DomainFailure(Outcome::Denied, 'policy_denied');
        }
        $resource = new ResourceRef($context->scope->tenantId, 'document_revision', new DocumentRevisionId($revisionId));
        $receipt = $this->accessPolicy->decide(
            $context->scope,
            $resource,
            Operation::Disclose,
        );
        $receipt->requireAuthorized($context->scope, Operation::Disclose, $resource);
        $receipt->requireDirectRead();
        if ($this->aclChecker === null) {
            throw new DomainFailure(Outcome::Denied, 'acl_checker_required');
        }
        $decisions = $this->aclChecker->decideBatch(
            $context->scope,
            [$resource],
            Operation::Disclose,
            ResolutionTier::R3Verbatim,
        );
        if (($decisions[$resource->key()] ?? false) !== true) {
            throw new DomainFailure(Outcome::Denied, 'document_acl_denied');
        }
        $this->aclChecker->assertPermitted($context->scope, $resource, Operation::Disclose, ResolutionTier::R3Verbatim);

        return $this->backend->readUnits($context, $revisionId, $unitIds);
    }
}
