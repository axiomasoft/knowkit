<?php
declare(strict_types=1);

namespace KnowKit\Application\Runtime;

use KnowKit\Application\Access\{HostIdentity, PolicyChecks};
use KnowKit\Application\Lifecycle\LifecycleCommands;
use KnowKit\Application\Observability\TelemetryFactory;
use KnowKit\Application\Retrieval\Disclosure\{CanonicalBuffer, Disclosures};
use KnowKit\Application\Retrieval\Queries\Normalizer;
use KnowKit\Application\Retrieval\Selection\{BoundedSelector, Selections};
use KnowKit\Application\{SourceNavigation, SystemClock};
use KnowKit\Domain\{DisclosureBufferConfig, EffectiveProfile, GenerationId, ProfileId, PublicationSnapshot, PublishReceipt, Scope, SelectionLimits, SnapshotSelector, SourceVersionId};
use KnowKit\Domain\Contract\{ContractValidator, JsonObject};
use KnowKit\Port\{
    AccessPolicy,
    BlobStore,
    CandidateRetriever,
    CanonicalDocuments,
    CatalogRepository,
    CatalogTransaction,
    Clock,
    ContextPruner,
    DependencyStore,
    DisclosureStore,
    EgressPolicy,
    EligibilityProvider,
    IdGenerator,
    LexicalIndex,
    ObservationSink,
    PolicyBindingProvider,
    QueryNormalizer,
    ReferenceCache,
    ReferenceSelector,
    ResolutionStore,
    SelectionCatalog,
    SelectionStore,
    Tokenizer,
};

/**
 * Fluent composition root for building a KnowledgeFacade without 14+ positional constructor args.
 * Hosts (e.g. Edufy) can override normalizer, tokenizer, pruner, resolutions, cache, retriever,
 * selector, buffer config, default limits, snapshot/generation selection, or telemetry sink.
 */
final class KnowledgeFacadeBuilder
{
    private ?HostIdentity $host = null;
    private ?CatalogRepository $catalog = null;
    private ?CatalogTransaction $transaction = null;
    private ?SourceNavigation $navigation = null;
    private ?LifecycleCommands $lifecycle = null;
    private ?IdGenerator $ids = null;
    private ?Clock $clock = null;
    private ?ContractValidator $validator = null;
    private ?EffectiveProfile $effectiveProfile = null;
    private ?ProfileId $searchProfileId = null;

    /** @var (Selections|\Closure(): Selections)|null */
    private Selections|\Closure|null $selections = null;
    /** @var (Disclosures|\Closure(): Disclosures)|null */
    private Disclosures|\Closure|null $disclosures = null;

    private ?AccessPolicy $accessPolicy = null;
    private ?EgressPolicy $egressPolicy = null;
    private ?LexicalIndex $lexical = null;
    private ?SelectionCatalog $selectionCatalog = null;
    private ?SelectionStore $selectionStore = null;
    private ?CanonicalDocuments $canonicalDocuments = null;
    private ?DisclosureStore $disclosureStore = null;
    private ?ReferenceCache $cache = null;
    private ?CandidateRetriever $retriever = null;
    private ?ReferenceSelector $selector = null;
    private ?Tokenizer $tokenizer = null;
    private ?ResolutionStore $resolutions = null;
    private ?BlobStore $blobs = null;
    private ?ContextPruner $pruner = null;
    private ?DisclosureBufferConfig $bufferConfig = null;
    private ?QueryNormalizer $normalizer = null;
    private ?DependencyStore $dependencies = null;
    private ?SelectionLimits $defaultLimits = null;
    private ?ObservationSink $observationSink = null;
    private ?string $telemetryRedactionKey = null;

    /** @var (\Closure(Scope, string, string, string, string): PublishReceipt)|null */
    private ?\Closure $ingestAndPublish = null;
    /** @var (\Closure(Scope): list<SourceVersionId>)|null */
    private ?\Closure $eligibleVersions = null;
    /** @var (\Closure(Scope): JsonObject)|null */
    private ?\Closure $policyBinding = null;
    /** @var (\Closure(PublicationSnapshot): GenerationId)|null */
    private ?\Closure $generationSelector = null;
    /** @var (\Closure(Scope): SnapshotSelector)|null */
    private ?\Closure $snapshotSelector = null;

