<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

use KnowKit\Application\SystemClock;
use KnowKit\Domain\DocumentRevisionId;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Operation;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\ResourceRef;
use KnowKit\Port\AccessPolicy;
use KnowKit\Port\Clock;

/** Centralizes disclosure-mode checks and fail-closed AccessPolicy authorization for MCP handlers. */
final readonly class McpPolicyGuard
{
    private Clock $clock;

    public function __construct(
        private ?AccessPolicy $accessPolicy = null,
        ?Clock $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
    }

    public function assertDisclosureTier(AuthenticatedMcpContext $context, ResolutionTier $tier): void
    {
        if (!$context->disclosureMode->allowsTier($tier)) {
            throw new DomainFailure(
                Outcome::Denied,
                $tier === ResolutionTier::R3Verbatim ? 'verbatim_disclosure_forbidden' : 'disclosure_tier_forbidden',
            );
        }
    }

    public function assertDirectRead(AuthenticatedMcpContext $context): void
    {
        if (!$context->disclosureMode->allowsDirectRead()) {
            throw new DomainFailure(Outcome::Denied, 'verbatim_disclosure_forbidden');
        }
    }

    public function authorizeResource(
        AuthenticatedMcpContext $context,
        ResourceRef $resource,
        Operation $operation,
        ?ResolutionTier $tier = null,
        bool $requireDirectRead = false,
        bool $authorizeQuery = false,
    ): void {
        if ($this->accessPolicy === null) {
            throw new DomainFailure(Outcome::Denied, 'policy_denied');
        }
        if ($authorizeQuery) {
            $grant = $this->accessPolicy->authorizeQuery($context->scope);
            $grant->requireFresh($context->scope, $this->clock->now());
        }
        $receipt = $this->accessPolicy->decide($context->scope, $resource, $operation);
        $receipt->requireAuthorized($context->scope, $operation, $resource, $this->clock->now());
        if ($tier !== null) {
            $receipt->requireTier($tier);
        }
        if ($requireDirectRead) {
            $receipt->requireDirectRead();
        }
    }

    public function authorizeKb(
        AuthenticatedMcpContext $context,
        Operation $operation,
        ?ResolutionTier $tier = null,
        bool $authorizeQuery = false,
    ): void {
        $resource = new ResourceRef($context->scope->tenantId, 'knowledge_base', $context->scope->kbId);
        $this->authorizeResource($context, $resource, $operation, $tier, false, $authorizeQuery);
    }

    public function authorizeRevision(
        AuthenticatedMcpContext $context,
        string $revisionId,
        Operation $operation,
        ?ResolutionTier $tier = null,
        bool $requireDirectRead = false,
    ): void {
        $resource = new ResourceRef($context->scope->tenantId, 'document_revision', new DocumentRevisionId($revisionId));
        $this->authorizeResource($context, $resource, $operation, $tier, $requireDirectRead);
    }
}
