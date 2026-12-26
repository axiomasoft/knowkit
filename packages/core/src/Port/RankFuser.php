<?php
declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\{Candidate, CandidateList, SearchCorpus, WeightedRanking};

/** Deterministic rank fusion strategy over verified candidate lists. */
interface RankFuser
{
    /** @param list<list<Candidate>> $rankings */
    public function fuse(SearchCorpus $corpus, array $rankings): CandidateList;

    /** @param list<WeightedRanking> $weightedRankings */
    public function fuseWeighted(SearchCorpus $corpus, array $weightedRankings, int $k = 60): CandidateList;
}
