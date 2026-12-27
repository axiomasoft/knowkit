<?php
declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\{Scope, SourceVersionId};

/** Supplies the host-authorized upper bound of eligible source versions before backend top-k. */
interface EligibilityProvider
{
    /** @return list<SourceVersionId> */
    public function eligibleVersions(Scope $scope): array;
}
