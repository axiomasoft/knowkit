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
 * Upstream SPI for live ACL verification and fragment-level filtering before disclosure release.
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
     * Evaluate live ACL eligibility for an individual disclosed fragment.
     *
     * @param array<string, mixed> $fragment
     */
    public function permitsFragment(
        Scope $scope,
        array $fragment,
        ResolutionTier $tier,
    ): bool;
}
