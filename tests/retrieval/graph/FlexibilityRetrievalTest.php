<?php

declare(strict_types=1);

namespace KnowKit\Tests\Retrieval\Graph;

require_once dirname(__DIR__, 2) . '/semantic/hybrid/bootstrap.php';

use KnowKit\Application\Retrieval\Fusion\{HybridSearch, LayeredRetriever, ReciprocalRankFusion};
use KnowKit\Application\Retrieval\Selection\{BoundedSelector, Selections};
use KnowKit\Domain as D;
use KnowKit\Domain\Access\PolicyContext;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\Layers\{
    DeliveryMode,
    DisclosureMode,
    LayerBacking,
    LayerBudgetPolicy,
    LayerId,
    LayerNode,
    MergeStrategy,
    ResolutionTier,
    ResolvedLayerStack,
    TrustTier,
};
use KnowKit\Port\{
    CandidateRetriever,
    EvidenceDiversifier,
    LexicalIndex,
    MultiCorpusRankFuser,
    ReferenceSelector,
};
use KnowKit\Tests\Contract\Ports\PortFixture;
use KnowKit\Tests\Retrieval\Selection\Fixture as SelectionFixture;
use KnowKit\Tests\Semantic\Hybrid\Fixture as HybridFixture;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('retrieval:graph')]
final class FlexibilityRetrievalTest extends TestCase
{
    public function testCustomCandidateRetrieverAndReferenceSelectorInSelections(): void
    {
        $host = new SelectionFixture();
        $retrieverCalls = 0;
        $selectorCalls = 0;

        $customRetriever = new class ($host, $retrieverCalls) implements CandidateRetriever {
            public function __construct(private SelectionFixture $host, private int &$calls) {}

            public function retrieve(
                PolicyContext $context,
                D\AuthorizedSearchScope $scope,
                D\SelectionInventory $inventory,
                D\QueryBinding $query,
                int $topK,
            ): D\CandidateList {
                ++$this->calls;
                return $this->host->search($scope, $query->normalized, $topK);
            }
        };

        $delegate = new BoundedSelector();
        $customSelector = new class ($delegate, $selectorCalls) implements ReferenceSelector {
            public function __construct(private BoundedSelector $delegate, private int &$calls) {}

            public function choose(
                D\AuthorizedSearchScope $scope,
                array $candidates,
                D\SelectionInventory $inventory,
                D\SelectionLimits $limits,
            ): D\SelectedReferences {
                ++$this->calls;
                return $this->delegate->choose($scope, $candidates, $inventory, $limits);
            }
        };

        $selections = new Selections(
            $host->checks(),
            $host,
            $host,
            $host->store,
            $customSelector,
            $host,
            $host,
            PortFixture::validator(),
            null,
            $customRetriever,
        );

        $outcome = $host->retrieve(service: $selections);
        self::assertSame(D\Outcome::Success, $outcome->result->outcome);
        self::assertSame(1, $retrieverCalls);
        self::assertSame(1, $selectorCalls);
    }

    public function testCustomReferenceSelectorCannotForgeRefOutsideCandidatePool(): void
    {
        $host = new SelectionFixture();
        $forgedSelector = new class () implements ReferenceSelector {
            public function choose(
                D\AuthorizedSearchScope $scope,
                array $candidates,
                D\SelectionInventory $inventory,
                D\SelectionLimits $limits,
            ): D\SelectedReferences {
                $existing = $candidates[0]->ref;
                $forgedRef = new D\ChunkRef(
                    $existing->revisionRef,
                    $existing->chunkSetId,
                    new D\ChunkId(SelectionFixture::id(999)),
                    $existing->chunkDigest,
                );

                return new D\SelectedReferences([$forgedRef], [], []);
            }
        };

        $selections = new Selections(
            $host->checks(),
            $host,
            $host,
            $host->store,
            $forgedSelector,
            $host,
            $host,
            PortFixture::validator(),
        );

        $outcome = $host->retrieve(service: $selections);
        self::assertSame(D\Outcome::Incompatible, $outcome->result->outcome);
        self::assertSame('adapter_contract_violation', $outcome->result->errorCode);
    }

