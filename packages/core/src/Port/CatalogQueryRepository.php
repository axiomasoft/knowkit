<?php
declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\{Collection, CollectionFilter, CollectionId, KbId, KnowledgeBase, Membership, PageCursor, ProfileId, PublicationSnapshot, SnapshotSelector, Source, SourceId, SourcePage, SourceVersion, SourceVersionId, SourceVersionRef, Tenant, TenantId};

interface CatalogQueryRepository
{
    public function getTenant(TenantId $tenantId): ?Tenant;
    public function findKnowledgeBase(TenantId $tenantId, KbId $kbId): ?KnowledgeBase;
    public function getCollection(TenantId $tenantId, KbId $kbId, CollectionId $collectionId): ?Collection;
    /** Cursor must match tenant/KB/filter/trusted security scope; stable sourceId order, maximum 100. */
    public function listSources(TenantId $tenantId, KbId $kbId, CollectionFilter $filter, PageCursor $cursor): SourcePage;
    /** Validate the entire exact ref, never resolve this to another version or digest. */
    public function getVersion(TenantId $tenantId, SourceVersionRef $ref): ?SourceVersion;
    /** Explicit selector; one KB pointer, exact history and exact profile, no latest/profile fallback. */
    public function resolveSnapshot(TenantId $tenantId, KbId $kbId, SnapshotSelector $selector, ProfileId $profileId): ?PublicationSnapshot;
    public function getKb(TenantId $tenantId, KbId $kbId): ?KnowledgeBase;
    public function getSource(TenantId $tenantId, SourceId $sourceId): ?Source;
    public function getSourceVersion(TenantId $tenantId, SourceVersionId $sourceVersionId): ?SourceVersion;
    /** @return list<Membership> */
    public function listMemberships(TenantId $tenantId, SourceId $sourceId): array;
}
