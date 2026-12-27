<?php

declare(strict_types=1);

namespace KnowKit\Application\Retrieval\Fusion;

use KnowKit\Application\Access\AccessContext;
use KnowKit\Application\Retrieval\Rerank\ConstrainedRerank;
use KnowKit\Domain as D;
use KnowKit\Domain\Layers\{DeliveryMode, DenySelectorMatcher, LayerNode, ResolvedLayerStack};
use KnowKit\Port\{EvidenceDiversifier, LexicalIndex, MultiCorpusRankFuser, RankFuser, VectorIndex};

/**
 * Layer-aware retrieval across hybrid_retrievable layers (snapshot and catalog_mount).
 * Enforces stack effectiveDenySelectors on AuthorizedSearchScope BEFORE backend queries,
 * then fuses per-layer rankings using each layer's budget.weightBps via MultiCorpusRankFuser / RankFuser.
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
        private ?D\FusionPolicy $fusionPolicy = null,
        private ?ConstrainedRerank $rerank = null,
        private ?EvidenceDiversifier $diversifier = null,
    ) {}

    /** @return D\Result<D\CandidateList> */
    public function search(
        AccessContext $context,
        ResolvedLayerStack $stack,
        D\QueryBinding $query,
        int $topK = 64,
        ?D\RerankProfile $rerankProfile = null,
        ?\Closure $currentBinding = null,
    ): D\Result {
        try {
            $context->assertCurrent();
            if ($topK < 1 || $topK > 512) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'profile_invalid');
            }
            if (!$stack->tenantId->equals($context->scope()->tenantId)) {
                throw new D\DomainFailure(D\Outcome::Denied, 'scope_mismatch');
            }

            $fusionPolicy = $this->fusionPolicy ?? new D\FusionPolicy();
            $denyLookup = DenySelectorMatcher::buildLookup($stack->effectiveDenySelectors);
            /** @var list<array{corpus: D\SearchCorpus, ranking: D\WeightedRanking}> $weightedRankings */
            $weightedRankings = [];
            /** @var array<string, D\SearchCorpus> $corporaByChunkId */
            $corporaByChunkId = [];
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
                    $lexicalWeight = max(1, intdiv($node->budget->weightBps * $fusionPolicy->lexicalWeightBps, 10000));
                    $weightedRankings[] = ['corpus' => $corpus, 'ranking' => new D\WeightedRanking($lexicalMatches, $lexicalWeight)];
                    foreach ($lexicalMatches as $match) {
                        $corporaByChunkId[$match->ref->chunkId->value] = $corpus;
                    }
                }

                if ($this->vector !== null && $this->vectorSpace !== null) {
                    $vectorHits = $this->vector->search($corpus->scope, $query->original, $topK, $this->vectorSpace);
                    $corpus->assertList($vectorHits, $topK);
                    $vectorMatches = $this->filterCandidates($vectorHits->candidates, $denyLookup);
                    if ($vectorMatches !== []) {
                        $vectorWeight = max(1, intdiv($node->budget->weightBps * $fusionPolicy->vectorWeightBps, 10000));
                        $weightedRankings[] = ['corpus' => $corpus, 'ranking' => new D\WeightedRanking($vectorMatches, $vectorWeight)];
                        foreach ($vectorMatches as $match) {
                            $corporaByChunkId[$match->ref->chunkId->value] = $corpus;
                        }
                    }
                }
            }

            $context->assertCurrent();
            if ($primaryCorpus === null || $weightedRankings === []) {
                return D\Result::empty('layered-v1');
            }

            if ($multiCorpus) {
                $fuser = $this->fusion instanceof MultiCorpusRankFuser
                    ? $this->fusion
                    : new ReciprocalRankFusion($fusionPolicy->rrfK);
                $fused = $fuser->fuseAcrossCorpora($primaryCorpus, $weightedRankings, $fusionPolicy->rrfK);
                $this->assertFusedIntegrity($primaryCorpus, $weightedRankings, $fused);
            } else {
                $fused = $this->fusion->fuseWeighted(
                    $primaryCorpus,
                    array_column($weightedRankings, 'ranking'),
                    $fusionPolicy->rrfK,
                );
                $this->assertFusedIntegrity($primaryCorpus, $weightedRankings, $fused);
            }

            if ($rerankProfile !== null && $fused->candidates !== []) {
                $rerank = $this->rerank ?? throw new D\DomainFailure(D\Outcome::Unavailable, 'rerank_unavailable');
                if ($currentBinding === null) {
                    throw new D\DomainFailure(D\Outcome::Incompatible, 'policy_binding_required');
                }
                $fused = $multiCorpus
                    ? $rerank->applyMultiCorpus($context, $corporaByChunkId, $fused, $query, $rerankProfile, $currentBinding)
                    : $rerank->apply($context, $primaryCorpus, $fused, $query, $rerankProfile, $currentBinding);
            }

            if ($this->diversifier !== null && $fused->candidates !== []) {
                $diversified = $this->diversifier->diversify($primaryCorpus, $fused, $query);
                if (!$diversified->scope->equals($fused->scope)) {
                    throw new D\DomainFailure(D\Outcome::Incompatible, 'adapter_contract_violation');
                }
                $subset = new D\CandidateSubset($fused, $diversified->candidates);
                $fused = new D\CandidateList($fused->scope, $subset->candidates);
            }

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
     * Enforce ARCH-RETRIEVAL-INTEGRITY after calling any pluggable RankFuser / MultiCorpusRankFuser.
     *
     * @param list<array{corpus: D\SearchCorpus, ranking: D\WeightedRanking}> $entries
     */
    private function assertFusedIntegrity(
        D\SearchCorpus $primaryCorpus,
        array $entries,
        D\CandidateList $fused,
    ): void {
        $scopes = array_map(static fn (array $entry): D\AuthorizedSearchScope => $entry['corpus']->scope, $entries);
        $expectedScope = count($scopes) > 1
            ? $primaryCorpus->scope->withMergedAllowedVersions($scopes)
            : $primaryCorpus->scope;
        if (!$fused->scope->equals($expectedScope)) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'adapter_contract_violation');
        }

        $allowed = [];
        foreach ($entries as $entry) {
            foreach ($entry['ranking']->candidates as $candidate) {
                $id = $candidate->ref->chunkId->value;
                if (isset($allowed[$id]) && !$allowed[$id]->equals($candidate->ref)) {
                    throw new D\DomainFailure(D\Outcome::Incompatible, 'candidate_not_in_manifest');
                }
                $allowed[$id] = $candidate->ref;
            }
        }

        $seen = [];
        foreach ($fused->candidates as $candidate) {
            $id = $candidate->ref->chunkId->value;
            if (isset($seen[$id]) || !isset($allowed[$id]) || !$allowed[$id]->equals($candidate->ref)) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'adapter_contract_violation');
            }
            $seen[$id] = true;
        }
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
