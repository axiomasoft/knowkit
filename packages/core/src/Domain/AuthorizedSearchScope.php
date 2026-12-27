<?php
declare(strict_types=1);

namespace KnowKit\Domain;

use KnowKit\Domain\Contract\JsonObject;

/** Materialized before backend LIMIT. eligibleVersions already intersects host/KB/collection/purpose rights. */
final readonly class AuthorizedSearchScope
{
    /** @var array<string, true> */
    private array $allowedVersionKeys;

    /** @param list<SourceVersionId> $allowedSourceVersionIds */
    private function __construct(public TenantId $tenantId, public KbId $kbId, public SnapshotId $snapshotId,
        public GenerationId $generationId, public array $allowedSourceVersionIds, public Sha256 $policyBindingDigest,
        public ?Fingerprint $embeddingSpaceDigest, public Sha256 $hostScopeHash, public Fingerprint $scopeBindingDigest)
    {
        $keys = [];
        foreach ($allowedSourceVersionIds as $id) {
            $keys[$id->value] = true;
        }
        $this->allowedVersionKeys = $keys;
    }

    /** @param list<SourceVersionId> $eligibleVersions */
    public static function materialize(Scope $scope, QueryGrant $grant, SnapshotRef $snapshot, GenerationId $generation,
        array $eligibleVersions, UtcInstant $now, ?Fingerprint $space = null, ?Query $query = null,
        ?CurrentMemberships $memberships = null): self
    {
        $scope->assertTenant($snapshot->tenantId);
        if (!$scope->kbId->equals($snapshot->kbId)) { throw new DomainFailure(Outcome::Denied, 'scope_mismatch'); }
        ValueGuard::uniqueIds($eligibleVersions, SourceVersionId::class);
        $wire = $grant->toWire();
        if ($wire->get('grantEpoch') !== $scope->policyEpoch->value) { throw new DomainFailure(Outcome::Denied, 'POLICY_CHANGED'); }
        if ((new UtcInstant($wire->get('expiresAt')))->compare($now) <= 0) { throw new DomainFailure(Outcome::Denied, 'POLICY_CHANGED'); }
        $allowedByGrant = array_flip($wire->stringList('allowedSourceVersionIds'));
        $allowed = [];
        foreach ($eligibleVersions as $id) {
            if (isset($allowedByGrant[$id->value])) {
                $allowed[] = $id;
            }
        }
        if ($query?->sourceVersionIds !== null) {
            $requested = [];
            foreach ($query->sourceVersionIds as $id) {
                $requested[$id->value] = true;
            }
            $filtered = [];
            foreach ($allowed as $id) {
                if (isset($requested[$id->value])) {
                    $filtered[] = $id;
                }
            }
            $allowed = $filtered;
        }
        // Collection filters need authoritative memberships. Do not guess them or broaden the universe.
        if ($query?->collectionIds !== null) {
            if ($memberships === null) {
                throw new DomainFailure(Outcome::Incompatible, 'collection_filter_requires_memberships');
            }
            if (!$memberships->scope->equals($scope)) {
                throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
            }
            $grantCollections = array_flip($wire->stringList('allowedCollectionIds'));
            $collections = [];
            foreach ($query->collectionIds as $id) {
                if (isset($grantCollections[$id->value])) {
                    $collections[$id->value] = true;
                }
            }
            if ($collections === []) {
                $allowed = [];
            } else {
                $filtered = [];
                foreach ($allowed as $id) {
                    foreach ($memberships->bySourceVersion[$id->value] ?? [] as $memberCollection) {
                        if (isset($collections[$memberCollection->value])) {
                            $filtered[] = $id;
                            break;
                        }
                    }
                }
                $allowed = $filtered;
            }
        }
        $binding = new Sha256($wire->get('policyBindingDigest'));
        return new self($scope->tenantId, $scope->kbId, $snapshot->snapshotId, $generation, $allowed, $binding,
            $space, $scope->hostScopeHash, $scope->bindingDigest($binding));
    }

    public function equals(self $other): bool
    {
        if (!$this->tenantId->equals($other->tenantId)
            || !$this->kbId->equals($other->kbId)
            || !$this->snapshotId->equals($other->snapshotId)
            || !$this->generationId->equals($other->generationId)
            || count($this->allowedSourceVersionIds) !== count($other->allowedSourceVersionIds)
            || !$this->policyBindingDigest->equals($other->policyBindingDigest)
            || ($this->embeddingSpaceDigest === null
                ? $other->embeddingSpaceDigest !== null
                : ($other->embeddingSpaceDigest === null || !$this->embeddingSpaceDigest->equals($other->embeddingSpaceDigest)))
            || !$this->hostScopeHash->equals($other->hostScopeHash)
            || !$this->scopeBindingDigest->equals($other->scopeBindingDigest)) {
            return false;
        }
        foreach ($this->allowedSourceVersionIds as $index => $id) {
            if (!$id->equals($other->allowedSourceVersionIds[$index])) {
                return false;
            }
        }
        return true;
    }

    public function toWire(): JsonObject
    {
        return new JsonObject(['tenantId'=>$this->tenantId->value,'kbId'=>$this->kbId->value,
            'snapshotId'=>$this->snapshotId->value,'generationId'=>$this->generationId->value,
            'allowedSourceVersionIds'=>array_map(static fn(SourceVersionId $id): string => $id->value, $this->allowedSourceVersionIds),
            'policyBindingDigest'=>$this->policyBindingDigest->value,'embeddingSpaceDigest'=>$this->embeddingSpaceDigest?->value]);
    }
    /** @param list<self> $scopes */
    public function withMergedAllowedVersions(array $scopes): self
    {
        $merged = [];
        foreach ($this->allowedSourceVersionIds as $id) {
            $merged[$id->value] = $id;
        }
        foreach ($scopes as $other) {
            if (!$this->tenantId->equals($other->tenantId)
                || !$this->hostScopeHash->equals($other->hostScopeHash)) {
                throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
            }
            foreach ($other->allowedSourceVersionIds as $id) {
                $merged[$id->value] ??= $id;
            }
        }
        $ids = array_values($merged);
        usort($ids, static fn(SourceVersionId $a, SourceVersionId $b): int => strcmp($a->value, $b->value));

        return new self(
            $this->tenantId,
            $this->kbId,
            $this->snapshotId,
            $this->generationId,
            $ids,
            $this->policyBindingDigest,
            $this->embeddingSpaceDigest,
            $this->hostScopeHash,
            $this->scopeBindingDigest,
        );
    }

    public function assertCandidate(ChunkRef $ref): void
    {
        if (!$this->tenantId->equals($ref->revisionRef->sourceRef->tenantId)
            || !isset($this->allowedVersionKeys[$ref->revisionRef->sourceRef->sourceVersionId->value])) {
            throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
        }
    }
}
