<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Catalog;

use KnowKit\Domain\{AddMembership, ChunkSet, Collection, CollectionFilter, CollectionId, CreateCollection, CreateKB, Decimal, DocumentRevisionRef, DomainEvent, Fingerprint, Generation, KbId, KnowledgeBase, Membership, MutationContext, Operation, PageCursor, ProfileId, PublicationSnapshot, RegisterSource, ResourceRef, Scope, SnapshotSelector, Source, SourceId, SourceMembership, SourcePage, SourceVersion, SourceVersionId, SourceVersionRef, Tenant, TenantId, Ulid};
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Port\{CatalogRepository, Clock, IdGenerator, KnowledgeBaseRemovalRepository, Outbox, SourceCommandRepository};

/** Tenant-qualified SQL facade; callers use CatalogCommands or explicit guarded internal primitives. */
final readonly class PdoCatalogRepository implements CatalogRepository, SourceCommandRepository, KnowledgeBaseRemovalRepository
{
    private PdoCatalogQueries $queries;
    private PdoCatalogSeedWriter $seeds;
    private PdoCatalogCommands $commands;

    /**
     * @param \Closure(Scope,ResourceRef,Operation,JsonObject):void $checkReceipt local, preloaded receipt validation only
     * @param \Closure(TenantId,string,Ulid,Decimal,string,JsonObject):DomainEvent $createEvent local, offline event assembly only
     */
    public function __construct(
        Connection $db,
        PdoCatalogTransaction $transaction,
        \Closure $checkReceipt,
        Clock $clock,
        IdGenerator $ids,
        \Closure $createEvent,
        Outbox $outbox,
        #[\SensitiveParameter] string $cursorSecret,
    ) {
        if ($db !== $transaction->db || strlen($cursorSecret) < 32) {
            throw new \InvalidArgumentException('Shared transaction and cursor authentication required');
        }
        $this->queries = new PdoCatalogQueries($db, $cursorSecret);
        $this->seeds = new PdoCatalogSeedWriter($db, $transaction, $this->queries, $clock, $ids, $createEvent, $outbox);
        $this->commands = new PdoCatalogCommands($db, $transaction, $this->queries, $this->seeds, $checkReceipt, $clock, $ids);
    }

    public function getTenant(TenantId $tenantId): ?Tenant
    {
        return $this->queries->getTenant($tenantId);
    }

    public function getKb(TenantId $tenantId, KbId $kbId): ?KnowledgeBase
    {
        return $this->queries->getKb($tenantId, $kbId);
    }

    public function findKnowledgeBase(TenantId $tenantId, KbId $kbId): ?KnowledgeBase
    {
        return $this->queries->findKnowledgeBase($tenantId, $kbId);
    }

    public function getCollection(TenantId $tenantId, KbId $kbId, CollectionId $collectionId): ?Collection
    {
        return $this->queries->getCollection($tenantId, $kbId, $collectionId);
    }

    public function getSource(TenantId $tenantId, SourceId $sourceId): ?Source
    {
        return $this->queries->getSource($tenantId, $sourceId);
    }

    public function getSourceVersion(TenantId $tenantId, SourceVersionId $sourceVersionId): ?SourceVersion
    {
        return $this->queries->getSourceVersion($tenantId, $sourceVersionId);
    }

    public function getVersion(TenantId $tenantId, SourceVersionRef $ref): ?SourceVersion
    {
        return $this->queries->getVersion($tenantId, $ref);
    }

    public function listMemberships(TenantId $tenantId, SourceId $sourceId): array
    {
        return $this->queries->listMemberships($tenantId, $sourceId);
    }

    public function listSources(TenantId $tenantId, KbId $kbId, CollectionFilter $filter, PageCursor $cursor): SourcePage
    {
        return $this->queries->listSources($tenantId, $kbId, $filter, $cursor);
    }

    public function resolveSnapshot(TenantId $tenantId, KbId $kbId, SnapshotSelector $selector, ProfileId $profileId): ?PublicationSnapshot
    {
        return $this->queries->resolveSnapshot($tenantId, $kbId, $selector, $profileId);
    }

    public function insertTenant(TenantId $tenantId, Tenant $tenant): void
    {
        $this->seeds->insertTenant($tenantId, $tenant);
    }

    public function insertKb(TenantId $tenantId, KnowledgeBase $kb): void
    {
        $this->seeds->insertKb($tenantId, $kb);
    }

    public function insertCollection(TenantId $tenantId, Collection $collection): void
    {
        $this->seeds->insertCollection($tenantId, $collection);
    }

    public function insertSource(TenantId $tenantId, Source $source): void
    {
        $this->seeds->insertSource($tenantId, $source);
    }

    public function insertMembership(TenantId $tenantId, Membership $membership): void
    {
        $this->seeds->insertMembership($tenantId, $membership);
    }

    public function insertSourceVersion(TenantId $tenantId, SourceVersion $version, ?Fingerprint $requestFingerprint = null): void
    {
        $this->seeds->insertSourceVersion($tenantId, $version, $requestFingerprint);
    }

    public function insertDocumentRevision(TenantId $tenantId, DocumentRevisionRef $revision, ?RevisionMetadata $metadata = null): void
    {
        $this->seeds->insertDocumentRevision($tenantId, $revision, $metadata);
    }

    public function insertChunkSet(TenantId $tenantId, ChunkSet $chunkSet, ?ChunkSetMetadata $metadata = null): void
    {
        $this->seeds->insertChunkSet($tenantId, $chunkSet, $metadata);
    }

    public function insertGeneration(TenantId $tenantId, Generation $generation, ?ProfileId $buildingProfile = null): void
    {
        $this->seeds->insertGeneration($tenantId, $generation, $buildingProfile);
    }

    public function insertSnapshot(TenantId $tenantId, PublicationSnapshot $snapshot): void
    {
        $this->seeds->insertSnapshot($tenantId, $snapshot);
    }

    public function createKnowledgeBase(Scope $access, CreateKB $command, MutationContext $context): KnowledgeBase
    {
        return $this->commands->createKnowledgeBase($access, $command, $context);
    }

    public function createCollection(Scope $access, CreateCollection $command, MutationContext $context): Collection
    {
        return $this->commands->createCollection($access, $command, $context);
    }

    public function addMembership(Scope $access, AddMembership $command, MutationContext $context): SourceMembership
    {
        return $this->commands->addMembership($access, $command, $context);
    }

    /** @return list<string> */
    public function removeKnowledgeBase(Scope $scope, MutationContext $context): array
    {
        return $this->commands->removeKnowledgeBase($scope, $context);
    }

    public function registerSourceMetadata(Scope $scope, RegisterSource $command, MutationContext $context): Source
    {
        return $this->commands->registerSourceMetadata($scope, $command, $context);
    }

    public function acceptSourceVersion(Scope $scope, SourceVersion $version, MutationContext $context): SourceVersion
    {
        return $this->commands->acceptSourceVersion($scope, $version, $context);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['adapter' => 'postgres-catalog'];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('PdoCatalogRepository cannot be serialized');
    }
}
