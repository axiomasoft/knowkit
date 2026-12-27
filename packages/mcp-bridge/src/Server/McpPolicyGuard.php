<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

use KnowKit\Domain\DocumentRevisionId;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Operation;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\ResourceRef;
use KnowKit\Port\AccessPolicy;

/** Centralizes disclosure-mode checks and fail-closed AccessPolicy authorization for MCP handlers. */
final readonly class McpPolicyGuard
{
    public function __construct(
        private ?AccessPolicy $accessPolicy = null,
    ) {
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
            $this->accessPolicy->authorizeQuery($context->scope);
        }
        $receipt = $this->accessPolicy->decide($context->scope, $resource, $operation);
        $receipt->requireAuthorized($context->scope, $operation, $resource);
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