    public function host(HostIdentity $host): self { $this->host = $host; return $this; }
    public function catalog(CatalogRepository $catalog, CatalogTransaction $transaction): self { $this->catalog = $catalog; $this->transaction = $transaction; return $this; }
    public function navigation(SourceNavigation $navigation): self { $this->navigation = $navigation; return $this; }
    public function lifecycle(LifecycleCommands $lifecycle): self { $this->lifecycle = $lifecycle; return $this; }
    public function ids(IdGenerator $ids): self { $this->ids = $ids; return $this; }
    public function clock(Clock $clock): self { $this->clock = $clock; return $this; }
    public function validator(ContractValidator $validator): self { $this->validator = $validator; return $this; }
    public function profile(EffectiveProfile $effectiveProfile, ProfileId $searchProfileId): self { $this->effectiveProfile = $effectiveProfile; $this->searchProfileId = $searchProfileId; return $this; }
    public function normalizer(QueryNormalizer $normalizer): self { $this->normalizer = $normalizer; return $this; }
    public function tokenizer(?Tokenizer $tokenizer): self { $this->tokenizer = $tokenizer; return $this; }
    public function cache(?ReferenceCache $cache): self { $this->cache = $cache; return $this; }
    public function retriever(?CandidateRetriever $retriever): self { $this->retriever = $retriever; return $this; }
    public function selector(?ReferenceSelector $selector): self { $this->selector = $selector; return $this; }
    public function resolutions(?ResolutionStore $resolutions, ?BlobStore $blobs): self { $this->resolutions = $resolutions; $this->blobs = $blobs; return $this; }
    public function pruner(?ContextPruner $pruner): self { $this->pruner = $pruner; return $this; }
    public function bufferConfig(?DisclosureBufferConfig $config): self { $this->bufferConfig = $config; return $this; }
    public function dependencies(?DependencyStore $dependencies): self { $this->dependencies = $dependencies; return $this; }
    public function defaultLimits(?SelectionLimits $limits): self { $this->defaultLimits = $limits; return $this; }

