<?php
declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\{ChunkSet, Collection, DocumentRevisionRef, Generation, KnowledgeBase, Membership, PublicationSnapshot, Source, SourceVersion, Tenant, TenantId};

interface CatalogSeedRepository
{
    public function insertTenant(TenantId $tenantId, Tenant $tenant): void;
    public function insertKb(TenantId $tenantId, KnowledgeBase $kb): void;
    /** Validate the complete authoritative parent chain; cross-tenant/KB parents and cycles reject. */
    public function insertCollection(TenantId $tenantId, Collection $collection): void;
    public function insertSource(TenantId $tenantId, Source $source): void;
    public function insertSourceVersion(TenantId $tenantId, SourceVersion $version): void;
    public function insertMembership(TenantId $tenantId, Membership $membership): void;
    public function insertDocumentRevision(TenantId $tenantId, DocumentRevisionRef $revision): void;
    public function insertChunkSet(TenantId $tenantId, ChunkSet $chunkSet): void;
    public function insertGeneration(TenantId $tenantId, Generation $generation): void;
    public function insertSnapshot(TenantId $tenantId, PublicationSnapshot $snapshot): void;
}
