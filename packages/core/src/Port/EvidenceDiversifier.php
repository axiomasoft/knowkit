<?php

declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\CandidateList;
use KnowKit\Domain\QueryBinding;
use KnowKit\Domain\SearchCorpus;

/**
 * Optional post-fusion / post-rerank evidence diversifier (e.g. MMR or source-spread).
 * Callers MUST verify output via CandidateSubset (ARCH-RETRIEVAL-INTEGRITY): a diversifier
 * may only filter or reorder already-authorized candidates.
 */
interface EvidenceDiversifier
{
    public function diversify(SearchCorpus $corpus, CandidateList $fused, QueryBinding $query): CandidateList;
}