    public function observationSink(?ObservationSink $sink, #[\SensitiveParameter] ?string $redactionKey = null): self
    {
        if ($redactionKey !== null && strlen($redactionKey) < 32) {
            throw new \InvalidArgumentException('Host redaction key of at least 32 bytes required');
        }
        $this->observationSink = $sink;
        $this->telemetryRedactionKey = $redactionKey;

        return $this;
    }

    /** @param Selections|\Closure(): Selections $selections */
    public function selections(Selections|\Closure $selections): self { $this->selections = $selections; return $this; }

    /** @param Disclosures|\Closure(): Disclosures $disclosures */
    public function disclosures(Disclosures|\Closure $disclosures): self { $this->disclosures = $disclosures; return $this; }

    public function pipeline(
        AccessPolicy $accessPolicy,
        EgressPolicy $egressPolicy,
        LexicalIndex $lexical,
        SelectionCatalog $selectionCatalog,
        SelectionStore $selectionStore,
        CanonicalDocuments $canonicalDocuments,
        DisclosureStore $disclosureStore,
    ): self {
        $this->accessPolicy = $accessPolicy;
        $this->egressPolicy = $egressPolicy;
        $this->lexical = $lexical;
        $this->selectionCatalog = $selectionCatalog;
        $this->selectionStore = $selectionStore;
        $this->canonicalDocuments = $canonicalDocuments;
        $this->disclosureStore = $disclosureStore;

        return $this;
    }

    /** @param \Closure(Scope, string, string, string, string): PublishReceipt $ingestAndPublish */
    public function ingestHandler(\Closure $ingestAndPublish): self { $this->ingestAndPublish = $ingestAndPublish; return $this; }

    public function eligibility(EligibilityProvider $provider): self
    {
        $this->eligibleVersions = static fn(Scope $scope): array => $provider->eligibleVersions($scope);
        return $this;
    }

    /** @param \Closure(Scope): list<SourceVersionId> $eligibleVersions */
    public function eligibleVersions(\Closure $eligibleVersions): self { $this->eligibleVersions = $eligibleVersions; return $this; }

    public function policyBindings(PolicyBindingProvider $provider): self
    {
        $this->policyBinding = static fn(Scope $scope): JsonObject => $provider->bindingFor($scope);
        return $this;
    }

    /** @param \Closure(Scope): JsonObject $policyBinding */
    public function policyBinding(\Closure $policyBinding): self { $this->policyBinding = $policyBinding; return $this; }

    /** @param \Closure(PublicationSnapshot): GenerationId $selector */
    public function generationSelector(\Closure $selector): self { $this->generationSelector = $selector; return $this; }

    /** @param \Closure(Scope): SnapshotSelector $selector */
    public function snapshotSelector(\Closure $selector): self { $this->snapshotSelector = $selector; return $this; }

    public function build(): KnowledgeFacade
    {
        $host = $this->host ?? throw new \LogicException('KnowledgeFacadeBuilder: host required');
        $catalog = $this->catalog ?? throw new \LogicException('KnowledgeFacadeBuilder: catalog required');
        $tx = $this->transaction ?? throw new \LogicException('KnowledgeFacadeBuilder: transaction required');
        $navigation = $this->navigation ?? throw new \LogicException('KnowledgeFacadeBuilder: navigation required');
        $lifecycle = $this->lifecycle ?? throw new \LogicException('KnowledgeFacadeBuilder: lifecycle required');
        $ids = $this->ids ?? throw new \LogicException('KnowledgeFacadeBuilder: ids required');
        $validator = $this->validator ?? throw new \LogicException('KnowledgeFacadeBuilder: validator required');
        $effective = $this->effectiveProfile ?? throw new \LogicException('KnowledgeFacadeBuilder: effectiveProfile required');
        $searchProfile = $this->searchProfileId ?? throw new \LogicException('KnowledgeFacadeBuilder: searchProfileId required');
        $ingest = $this->ingestAndPublish ?? throw new \LogicException('KnowledgeFacadeBuilder: ingestHandler required');
        $eligible = $this->eligibleVersions ?? throw new \LogicException('KnowledgeFacadeBuilder: eligibility required');
        $binding = $this->policyBinding ?? throw new \LogicException('KnowledgeFacadeBuilder: policyBinding required');

        $selections = $this->selections;
        $disclosures = $this->disclosures;
        if ($selections === null || $disclosures === null) {
            $clock = $this->clock ?? throw new \LogicException('KnowledgeFacadeBuilder: clock required to assemble pipeline');
            $access = $this->accessPolicy ?? throw new \LogicException('KnowledgeFacadeBuilder: accessPolicy required');
            $egress = $this->egressPolicy ?? throw new \LogicException('KnowledgeFacadeBuilder: egressPolicy required');
            $lexical = $this->lexical ?? throw new \LogicException('KnowledgeFacadeBuilder: lexical required');
            $selectionCatalog = $this->selectionCatalog ?? throw new \LogicException('KnowledgeFacadeBuilder: selectionCatalog required');
            $selectionStore = $this->selectionStore ?? throw new \LogicException('KnowledgeFacadeBuilder: selectionStore required');
            $canonicalDocuments = $this->canonicalDocuments ?? throw new \LogicException('KnowledgeFacadeBuilder: canonicalDocuments required');
            $disclosureStore = $this->disclosureStore ?? throw new \LogicException('KnowledgeFacadeBuilder: disclosureStore required');

            $checks = new PolicyChecks($access, $egress, $clock);
            if ($selections === null) {
                $selections = new Selections(
                    $checks,
                    $lexical,
                    $selectionCatalog,
                    $selectionStore,
                    $this->selector ?? new BoundedSelector($this->tokenizer),
                    $clock,
                    $ids,
                    $validator,
                    $this->cache,
                    $this->retriever,
                );
            } elseif ($selections instanceof \Closure) {
                // Resolve once so Disclosures and KnowledgeFacade always share the same Selections instance.
                $selections = $selections();
            }
            $buffer = new CanonicalBuffer(
                $selectionCatalog,
                $canonicalDocuments,
                $ids,
                $this->tokenizer,
                $this->resolutions,
                $this->blobs,
                $this->pruner,
                null,
                $this->bufferConfig,
            );
            $disclosures ??= new Disclosures(
                $selections,
                $checks,
                $buffer,
                $disclosureStore,
                $ids,
                $validator,
                $this->dependencies,
            );
        }

        $telemetry = null;
        if ($this->observationSink !== null) {
            $telemetry = new TelemetryFactory(
                $this->observationSink,
                $this->clock ?? new SystemClock(),
                $this->telemetryRedactionKey ?? random_bytes(32),
            );
        }

        return new KnowledgeFacade(
            $host,
            $catalog,
            $tx,
            $selections,
            $disclosures,
            $navigation,
            $lifecycle,
            $ids,
            $validator,
            $effective,
            $searchProfile,
            $ingest,
            $eligible,
            $binding,
            $this->normalizer ?? new Normalizer(),
            $this->generationSelector,
            $this->defaultLimits,
            $this->snapshotSelector,
            $telemetry,
        );
    }
}
