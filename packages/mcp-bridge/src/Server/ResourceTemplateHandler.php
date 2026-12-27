<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

use KnowKit\Domain\DocumentRevisionId;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Operation;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\ResourceId;
use KnowKit\Domain\ResourceRef;
use KnowKit\Domain\Ulid;
use KnowKit\Port\AccessPolicy;
use KnowKit\Port\Clock;

final readonly class ResourceTemplateHandler implements McpResourceProvider
{
    private McpPolicyGuard $policy;

    /** @var array<string, McpResourceTemplate> */
    private array $extraTemplates;

    /** @param list<McpResourceTemplate> $extraTemplates */
    public function __construct(
        private McpBackend $backend,
        private ?AccessPolicy $accessPolicy = null,
        private ?Clock $clock = null,
        array $extraTemplates = [],
    ) {
        $this->policy = new McpPolicyGuard($accessPolicy, $clock);
        $indexed = [];
        foreach ($extraTemplates as $template) {
            if (isset($indexed[$template->kind])) {
                throw new \InvalidArgumentException('Duplicate custom MCP resource template kind: ' . $template->kind);
            }
            $indexed[$template->kind] = $template;
        }
        $this->extraTemplates = $indexed;
    }

    public function withTemplate(McpResourceTemplate $template): self
    {
        return new self(
            $this->backend,
            $this->accessPolicy,
            $this->clock,
            [...array_values($this->extraTemplates), $template],
        );
    }

    /**
     * @return list<array{uriTemplate: string, name: string, description: string, mimeType: string}>
     */
    public function templates(): array
    {
        $templates = [
            [
                'uriTemplate' => 'knowkit://{instance}/{kb}/outline/{revision}',
                'name' => 'Document Outline (R0)',
                'description' => 'Structural R0 outline for a document revision.',
                'mimeType' => 'application/json',
            ],
            [
                'uriTemplate' => 'knowkit://{instance}/{kb}/digest/{artifactId}',
                'name' => 'Layer Digest (R1)',
                'description' => 'Compiled R1 digest artifact.',
                'mimeType' => 'application/json',
            ],
            [
                'uriTemplate' => 'knowkit://{instance}/{kb}/citation/{citationId}',
                'name' => 'Citation Verbatim (R3)',
                'description' => 'Verbatim citation payload (requires DisclosureMode::VerbatimAllowed).',
                'mimeType' => 'application/json',
            ],
        ];
        foreach ($this->extraTemplates as $custom) {
            $templates[] = $custom->toDescriptor();
        }

        return $templates;
    }

    /**
     * @return list<array{uri: string, name: string, mimeType: string, description: string}>
     */
    public function list(AuthenticatedMcpContext $context): array
    {
        $this->policy->authorizeKb($context, Operation::Navigate);

        return $this->backend->listResources($context);
    }

    /**
     * @return array{contents: list<array{uri: string, mimeType: string, text: string}>}
     */
    public function read(AuthenticatedMcpContext $context, string $uri): array
    {
        if (preg_match('#^knowkit://([^/]+)/([^/]+)/([^/]+)/([^/]+)$#D', $uri, $matches) !== 1) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_resource_uri');
        }

        [, $instance, $kb, $kind, $id] = $matches;
        if ($instance !== $context->instanceId->value || $kb !== $context->scope->kbId->value) {
            throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
        }

        if (isset($this->extraTemplates[$kind])) {
            return $this->readCustom($context, $this->extraTemplates[$kind], $kb, $id);
        }

        if (!in_array($kind, ['outline', 'digest', 'citation'], true)) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_resource_uri');
        }

        $tier = match ($kind) {
            'outline' => ResolutionTier::R0Outline,
            'digest' => ResolutionTier::R1Digest,
            'citation' => ResolutionTier::R3Verbatim,
        };

        $this->policy->assertDisclosureTier($context, $tier);
        try {
            $resource = match ($kind) {
                'outline' => new ResourceRef($context->scope->tenantId, 'document_revision', new DocumentRevisionId($id)),
                'digest' => new ResourceRef($context->scope->tenantId, 'directive_artifact', new Ulid($id)),
                'citation' => new ResourceRef($context->scope->tenantId, 'resource', new ResourceId($id)),
            };
        } catch (\InvalidArgumentException) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_resource_uri');
        }
        $operation = $kind === 'outline' ? Operation::Navigate : Operation::Disclose;
        $this->policy->authorizeResource($context, $resource, $operation, $tier, requireDirectRead: $kind === 'citation');

        $payload = match ($kind) {
            'outline' => $this->backend->readOutlineResource($context, $kb, $id),
            'digest' => $this->backend->readDigestResource($context, $kb, $id),
            'citation' => $this->backend->readCitationResource($context, $kb, $id),
        };

        return [
            'contents' => [$payload],
        ];
    }

    /**
     * @return array{contents: list<array{uri: string, mimeType: string, text: string}>}
     */
    private function readCustom(
        AuthenticatedMcpContext $context,
        McpResourceTemplate $template,
        string $kb,
        string $id,
    ): array {
        $this->policy->assertDisclosureTier($context, $template->tier);
        try {
            $resource = ($template->resourceFactory)($context, $id);
        } catch (\InvalidArgumentException) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_resource_uri');
        }
        if (!$resource->tenantId->equals($context->scope->tenantId)) {
            throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
        }
        $this->policy->authorizeResource(
            $context,
            $resource,
            $template->operation,
            $template->tier,
            requireDirectRead: $template->requireDirectRead,
        );

        return [
            'contents' => [($template->reader)($context, $kb, $id)],
        ];
    }
}
