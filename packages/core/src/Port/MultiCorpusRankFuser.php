<?php

declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\CandidateList;
use KnowKit\Domain\SearchCorpus;
use KnowKit\Domain\WeightedRanking;

/** Deterministic weighted rank fusion across multiple distinct layer/mount SearchCorpora. */
interface MultiCorpusRankFuser extends RankFuser
{
    /**
     * @param list<array{corpus: SearchCorpus, ranking: WeightedRanking}> $entries
     */
    public function fuseAcrossCorpora(SearchCorpus $primaryCorpus, array $entries, int $k = 60): CandidateList;
}
