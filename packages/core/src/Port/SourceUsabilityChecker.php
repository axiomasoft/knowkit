<?php
declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\{Scope, SourceVersionId};

/** Authoritative check verifying source versions remain active, non-revoked, and non-tombstoned. */
interface SourceUsabilityChecker
{
    /** @param list<SourceVersionId> $sourceVersionIds */
    public function assertUsable(Scope $scope, array $sourceVersionIds): void;
}
