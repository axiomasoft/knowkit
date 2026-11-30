<?php

declare(strict_types=1);

namespace KnowKit\Contracts;

use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Operation;
use KnowKit\Domain\ResourceRef;
use KnowKit\Domain\Scope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Upstream SPI for current live document-level batch ACL verification before evidence disclosure or citation release.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface EvidenceAclChecker
{
    public function assertPermitted(
        Scope $scope,
        ResourceRef $resource,
        Operation $operation,
        ResolutionTier $tier,
    ): void;

    /**
     * Evaluate a current batch ACL decision for all referenced underlying document/source resources.
     *
     * Implementations MUST return an associative map keyed by `$resource->key()` (`"{kind}:{id}"`)
     * to bool (`true` only when currently permitted). Any resource omitted or mapped to `false`
     * is denied fail-closed.
     *
     * @param non-empty-list<ResourceRef> $resources
     * @return array<string, bool>
     */
    public function decideBatch(
        Scope $scope,
        array $resources,
        Operation $operation,
        ResolutionTier $tier,
    ): array;
}
