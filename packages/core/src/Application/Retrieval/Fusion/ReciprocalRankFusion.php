<?php

declare(strict_types=1);

namespace KnowKit\Application\Retrieval\Fusion;

use KnowKit\Domain as D;
use KnowKit\Port\MultiCorpusRankFuser;

/** Adapted from AgenTools RRF. Explicit ranks replace donor raw-score sorting. */
final readonly class ReciprocalRankFusion implements MultiCorpusRankFuser
{
    public function __construct(
        private int $defaultK = 60,
    ) {
        if ($defaultK < 1) {
            throw new \InvalidArgumentException('k must be positive');
        }
    }

    /** @param list<list<D\Candidate>> $rankings */
    public function fuse(D\SearchCorpus $corpus, array $rankings): D\CandidateList
    {
        $weighted = array_map(
            static fn (array $ranking): D\WeightedRanking => new D\WeightedRanking($ranking, 10000),
            $rankings,
        );

        return $this->fuseWeighted($corpus, $weighted, $this->defaultK);
    }

    /** @param list<D\WeightedRanking> $weightedRankings */
    public function fuseWeighted(D\SearchCorpus $corpus, array $weightedRankings, ?int $k = null): D\CandidateList
    {
        $effectiveK = $k ?? $this->defaultK;
        if ($effectiveK < 1) {
            throw new \InvalidArgumentException('k must be positive');
        }
        D\ValueGuard::objects($weightedRankings, D\WeightedRanking::class, 256);

        /** @var array<string, list<array{int, int}>> $contributions */
        $contributions = [];
        /** @var array<string, D\ChunkRef> $refs */
        $refs = [];
        foreach ($weightedRankings as $weightedRanking) {
            $unique = $this->unique($corpus, $weightedRanking->candidates);
            foreach ($unique as $id => $candidate) {
                $contributions[$id][] = [$weightedRanking->weightBps, $candidate->rank];
                $refs[$id] = $candidate->ref;
            }
        }

        [$ids, $displayScores] = $this->rankContributions($contributions, $effectiveK);

        return $this->withoutOverlap($corpus, $ids, $refs, $displayScores);
    }

    /**
     * Validate each ranking against its owning SearchCorpus before weighted RRF fusion,
     * avoiding false scope/manifest rejections across mounted or multi-snapshot layers.
     *
     * @param list<array{corpus: D\SearchCorpus, ranking: D\WeightedRanking}> $entries
     */
    public function fuseAcrossCorpora(D\SearchCorpus $primaryCorpus, array $entries, ?int $k = null): D\CandidateList
    {
        $effectiveK = $k ?? $this->defaultK;
        if ($effectiveK < 1) {
            throw new \InvalidArgumentException('k must be positive');
        }
        if (count($entries) > 256) {
            throw new \InvalidArgumentException('Too many layer rankings');
        }

        /** @var array<string, list<array{int, int}>> $contributions */
        $contributions = [];
        /** @var array<string, D\ChunkRef> $refs */
        $refs = [];
        /** @var array<string, D\SelectionUnit> $units */
        $units = [];
        /** @var list<D\AuthorizedSearchScope> $scopes */
        $scopes = [];

        foreach ($entries as $entry) {
            $corpus = $entry['corpus'];
            $weighted = $entry['ranking'];
            $scopes[] = $corpus->scope;
            $unique = $this->unique($corpus, $weighted->candidates);
            foreach ($unique as $id => $candidate) {
                if (isset($refs[$id]) && !$refs[$id]->equals($candidate->ref)) {
                    throw new D\DomainFailure(D\Outcome::Incompatible, 'candidate_not_in_manifest');
                }
                $contributions[$id][] = [$weighted->weightBps, $candidate->rank];
                $refs[$id] = $candidate->ref;
                $units[$id] ??= $corpus->inventory->unit($candidate->ref);
            }
        }

        [$ids, $displayScores] = $this->rankContributions($contributions, $effectiveK);

        $selectedUnits = [];
        $result = [];
        foreach ($ids as $id) {
            $unit = $units[$id];
            foreach ($selectedUnits as $selected) {
                if ($unit->overlaps($selected)) {
                    continue 2;
                }
            }
            $selectedUnits[] = $unit;
            $result[] = new D\Candidate($refs[$id], count($result) + 1, $displayScores[$id]);
        }

        return new D\CandidateList($primaryCorpus->scope->withMergedAllowedVersions($scopes), $result);
    }

    /**
     * Exact scaled integer comparison (0 float nondeterminism) with deterministic chunkId tie-break.
     *
     * @param array<string, list<array{int, int}>> $contributions
     * @return array{0: list<string>, 1: array<string, float>}
     */
    private function rankContributions(array $contributions, int $k): array
    {
        $scaledScores = [];
        $displayScores = [];
        foreach ($contributions as $id => $items) {
            usort($items, static fn (array $a, array $b): int => ($a[1] <=> $b[1]) ?: ($a[0] <=> $b[0]));
            $scaled = 0;
            $display = 0.0;
            foreach ($items as [$weightBps, $rank]) {
                $scaled += intdiv($weightBps * 1_000_000_000, $k + $rank);
                $display += ($weightBps / 10000.0) / ($k + $rank);
            }
            $scaledScores[$id] = $scaled;
            $displayScores[$id] = $display;
        }

        $ids = array_keys($scaledScores);
        usort($ids, static fn (string $a, string $b): int => ($scaledScores[$b] <=> $scaledScores[$a]) ?: strcmp($a, $b));

        return [$ids, $displayScores];
    }

    /**
     * @param list<D\Candidate> $ranking
     * @return array<string, D\Candidate>
     */
    private function unique(D\SearchCorpus $corpus, array $ranking): array
    {
        D\ValueGuard::objects($ranking, D\Candidate::class, 512);
        $unique = [];
        foreach ($ranking as $candidate) {
            $corpus->scope->assertCandidate($candidate->ref);
            $corpus->inventory->manifest->assertCandidate($candidate->ref);
            $id = $candidate->ref->chunkId->value;
            if (!isset($unique[$id]) || $candidate->rank < $unique[$id]->rank) {
                $unique[$id] = $candidate;
            }
        }

        return $unique;
    }

    /**
     * @param list<string> $ids
     * @param array<string, D\ChunkRef> $refs
     * @param array<string, float> $scores
     */
    private function withoutOverlap(D\SearchCorpus $corpus, array $ids, array $refs, array $scores): D\CandidateList
    {
        $units = [];
        $result = [];
        foreach ($ids as $id) {
            $unit = $corpus->inventory->unit($refs[$id]);
            foreach ($units as $selected) {
                if ($unit->overlaps($selected)) {
                    continue 2;
                }
            }
            $units[] = $unit;
            $result[] = new D\Candidate($refs[$id], count($result) + 1, $scores[$id]);
        }

        return new D\CandidateList($corpus->scope, $result);
    }
}
