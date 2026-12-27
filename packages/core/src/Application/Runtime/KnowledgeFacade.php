<?php
declare(strict_types=1);

namespace KnowKit\Application\Runtime;

use KnowKit\Application\Access\{AccessContext, HostIdentity};
use KnowKit\Application\Lifecycle\LifecycleCommands;
use KnowKit\Application\Observability\TelemetryFactory;
use KnowKit\Application\Retrieval\Disclosure\Disclosures;
use KnowKit\Application\Retrieval\Queries\Normalizer;
use KnowKit\Application\Retrieval\Selection\Selections;
use KnowKit\Application\SourceNavigation;
use KnowKit\Domain\{DisclosureOutcome, DisclosureReplay, DisclosureRequest, DocumentRevisionRef, DomainFailure, EffectiveProfile, EvidenceSet, GenerationId, IdempotencyKey, LockMode, Outcome, ProfileId, PublicationSnapshot, PublishReceipt, Query, QueryBinding, Result, Revocation, Scope, Selection, SelectionLimits, SelectionToken, SnapshotRef, SnapshotSelector, SourceId, SourceVersionId, Ulid};
use KnowKit\Domain\Contract\{ContractValidator, JsonObject};
use KnowKit\Domain\Navigation\{StructureOutline, UnitDisclosure};
use KnowKit\Domain\Observability as O;
use KnowKit\Port\{CatalogRepository, CatalogTransaction, IdGenerator, QueryNormalizer};

/**
 * Facade over real transactional use-cases (Ingestion/Publishing, Selection -> FreshDisclosure, SourceNavigation, Lifecycle).
 * Never bypasses Selection -> FreshDisclosure or host-authenticated AccessContext checks.
 */
