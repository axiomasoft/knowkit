<?php

declare(strict_types=1);

namespace KnowKit\Application\Retrieval\Fusion;

use KnowKit\Application\Access\AccessContext;
use KnowKit\Domain as D;
use KnowKit\Domain\Layers\{DeliveryMode, DenySelectorMatcher, LayerNode, ResolvedLayerStack};
use KnowKit\Port\{LexicalIndex, RankFuser, VectorIndex};

/**
 * Layer-aware retrieval across hybrid_retrievable layers (snapshot and catalog_mount).
 * Enforces stack effectiveDenySelectors on AuthorizedSearchScope BEFORE backend queries,
 * then fuses per-layer rankings using each layer's budget.weightBps via fuseWeighted().
 */
final readonly class LayeredRetriever
{
    /**
     * @param \Closure(LayerNode, list<D\LocalId>): ?D\SearchCorpus $corpusResolver
     */
    public function __construct(
        private LexicalIndex $lexical,
        private RankFuser $fusion,
        private \Closure $corpusResolver,
        private ?VectorIndex $vector = null,
        private ?D\EmbeddingSpace $vectorSpace = null,
    ) {}

    /** @return D\Result<D\CandidateList> */
    public function search(
        AccessContext $context,
        ResolvedLayerStack $stack,
        D\QueryBinding $query,
        int $topK = 64,
    ): D\Result {
        try {
            $context->assertCurrent();
            if ($topK < 1 || $topK > 512) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'profile_invalid');
            }
            if (!$stack->tenantId->equals($context->scope()->tenantId)) {
                throw new D\DomainFailure(D\Outcome::Denied, 'scope_mismatch');
            }

            $denyLookup = DenySelectorMatcher::buildLookup($stack->effectiveDenySelectors);
            $weightedRankings = [];
            $primaryCorpus = null;
            $multiCorpus = false;

            foreach ($stack->nodes as $node) {
                if ($node->deliveryMode !== DeliveryMode::HybridRetrievable) {
                    continue;
                }
                if ($node->backing->kind !== 'snapshot' && $node->backing->kind !== 'catalog_mount') {
                    continue;
                }

                $corpus = ($this->corpusResolver)($node, $stack->effectiveDenySelectors);
                if ($corpus === null) {
                    continue;
                }

                $corpus->assertBinding($context->scope());
                $this->assertScopeExcludesDenied($corpus, $denyLookup);
                if ($primaryCorpus === null) {
                    $primaryCorpus = $corpus;
                } elseif (!$primaryCorpus->scope->equals($corpus->scope)) {
                    $multiCorpus = true;
                }

                $lexicalHits = $this->lexical->search($corpus->scope, $query->original, $topK);
                $corpus->assertList($lexicalHits, $topK);
                $lexicalMatches = $this->filterCandidates($lexicalHits->candidates, $denyLookup);
                if ($lexicalMatches !== []) {
                    $weightedRankings[] = ['corpus' => $corpus, 'ranking' => new D\WeightedRanking($lexicalMatches, $node->budget->weightBps)];
                }

                if ($this->vector !== null && $this->vectorSpace !== null) {
                    $vectorHits = $this->vector->search($corpus->scope, $query->original, $topK, $this->vectorSpace);
                    $corpus->assertList($vectorHits, $topK);
                    $vectorMatches = $this->filterCandidates($vectorHits->candidates, $denyLookup);
                    if ($vectorMatches !== []) {
                        $weightedRankings[] = ['corpus' => $corpus, 'ranking' => new D\WeightedRanking($vectorMatches, $node->budget->weightBps)];
                    }
                }
            }

            $context->assertCurrent();
            if ($primaryCorpus === null || $weightedRankings === []) {
                return D\Result::empty('layered-v1');
            }

            $fused = $multiCorpus
                ? $this->fuseAcrossCorpora($primaryCorpus, $weightedRankings)
                : $this->fusion->fuseWeighted($primaryCorpus, array_column($weightedRankings, 'ranking'));
            if ($fused->candidates === []) {
                return D\Result::empty('layered-v1');
            }

            return D\Result::success($fused, false, 'layered-v1');
        } catch (D\DomainFailure $failure) {
            return D\Result::failure($failure);
        } catch (\Throwable) {
            return D\Result::failure(new D\DomainFailure(D\Outcome::Unavailable, 'retrieval_unavailable'));
        }
    }

    /**
     * Validate each ranking against its owning layer SearchCorpus before weighted RRF fusion,
     * avoiding false scope/manifest rejections across mounted or multi-snapshot layers.
     *
     * @param list<array{corpus: D\SearchCorpus, ranking: D\WeightedRanking}> $entries
     */
    private function fuseAcrossCorpora(D\SearchCorpus $primaryCorpus, array $entries, int $k = 60): D\CandidateList
    {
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
            D\ValueGuard::objects($weighted->candidates, D\Candidate::class, 512);
            $unique = [];
            foreach ($weighted->candidates as $candidate) {
                $corpus->scope->assertCandidate($candidate->ref);
                $corpus->inventory->manifest->assertCandidate($candidate->ref);
                $id = $candidate->ref->chunkId->value;
                if (isset($refs[$id]) && !$refs[$id]->equals($candidate->ref)) {
                    throw new D\DomainFailure(D\Outcome::Incompatible, 'candidate_not_in_manifest');
                }
                if (!isset($unique[$id]) || $candidate->rank < $unique[$id]->rank) {
                    $unique[$id] = $candidate;
                }
            }
            foreach ($unique as $id => $candidate) {
                $contributions[$id][] = [$weighted->weightBps, $candidate->rank];
                $refs[$id] = $candidate->ref;
                $units[$id] ??= $corpus->inventory->unit($candidate->ref);
            }
        }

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

    /** @param array<string, true> $denyLookup */
    private function assertScopeExcludesDenied(D\SearchCorpus $corpus, array $denyLookup): void
    {
        if ($denyLookup === []) {
            return;
        }
        /** @var array<string, true> $allowedVersions */
        $allowedVersions = [];
        foreach ($corpus->scope->allowedSourceVersionIds as $versionId) {
            if (
                isset($denyLookup[$versionId->value])
                || isset($denyLookup['source_version:' . $versionId->value])
                || isset($denyLookup['version:' . $versionId->value])
            ) {
                throw new D\DomainFailure(D\Outcome::Denied, 'scope_mismatch');
            }
            $allowedVersions[$versionId->value] = true;
        }

        $members = $corpus->inventory->manifest->manifest->toWire()->get('members');
        if (!is_array($members)) {
            return;
        }
        foreach ($members as $member) {
            if (!$member instanceof D\Contract\JsonObject) {
                continue;
            }
            $sourceVersionId = (string) $member->get('sourceVersionId');
            if (!isset($allowedVersions[$sourceVersionId])) {
                continue;
            }
            if (DenySelectorMatcher::isMemberDenied(
                (string) $member->get('sourceId'),
                $sourceVersionId,
                (string) $member->get('documentRevisionId'),
                (string) $member->get('chunkSetId'),
                $denyLookup,
            )) {
                throw new D\DomainFailure(D\Outcome::Denied, 'scope_mismatch');
            }
        }
    }

    /**
     * @param list<D\Candidate> $candidates
     * @param array<string, true> $denyLookup
     * @return list<D\Candidate>
     */
    private function filterCandidates(array $candidates, array $denyLookup): array
    {
        $filtered = [];
        $rank = 1;
        foreach ($candidates as $candidate) {
            if ($candidate->score !== null && $candidate->score <= 0) {
                continue;
            }
            if (DenySelectorMatcher::isDenied($candidate->ref, $denyLookup)) {
                continue;
            }
            $filtered[] = new D\Candidate($candidate->ref, $rank, $candidate->score);
            $rank++;
        }

        return $filtered;
    }
}
