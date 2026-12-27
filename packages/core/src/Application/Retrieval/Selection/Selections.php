<?php

declare(strict_types=1);

namespace KnowKit\Application\Retrieval\Selection;

use KnowKit\Application\Access\AccessContext;
use KnowKit\Application\Access\PolicyChecks;
use KnowKit\Application\Retrieval\Cache\ReferenceSearch;
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\ContractValidator;
use KnowKit\Domain\Contract\HashDomain;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Port\CandidateRetriever;
use KnowKit\Port\Clock;
use KnowKit\Port\IdGenerator;
use KnowKit\Port\LexicalIndex;
use KnowKit\Port\ReferenceCache;
use KnowKit\Port\ReferenceSelector;
use KnowKit\Port\SelectionCatalog;
use KnowKit\Port\SelectionStore;

/** Selection is a bounded reference discovery capability, never permission to disclose text. */
final readonly class Selections
{
    public function __construct(
        private PolicyChecks $policy,
        private LexicalIndex $index,
        private SelectionCatalog $catalog,
        private SelectionStore $store,
        private ReferenceSelector $selector,
        private Clock $clock,
        private IdGenerator $ids,
        private ContractValidator $validator,
        private ?ReferenceCache $cache = null,
        private ?CandidateRetriever $retriever = null,
    ) {}

    /** @param list<D\SourceVersionId> $hostEligible Trusted host universe, intersected before top-k. */
    public function retrieve(
        AccessContext $context,
        D\QueryBinding $query,
        D\SnapshotRef $snapshot,
        D\GenerationId $generation,
        array $hostEligible,
        JsonObject $policyBinding,
        ?string $runRef = null,
        int $ttl = 30,
        int $topK = 64,
        ?D\CurrentMemberships $memberships = null,
    ): D\RetrievalOutcome {
        try {
            if ($ttl < 1 || $ttl > 300) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'limit_exceeded');
            }
            if ($runRef !== null) {
                D\ValueGuard::text($runRef, 256);
            }
            $scope = $this->policy->authorizeQuery($context, $snapshot, $generation,
                $hostEligible, $policyBinding, $query->original, $memberships);
            $inventory = $this->catalog->load($context->scope(), $snapshot, $generation);
            $inventory->assertSearch($scope, $query);

            $search = null;
            $entry = null;
            if ($this->retriever === null) {
                $search = new ReferenceSearch($this->index, $this->clock, $this->cache);
                $entry = $search->candidates($context, $scope, $inventory, $query, $topK);
                $candidates = new D\CandidateList($scope, $entry->candidates);
            } elseif ($this->retriever instanceof ReferenceSearch) {
                $search = $this->retriever;
                $entry = $search->candidates($context, $scope, $inventory, $query, $topK);
                $candidates = new D\CandidateList($scope, $entry->candidates);
            } else {
                $candidates = $this->retriever->retrieve($context->policy, $scope, $inventory, $query, $topK);
                if (!$candidates->scope->equals($scope)) {
                    throw new D\DomainFailure(D\Outcome::Denied, 'scope_mismatch');
                }
                if (count($candidates->candidates) > $topK) {
                    throw new D\DomainFailure(D\Outcome::Incompatible, 'adapter_contract_violation');
                }
            }

            $selected = $this->selector->choose($scope, $candidates->candidates, $inventory, $query->limits);
            if (!$this->selector instanceof BoundedSelector) {
                $this->assertSelectedSubset($scope, $inventory, $candidates, $selected, $query->limits);
            }
            $context->assertCurrent();

            $result = $this->issue($context, $query, $inventory, $selected, $policyBinding, $runRef, $ttl);
            if ($search !== null) {
                $search->remember($context, $entry);
            }

            return $result;
        } catch (D\DomainFailure $failure) {
            return new D\RetrievalOutcome(D\Result::failure($failure));
        } catch (\Throwable) {
            return new D\RetrievalOutcome(D\Result::failure(
                new D\DomainFailure(D\Outcome::Unavailable, 'retrieval_unavailable'),
            ));
        }
    }

    private function assertSelectedSubset(
        D\AuthorizedSearchScope $scope,
        D\SelectionInventory $inventory,
        D\CandidateList $candidates,
        D\SelectedReferences $selected,
        D\SelectionLimits $limits,
    ): void {
        if (count($selected->refs) > $limits->maxFragments) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'adapter_contract_violation');
        }
        $allowed = [];
        foreach ($candidates->candidates as $candidate) {
            $scope->assertCandidate($candidate->ref);
            $inventory->manifest->assertCandidate($candidate->ref);
            $allowed[$candidate->ref->chunkId->value] = $candidate->ref;
        }
        $seen = [];
        foreach ($selected->refs as $ref) {
            $id = $ref->chunkId->value;
            if (isset($seen[$id]) || !isset($allowed[$id]) || !$allowed[$id]->equals($ref)) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'adapter_contract_violation');
            }
            $seen[$id] = true;
        }
        foreach ($selected->readRequirements as $ref) {
            $id = $ref->chunkId->value;
            if (!isset($allowed[$id]) || !$allowed[$id]->equals($ref)) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'adapter_contract_violation');
            }
        }
    }

    /**
     * Binding validation only. Disclosure MUST still acquire lifecycle guards, check current
     * ACL/ancestors, load canonical bytes and commit a fresh usage at its actual boundary.
     * Unknown, foreign and expired tokens disclose no references through this method.
     */
    public function requireBound(
        AccessContext $context,
        D\SelectionToken $token,
        D\QueryBinding $query,
        D\SnapshotRef $snapshot,
        ?string $runRef = null,
    ): D\SelectionRecord {
        $context->assertCurrent();
        $record = $this->store->get($context->scope(), $token->hash())
            ?? throw new D\DomainFailure(D\Outcome::Denied, 'selection_invalid');
        $context->assertCurrent();
        $record->requireBinding($context->policy, $query, $snapshot, $runRef, $this->clock->now());

        return $record;
    }

    private function issue(
        AccessContext $context,
        D\QueryBinding $query,
        D\SelectionInventory $inventory,
        D\SelectedReferences $selected,
        JsonObject $binding,
        ?string $runRef,
        int $ttl,
    ): D\RetrievalOutcome {
        if ($selected->refs === []) {
            return new D\RetrievalOutcome(D\Result::empty($query->limits->profile, $selected->warnings),
                null, $selected->readRequirements);
        }
        $now = $this->clock->now();
        $scope = $context->scope();
        $selection = new D\Selection(new JsonObject([
            'selectionId' => $this->ids->next()->value,
            'tenantId' => $scope->tenantId->value,
            'hostScopeHash' => $scope->hostScopeHash->value,
            'runRef' => $runRef,
            'scopeBindingDigest' => $scope->bindingDigest(new D\Sha256(HashDomain::PolicyBinding->digest($binding)))->value,
            'queryDigest' => $query->digest()->value,
            'snapshotId' => $inventory->snapshot->snapshotId->value,
            'generationId' => $inventory->generationId()->value,
            'candidateRefs' => array_map(static fn (D\ChunkRef $ref): JsonObject => $ref->toWire(), $selected->refs),
            'limits' => $query->limits->toWire(),
            'policyBinding' => $binding,
            'expiresAt' => $now->plusSeconds($ttl)->value,
        ]), $this->validator);
        $record = new D\SelectionRecord($selection, $context->policy, $query, $inventory->snapshot, $now);
        $token = D\SelectionToken::issue();
        $this->store->put($scope, $token->hash(), $record);

        return new D\RetrievalOutcome(D\Result::success($selection, false, $query->limits->profile, $selected->warnings),
            $token, $selected->readRequirements);
    }
}