final readonly class KnowledgeFacade
{
    private QueryNormalizer $normalizer;

    /**
     * @param Selections|\Closure(): Selections $selections
     * @param Disclosures|\Closure(): Disclosures $disclosures
     * @param \Closure(Scope, string, string, string, string): PublishReceipt $ingestAndPublish
     * @param \Closure(Scope): list<SourceVersionId> $eligibleVersions
     * @param \Closure(Scope): JsonObject $policyBinding
     * @param (\Closure(PublicationSnapshot): GenerationId)|null $generationSelector
     * @param (\Closure(Scope): SnapshotSelector)|null $snapshotSelector
     */
    public function __construct(
        private HostIdentity $host,
        private CatalogRepository $catalog,
        private CatalogTransaction $transaction,
        private Selections|\Closure $selections,
        private Disclosures|\Closure $disclosures,
        private SourceNavigation $navigation,
        private LifecycleCommands $lifecycle,
        private IdGenerator $ids,
        private ContractValidator $validator,
        private EffectiveProfile $effectiveProfile,
        private ProfileId $searchProfileId,
        private \Closure $ingestAndPublish,
        private \Closure $eligibleVersions,
        private \Closure $policyBinding,
        ?QueryNormalizer $normalizer = null,
        private ?\Closure $generationSelector = null,
        private ?SelectionLimits $defaultLimits = null,
        private ?\Closure $snapshotSelector = null,
        private ?TelemetryFactory $telemetry = null,
    ) {
        $this->normalizer = $normalizer ?? new Normalizer();
    }

    public function ingestText(
        Scope $scope,
        string $sourceKey,
        string $utf8,
        string $mediaType = 'text/markdown',
        string $rightsRef = 'local:default',
    ): PublishReceipt {
        return ($this->ingestAndPublish)($scope, $sourceKey, $utf8, $mediaType, $rightsRef);
    }

    public function searchAndDisclose(
        Scope $scope,
        Query $query,
        ?SelectionLimits $limits = null,
    ): DisclosureOutcome {
        try {
            $context = AccessContext::fromHost($this->host);
            return $this->searchAndDiscloseForContext($context, $scope, $query, $limits);
        } catch (DomainFailure $failure) {
            return new DisclosureOutcome(Result::failure($failure));
        }
    }

    /** Multi-user/multi-tenant safe entrypoint accepting an explicit per-request AccessContext. */
    public function searchAndDiscloseForContext(
        AccessContext $context,
        Scope $scope,
        Query $query,
        ?SelectionLimits $limits = null,
    ): DisclosureOutcome {
        $started = hrtime(true);
        try {
            if (!$scope->equals($context->scope())) {
                throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
            }
            $selector = $this->snapshotSelector !== null
                ? ($this->snapshotSelector)($scope)
                : SnapshotSelector::active();
            $snapshot = $this->transaction->run(function () use ($scope, $selector): ?PublicationSnapshot {
                $this->transaction->lockTenant($scope->tenantId, LockMode::Share);
                $this->transaction->lockKb($scope->kbId, LockMode::Share);

                return $this->catalog->resolveSnapshot(
                    $scope->tenantId,
                    $scope->kbId,
                    $selector,
                    $this->searchProfileId,
                );
            });
            if ($snapshot === null) {
                throw new DomainFailure(Outcome::Unavailable, 'publication_unavailable');
            }
            $bound = $this->normalizer->bind(
                $query,
                $this->effectiveProfile,
                $limits ?? $this->defaultLimits ?? SelectionLimits::profile('compact'),
            );
            $generationId = $this->selectGeneration($snapshot);
            $retrieval = $this->selections()->retrieve(
                $context,
                $bound,
                $snapshot->ref,
                $generationId,
                ($this->eligibleVersions)($scope),
                ($this->policyBinding)($scope),
            );
            $selection = $retrieval->result->data;
            if (!$selection instanceof Selection || $retrieval->token === null) {
                if ($retrieval->result->outcome === Outcome::Empty) {
                    $outcome = new DisclosureOutcome(Result::empty(
                        $retrieval->result->effectiveProfile,
                        $retrieval->result->warnings,
                        $retrieval->result->degraded,
                    ));
                    $this->observeDisclosure($scope, $outcome, $started);
                    return $outcome;
                }
                throw new DomainFailure(
                    $retrieval->result->outcome,
                    $retrieval->result->errorCode ?? 'selection_unavailable',
                );
            }
            $request = new DisclosureRequest(new JsonObject([
                'selectionId' => $selection->id()->value,
                'chunkRefs' => array_map(
                    static fn(\KnowKit\Domain\ChunkRef $ref): JsonObject => $ref->toWire(),
                    $selection->candidateRefs(),
                ),
                'disclosureAttemptId' => $this->ids->next()->value,
            ]), $this->validator);

            $outcome = $this->disclosures()->disclose($context, $retrieval->token, $bound, $snapshot->ref, $request);
            $this->observeDisclosure($scope, $outcome, $started);
            return $outcome;
        } catch (DomainFailure $failure) {
            $outcome = new DisclosureOutcome(Result::failure($failure));
            $this->observeDisclosure($scope, $outcome, $started);
            return $outcome;
        }
    }

    public function discloseToken(
        Scope $scope,
        SelectionToken $token,
        QueryBinding $query,
        SnapshotRef $snapshot,
        DisclosureRequest $request,
    ): DisclosureOutcome {
        try {
            $context = AccessContext::fromHost($this->host);
            return $this->discloseTokenForContext($context, $scope, $token, $query, $snapshot, $request);
        } catch (DomainFailure $failure) {
            return new DisclosureOutcome(Result::failure($failure));
        }
    }

    /** Multi-user/multi-tenant safe token disclosure accepting an explicit per-request AccessContext. */
    public function discloseTokenForContext(
        AccessContext $context,
        Scope $scope,
        SelectionToken $token,
        QueryBinding $query,
        SnapshotRef $snapshot,
        DisclosureRequest $request,
    ): DisclosureOutcome {
        $started = hrtime(true);
        try {
            if (!$scope->equals($context->scope())
                || !$scope->tenantId->equals($snapshot->tenantId)
                || !$scope->kbId->equals($snapshot->kbId)) {
                throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
            }

            $outcome = $this->disclosures()->disclose($context, $token, $query, $snapshot, $request);
            $this->observeDisclosure($scope, $outcome, $started);
            return $outcome;
        } catch (DomainFailure $failure) {
            $outcome = new DisclosureOutcome(Result::failure($failure));
            $this->observeDisclosure($scope, $outcome, $started);
            return $outcome;
        }
    }

    private function observeDisclosure(Scope $scope, DisclosureOutcome $outcome, int $started): void
    {
        if ($this->telemetry === null) {
            return;
        }
        $telemetry = $this->telemetry->start($this->ids->next(), $scope);
        $data = $outcome->result->data;
        if ($data instanceof EvidenceSet) {
            $telemetry = $telemetry->withUsage($data->usageRef());
        } elseif ($data instanceof DisclosureReplay) {
            $telemetry = $telemetry->withUsage($data->usageRef);
        } elseif ($data instanceof UnitDisclosure) {
            $telemetry = $telemetry->withUsage($data->usageRef);
        }
        $telemetry->emit(
            event: O\Event::Disclosure,
            stage: O\Stage::Disclose,
            outcome: $outcome->result->outcome,
            reason: $outcome->result->outcome === Outcome::Denied
                ? O\Reason::AccessDenied
                : O\Reason::forError($outcome->result->errorCode),
            measurements: new O\Measurements(durationMs: intdiv(hrtime(true) - $started, 1000000)),
        );
    }

    private function selectGeneration(PublicationSnapshot $snapshot): GenerationId
    {
        if ($this->generationSelector !== null) {
            return ($this->generationSelector)($snapshot);
        }
        return $snapshot->generationIds[0]
            ?? throw new DomainFailure(Outcome::Unavailable, 'publication_unavailable');
    }

    public function outline(
        Scope $scope,
        DocumentRevisionRef $revision,
        int $depth = 4,
        int $limit = 24,
    ): StructureOutline {
        return $this->navigation->listStructure($scope, $revision, $depth, $limit);
    }

    public function revoke(Scope $scope, Ulid $sourceId, string $reason): void
    {
        $source = $this->catalog->getSource($scope->tenantId, new SourceId($sourceId->value))
            ?? throw new DomainFailure(Outcome::Denied, 'source_unavailable');
        $this->lifecycle->revoke(
            $scope,
            new Revocation($source->sourceId, $source->lifecycleEpoch, $reason),
            new IdempotencyKey('revoke-' . $this->ids->next()->value),
        );
    }

    private function selections(): Selections
    {
        return $this->selections instanceof \Closure ? ($this->selections)() : $this->selections;
    }

    private function disclosures(): Disclosures
    {
        return $this->disclosures instanceof \Closure ? ($this->disclosures)() : $this->disclosures;
    }
}