    public function testFusionPolicyWeightsAndEvidenceDiversifierInHybridSearch(): void
    {
        $f = new HybridFixture();
        // Lexical ranks 'allowed' #1, 'tie' #2; Vector ranks 'tie' #1, 'allowed' #2.
        $f->host->candidates = [$f->hit('allowed', 1), $f->hit('tie', 2)];
        $f->vectorCandidates = [$f->hit('tie', 1), $f->hit('allowed', 2)];

        // Heavy lexical weight -> 'allowed' wins cleanly.
        $lexicalHeavy = new HybridSearch(
            lexical: $f->host,
            fusion: new ReciprocalRankFusion(),
            vector: $f,
            rerank: $f->reranker(),
            fusionPolicy: new D\FusionPolicy(rrfK: 10, lexicalWeightBps: 9000, vectorWeightBps: 1000),
        );
        $resLex = $f->run(service: $lexicalHeavy);
        self::assertSame(D\Outcome::Success, $resLex->outcome);
        self::assertNotNull($resLex->data);
        self::assertSame($f->hit('allowed')->ref->chunkId->value, $resLex->data->candidates[0]->ref->chunkId->value);

        // Heavy vector weight -> 'tie' wins cleanly.
        $vectorHeavy = new HybridSearch(
            lexical: $f->host,
            fusion: new ReciprocalRankFusion(),
            vector: $f,
            rerank: $f->reranker(),
            fusionPolicy: new D\FusionPolicy(rrfK: 10, lexicalWeightBps: 1000, vectorWeightBps: 9000),
        );
        $resVec = $f->run(service: $vectorHeavy);
        self::assertSame(D\Outcome::Success, $resVec->outcome);
        self::assertNotNull($resVec->data);
        self::assertSame($f->hit('tie')->ref->chunkId->value, $resVec->data->candidates[0]->ref->chunkId->value);

        // Valid EvidenceDiversifier reorders/filters within authorized candidate pool.
        $diversifier = new class () implements EvidenceDiversifier {
            public function diversify(D\SearchCorpus $corpus, D\CandidateList $fused, D\QueryBinding $query): D\CandidateList
            {
                $reversed = array_reverse($fused->candidates);
                $rebuilt = [];
                foreach ($reversed as $index => $candidate) {
                    $rebuilt[] = new D\Candidate($candidate->ref, $index + 1, $candidate->score);
                }

                return new D\CandidateList($fused->scope, $rebuilt);
            }
        };

        $withDiversifier = new HybridSearch(
            lexical: $f->host,
            fusion: new ReciprocalRankFusion(),
            vector: $f,
            rerank: $f->reranker(),
            fusionPolicy: new D\FusionPolicy(rrfK: 10, lexicalWeightBps: 9000, vectorWeightBps: 1000),
            diversifier: $diversifier,
        );
        $resDiv = $f->run(service: $withDiversifier);
        self::assertSame(D\Outcome::Success, $resDiv->outcome);
        self::assertNotNull($resDiv->data);
        self::assertSame($f->hit('tie')->ref->chunkId->value, $resDiv->data->candidates[0]->ref->chunkId->value);

        // Forging EvidenceDiversifier is rejected fail-closed by CandidateSubset verification!
        $forgingDiversifier = new class () implements EvidenceDiversifier {
            public function diversify(D\SearchCorpus $corpus, D\CandidateList $fused, D\QueryBinding $query): D\CandidateList
            {
                $first = $fused->candidates[0]->ref;
                $forged = new D\ChunkRef(
                    $first->revisionRef,
                    $first->chunkSetId,
                    new D\ChunkId(SelectionFixture::id(998)),
                    $first->chunkDigest,
                );

                return new D\CandidateList($fused->scope, [new D\Candidate($forged, 1, 1.0)]);
            }
        };

        $withForger = new HybridSearch(
            lexical: $f->host,
            fusion: new ReciprocalRankFusion(),
            vector: $f,
            rerank: $f->reranker(),
            diversifier: $forgingDiversifier,
        );
        $resForged = $f->run(service: $withForger);
        self::assertSame(D\Outcome::Incompatible, $resForged->outcome);
    }

