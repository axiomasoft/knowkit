<?php

declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\Access\PolicyContext;
use KnowKit\Domain\AuthorizedSearchScope;
use KnowKit\Domain\CandidateList;
use KnowKit\Domain\QueryBinding;
use KnowKit\Domain\SelectionInventory;

/**
 * Pluggable candidate retriever returning authorized candidates bound to an exact snapshot inventory.
 * Callers MUST still enforce scope equality, top-k bounds, and reference selection.
 */
interface CandidateRetriever
{
    public function retrieve(
        PolicyContext $policy,
        AuthorizedSearchScope $scope,
        SelectionInventory $inventory,
        QueryBinding $query,
        int $topK,
    ): CandidateList;
}
