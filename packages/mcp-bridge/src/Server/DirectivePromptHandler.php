<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Layers\DirectiveArtifact;
use KnowKit\Domain\Layers\TrustTier;
use KnowKit\Domain\Operation;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\ResourceRef;
use KnowKit\Domain\ValueGuard;
use KnowKit\Port\AccessPolicy;
use KnowKit\Port\Clock;

final readonly class DirectivePromptHandler implements McpPromptProvider
{
    /** @var list<DirectiveArtifact> */
    private array $directives;

    private McpPolicyGuard $policy;

    /**
     * @param list<DirectiveArtifact> $directives
     * @param (\Closure(AuthenticatedMcpContext): list<DirectiveArtifact>)|null $resolver
     */
    public function __construct(
        array $directives = [],
        ?AccessPolicy $accessPolicy = null,
        ?Clock $clock = null,
        private ?\Closure $resolver = null,
    ) {
        ValueGuard::objects($directives, DirectiveArtifact::class);
        $this->directives = $directives;
        $this->policy = new McpPolicyGuard($accessPolicy, $clock);
    }

    /**
     * Load directives dynamically per authenticated tenant/scope while preserving McpPolicyGuard enforcement.
     *
     * @param \Closure(AuthenticatedMcpContext): list<DirectiveArtifact> $resolver
     */
    public static function fromResolver(
        \Closure $resolver,
        ?AccessPolicy $accessPolicy = null,
        ?Clock $clock = null,
    ): self {
        return new self([], $accessPolicy, $clock, $resolver);
    }

    /**
     * @return list<array{name: string, description: string, arguments: list<mixed>}>
     */
    public function list(AuthenticatedMcpContext $context): array
    {
        $this->policy->authorizeKb($context, Operation::Navigate);

        $prompts = [];
        foreach ($this->directivesFor($context) as $directive) {
            if (!$directive->tenantId->equals($context->scope->tenantId)) {
                continue;
            }
            $prompts[] = [
                'name' => $this->promptName($directive),
                'description' => $directive->title,
                'arguments' => [],
            ];
        }

        return $prompts;
    }

    /**
     * @return array{
     *   description: string,
     *   messages: list<array{role: string, content: array{type: string, text: string}}>,
     *   meta: array{
     *     directiveId: string,
     *     version: int,
     *     artifactDigest: string,
     *     trustTier: string,
     *     lockedRules: array<string, string|int|bool>
     *   }
     * }
     */
    public function get(AuthenticatedMcpContext $context, string $name): array
    {
        $this->policy->authorizeKb($context, Operation::Navigate);

        foreach ($this->directivesFor($context) as $directive) {
            if (!$directive->tenantId->equals($context->scope->tenantId)) {
                continue;
            }
            if ($this->promptName($directive) === $name) {
                $resource = new ResourceRef($context->scope->tenantId, 'directive_artifact', $directive->directiveId);
                $this->policy->authorizeResource($context, $resource, Operation::Disclose);

                /** @var array<string, string|int|bool> $lockedRules */
                $lockedRules = iterator_to_array($directive->lockedRules->getIterator());

                return [
                    'description' => $directive->title,
                    'messages' => [
                        [
                            'role' => 'user',
                            'content' => [
                                'type' => 'text',
                                'text' => $directive->body,
                            ],
                        ],
                    ],
                    'meta' => [
                        'directiveId' => $directive->directiveId->value,
                        'version' => $directive->version,
                        'artifactDigest' => $directive->artifactDigest()->value,
                        'trustTier' => TrustTier::TrustedDirective->value,
                        'lockedRules' => $lockedRules,
                    ],
                ];
            }
        }

        throw new DomainFailure(Outcome::Denied, 'prompt_not_found');
    }

    /** @return list<DirectiveArtifact> */
    private function directivesFor(AuthenticatedMcpContext $context): array
    {
        if ($this->resolver === null) {
            return $this->directives;
        }
        $resolved = ($this->resolver)($context);
        ValueGuard::objects($resolved, DirectiveArtifact::class);

        return $resolved;
    }

    private function promptName(DirectiveArtifact $directive): string
    {
        return 'knowkit.directive.' . $directive->directiveId->value . '.v' . $directive->version;
    }
}
