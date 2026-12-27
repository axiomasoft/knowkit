<?php

declare(strict_types=1);

namespace KnowKit\Application\Retrieval\Pruning;

use KnowKit\Application\Access\AccessContext;
use KnowKit\Domain\Pruning\PruningPolicy;
use KnowKit\Domain\QueryBinding;
use KnowKit\Domain\ResourceRef;
use KnowKit\Port\ContextPruner;

/**
 * Request-scoped adapter implementing Port\ContextPruner so PolicyCheckedContextPruner
 * plugs directly into CanonicalBuffer without bypassing PolicyChecks::transmit().
 */
final readonly class ScopedPolicyCheckedPruner implements ContextPruner
{
    /**
     * @param \Closure(\KnowKit\Domain\Scope, \KnowKit\Domain\EgressRequest): \KnowKit\Domain\Contract\JsonObject $currentBinding
     * @param list<ResourceRef> $collections
     */
    public function __construct(
        private PolicyCheckedContextPruner $inner,
        private AccessContext $context,
        private \Closure $currentBinding,
        private array $collections = [],
    ) {}

    public function prune(QueryBinding $query, array $units, PruningPolicy $policy): array
    {
        return $this->inner->prune(
            $this->context,
            $query,
            $units,
            $policy,
            $this->currentBinding,
            $this->collections,
        );
    }
}