    public function testFusionPolicyRejectsOutOfBoundsWeightsAndK(): void
    {
        foreach ([
            [0, 10000, 10000],
            [100001, 10000, 10000],
            [60, 0, 10000],
            [60, 10001, 10000],
            [60, 10000, 0],
            [60, 10000, 10001],
        ] as [$k, $lex, $vec]) {
            try {
                new D\FusionPolicy($k, $lex, $vec);
                self::fail("Expected InvalidArgumentException for ($k, $lex, $vec)");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testLayeredRetrieverDelegatesToMultiCorpusRankFuserAndVerifiesDiversifier(): void
    {
        $f = new HybridFixture();
        $allowedHit = $f->hit('allowed', 1);
        $tieHit = $f->hit('tie', 2);

        $lexical = new class ($allowedHit, $tieHit) implements LexicalIndex {
            public function __construct(private D\Candidate $a, private D\Candidate $b) {}
            public function index(D\GenerationId $generationId, D\ChunkSet $chunkSet): D\IndexReceipt { throw new \LogicException('Unused'); }
            public function search(D\AuthorizedSearchScope $scope, D\Query $query, int $k): D\CandidateList
            {
                return new D\CandidateList($scope, [$this->a, $this->b]);
            }
        };

        $fuserCalls = 0;
        $delegate = new ReciprocalRankFusion(defaultK: 20);
        $spyFuser = new class ($delegate, $fuserCalls) implements MultiCorpusRankFuser {
            public function __construct(private ReciprocalRankFusion $delegate, private int &$calls) {}

            public function fuse(D\SearchCorpus $corpus, array $rankings, int $k = 60): D\CandidateList
            {
                return $this->delegate->fuse($corpus, $rankings, $k);
            }

            public function fuseWeighted(D\SearchCorpus $corpus, array $rankings, int $k = 60): D\CandidateList
            {
                return $this->delegate->fuseWeighted($corpus, $rankings, $k);
            }

            public function fuseAcrossCorpora(D\SearchCorpus $primaryCorpus, array $entries, int $k = 60): D\CandidateList
            {
                ++$this->calls;
                return $this->delegate->fuseAcrossCorpora($primaryCorpus, $entries, $k);
            }
        };

        $diversifierCalls = 0;
        $validDiversifier = new class ($diversifierCalls) implements EvidenceDiversifier {
            public function __construct(private int &$calls) {}
            public function diversify(D\SearchCorpus $corpus, D\CandidateList $fused, D\QueryBinding $query): D\CandidateList
            {
                ++$this->calls;
                return new D\CandidateList($fused->scope, [$fused->candidates[1], $fused->candidates[0]]);
            }
        };

        $scope = $f->lexical->scope;
        $snapshotRef = new D\SnapshotRef(
            $scope->tenantId,
            $scope->kbId,
            $scope->snapshotId,
            $f->lexical->inventory->manifest->digest,
        );
        // Two hybrid layers with distinct scopes trigger multi-corpus fusion via MultiCorpusRankFuser::fuseAcrossCorpora!
        $secondVersions = array_values(array_filter(
            $scope->allowedSourceVersionIds,
            static fn (D\SourceVersionId $id): bool => !$id->equals($f->hit('exact')->ref->revisionRef->sourceRef->sourceVersionId),
        ));
        $secondScope = D\AuthorizedSearchScope::materialize(
            $f->host->identity->scope,
            new D\QueryGrant(new JsonObject([
                'allowedCollectionIds' => [],
                'allowedSourceVersionIds' => array_map(static fn (D\SourceVersionId $id): string => $id->value, $secondVersions),
                'grantEpoch' => '0',
                'policyBindingDigest' => $scope->policyBindingDigest->value,
                'expiresAt' => $f->host->now->plusSeconds(60)->value,
            ]), PortFixture::validator()),
            $f->lexical->inventory->snapshot,
            $f->lexical->inventory->generationId(),
            $secondVersions,
            $f->host->now,
        );
        $secondCorpus = new D\SearchCorpus($secondScope, $f->lexical->inventory);

        $stack = new ResolvedLayerStack(
            tenantId: $scope->tenantId,
            stackId: new D\Ulid(SelectionFixture::id(900)),
            nodes: [
                new LayerNode(
                    layerId: new LayerId('evidence.layer1'),
                    dependsOnLayerIds: [],
                    trustTier: TrustTier::CuratedReference,
                    deliveryMode: DeliveryMode::HybridRetrievable,
                    mergeStrategy: MergeStrategy::WeightedMix,
                    disclosureMode: DisclosureMode::SummaryOnly,
                    lockedKeys: [],
                    ruleValues: new JsonObject([]),
                    denySelectors: [],
                    budget: new LayerBudgetPolicy(100, 2000, 8192, 3000, ResolutionTier::R1Digest, ResolutionTier::R0Outline),
                    backing: LayerBacking::snapshot($snapshotRef),
                ),
                new LayerNode(
                    layerId: new LayerId('evidence.layer2'),
                    dependsOnLayerIds: [],
                    trustTier: TrustTier::CuratedReference,
                    deliveryMode: DeliveryMode::HybridRetrievable,
                    mergeStrategy: MergeStrategy::WeightedMix,
                    disclosureMode: DisclosureMode::SummaryOnly,
                    lockedKeys: [],
                    ruleValues: new JsonObject([]),
                    denySelectors: [],
                    budget: new LayerBudgetPolicy(100, 2000, 8192, 7000, ResolutionTier::R1Digest, ResolutionTier::R0Outline),
                    backing: LayerBacking::catalogMount(
                        new D\Ulid(SelectionFixture::id(902)),
                        new D\TenantId(SelectionFixture::id(903)),
                        new D\Sha256(str_repeat('b', 64)),
                    ),
                ),
            ],
            lockedKeyOwners: [],
            effectiveDenySelectors: [],
            staticPrefixDigest: new D\Fingerprint(str_repeat('1', 64)),
            sessionPrefixDigest: new D\Fingerprint(str_repeat('2', 64)),
            stackDigest: new D\Fingerprint(str_repeat('3', 64)),
        );

        $resolver = static fn (LayerNode $node): D\SearchCorpus =>
            $node->layerId->value === 'evidence.layer1' ? $f->lexical : $secondCorpus;

        $retriever = new LayeredRetriever(
            lexical: $lexical,
            fusion: $spyFuser,
            corpusResolver: $resolver,
            fusionPolicy: new D\FusionPolicy(rrfK: 20, lexicalWeightBps: 8000, vectorWeightBps: 2000),
            diversifier: $validDiversifier,
        );

        $result = $retriever->search($f->host->context(), $stack, $f->query(new D\SearchProfile()), 10);
        self::assertSame(D\Outcome::Success, $result->outcome);
        self::assertSame(1, $fuserCalls, 'LayeredRetriever must delegate multi-corpus fusion to MultiCorpusRankFuser');
        self::assertSame(1, $diversifierCalls);
        self::assertNotNull($result->data);
        self::assertSame($tieHit->ref->chunkId->value, $result->data->candidates[0]->ref->chunkId->value);

        // Forging diversifier in LayeredRetriever must fail closed.
        $forger = new class () implements EvidenceDiversifier {
            public function diversify(D\SearchCorpus $corpus, D\CandidateList $fused, D\QueryBinding $query): D\CandidateList
            {
                $r = $fused->candidates[0]->ref;
                $fake = new D\ChunkRef($r->revisionRef, $r->chunkSetId, new D\ChunkId(SelectionFixture::id(997)), $r->chunkDigest);
                return new D\CandidateList($fused->scope, [new D\Candidate($fake, 1, 1.0)]);
            }
        };
        $retrieverForged = new LayeredRetriever(
            lexical: $lexical,
            fusion: $spyFuser,
            corpusResolver: $resolver,
            diversifier: $forger,
        );
        $forgedRes = $retrieverForged->search($f->host->context(), $stack, $f->query(new D\SearchProfile()), 10);
        self::assertSame(D\Outcome::Incompatible, $forgedRes->outcome);
    }
}
