<?php

declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\AuthorizedSearchScope;
use KnowKit\Domain\Candidate;
use KnowKit\Domain\SelectedReferences;
use KnowKit\Domain\SelectionInventory;
use KnowKit\Domain\SelectionLimits;

/** Bounded reference selector choosing whole canonical units under selection limits. */
interface ReferenceSelector
{
    /** @param list<Candidate> $candidates */
    public function choose(
        AuthorizedSearchScope $scope,
        array $candidates,
        SelectionInventory $inventory,
        SelectionLimits $limits,
    ): SelectedReferences;
}
