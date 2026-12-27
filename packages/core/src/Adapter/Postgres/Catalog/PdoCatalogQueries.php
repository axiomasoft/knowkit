<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Catalog;

use KnowKit\Domain\{Collection, CollectionFilter, CollectionId, DomainFailure, Fingerprint, GenerationId, KbId, KnowledgeBase, Outcome, PageCursor, ProfileId, PublicationSnapshot, SnapshotRef, SnapshotSelector, Source, SourceId, SourceMembership, SourcePage, SourceVersion, SourceVersionId, SourceVersionRef, Tenant, TenantId};
use KnowKit\Domain\Contract\Jcs;
use KnowKit\Port\CatalogQueryRepository;

/** Internal read-only PostgreSQL query helper backing PdoCatalogRepository. */
final readonly class PdoCatalogQueries implements CatalogQueryRepository
{
    private SignedPageCursor $cursors;

    public function __construct(private Connection $db, #[\SensitiveParameter] string $cursorSecret)
    {
        $this->cursors = new SignedPageCursor($cursorSecret);
    }

    public function getTenant(TenantId $tenantId): ?Tenant
    {
        $r = $this->db->row('SELECT * FROM ' . $this->db->table('tenants') . ' WHERE id=?', [$tenantId->value]);
        return $r === null ? null : new Tenant(new TenantId((string) $r['id']), (string) $r['serving_state']);
    }

    public function getKb(TenantId $tenantId, KbId $kbId): ?KnowledgeBase
    {
        $r = $this->db->row(
            'SELECT * FROM ' . $this->db->table('knowledge_bases') . ' WHERE tenant_id=? AND id=?',
            [$tenantId->value, $kbId->value],
        );
        return $r === null ? null : CatalogRowHydrator::kb($r);
    }

    public function findKnowledgeBase(TenantId $tenantId, KbId $kbId): ?KnowledgeBase
    {
        return $this->getKb($tenantId, $kbId);
    }

    public function getCollection(TenantId $tenantId, KbId $kbId, CollectionId $collectionId): ?Collection
    {
        $r = $this->db->row(
            'SELECT * FROM ' . $this->db->table('collections') . ' WHERE tenant_id=? AND kb_id=? AND id=?',
            [$tenantId->value, $kbId->value, $collectionId->value],
        );
        return $r === null ? null : CatalogRowHydrator::collection($r);
    }

    public function getSource(TenantId $tenantId, SourceId $sourceId): ?Source
    {
        $r = $this->db->row(
            'SELECT * FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?',
            [$tenantId->value, $sourceId->value],
        );
        return $r === null ? null : CatalogRowHydrator::source($r);
    }

    public function getSourceVersion(TenantId $tenantId, SourceVersionId $sourceVersionId): ?SourceVersion
    {
        $r = $this->db->row(
            'SELECT v.*,r.storage_id,r.object_version,r.owner_kind FROM ' . $this->db->table('source_versions') . ' v JOIN ' .
            $this->db->table('resource_ledger') . ' r ON r.tenant_id=v.tenant_id AND r.source_id=v.source_id AND r.id=v.blob_resource_id
            WHERE v.tenant_id=? AND v.id=?',
            [$tenantId->value, $sourceVersionId->value],
        );
        return $r === null ? null : CatalogRowHydrator::sourceVersion($r);
    }

    public function getVersion(TenantId $tenantId, SourceVersionRef $ref): ?SourceVersion
    {
        if (!$tenantId->equals($ref->tenantId)) {
            throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
        }
        $version = $this->getSourceVersion($tenantId, $ref->sourceVersionId);
        if ($version !== null && Jcs::canonicalize($version->ref->toWire()) !== Jcs::canonicalize($ref->toWire())) {
            throw new DomainFailure(Outcome::Incompatible, 'immutable_conflict');
        }
        return $version;
    }

    public function listMemberships(TenantId $tenantId, SourceId $sourceId): array
    {
        $rows = $this->db->execute(
            'SELECT * FROM ' . $this->db->table('source_memberships') . ' WHERE tenant_id=? AND source_id=? ORDER BY kb_id,collection_id NULLS FIRST',
            [$tenantId->value, $sourceId->value],
        )->fetchAll(\PDO::FETCH_ASSOC);
        return array_values(array_map(static fn(array $r): SourceMembership => CatalogRowHydrator::membership($r), $rows));
    }

    public function listSources(TenantId $tenantId, KbId $kbId, CollectionFilter $filter, PageCursor $cursor): SourcePage
    {
        $cursor->assertBinding($tenantId, $kbId, $filter, $cursor->securityScopeDigest);
        $after = $this->cursors->decode($cursor);
        $params = [$tenantId->value, $kbId->value];
        $where = '';
        if ($filter->collectionId !== null) {
            $where = ' AND m.collection_id=?';
            $params[] = $filter->collectionId->value;
        }
        // Empty page token is not a ULID. A text cast of id cannot use the primary key.
        $idPredicate = '';
        if ($after !== '') {
            $idPredicate = ' AND s.id>CAST(? AS "' . $this->db->schema . '".kk_ulid)';
            $params[] = $after;
        }
        $rows = $this->db->execute(
            'SELECT s.* FROM ' . $this->db->table('sources') . ' s WHERE s.tenant_id=? AND EXISTS (SELECT 1 FROM ' .
            $this->table('source_memberships') . ' m WHERE m.tenant_id=s.tenant_id AND m.source_id=s.id AND m.kb_id=?' . $where . ')' . $idPredicate . '
            ORDER BY s.id LIMIT ' . ($cursor->limit + 1),
            $params,
        )->fetchAll(\PDO::FETCH_ASSOC);
        $more = count($rows) > $cursor->limit;
        if ($more) {
            array_pop($rows);
        }
        $next = null;
        if ($more) {
            $last = (string) $rows[array_key_last($rows)]['id'];
            $next = new PageCursor($tenantId, $kbId, $filter, $cursor->securityScopeDigest, $this->cursors->encode($cursor, $last), $cursor->limit);
        }
        return new SourcePage($cursor, array_values(array_map(static fn(array $r): Source => CatalogRowHydrator::source($r), $rows)), $next);
    }

    public function resolveSnapshot(TenantId $tenantId, KbId $kbId, SnapshotSelector $selector, ProfileId $profileId): ?PublicationSnapshot
    {
        $selector->assertScope($tenantId, $kbId);
        $id = $selector->ref === null ? $this->getKb($tenantId, $kbId)?->activeSnapshotId : $selector->ref->snapshotId;
        if ($id === null) {
            return null;
        }
        $r = $this->db->row(
            'SELECT * FROM ' . $this->db->table('publication_snapshots') . ' WHERE tenant_id=? AND kb_id=? AND id=? AND sealed',
            [$tenantId->value, $kbId->value, $id->value],
        );
        if ($r === null) {
            return null;
        }
        $rows = $this->db->execute(
            'SELECT generation_id,profile_id FROM ' . $this->db->table('snapshot_generations') . ' WHERE tenant_id=? AND snapshot_id=? ORDER BY generation_id',
            [$tenantId->value, $id->value],
        )->fetchAll(\PDO::FETCH_ASSOC);
        if (!in_array($profileId->value, array_column($rows, 'profile_id'), true)) {
            throw new DomainFailure(Outcome::Incompatible, 'profile_incompatible');
        }
        $snapshot = new PublicationSnapshot(
            new SnapshotRef($tenantId, $kbId, $id, new Fingerprint((string) $r['manifest_digest'])),
            array_map(static fn(string $g): GenerationId => new GenerationId($g), array_values(array_unique(array_column($rows, 'generation_id')))),
        );
        $selector->assertResolved($snapshot);
        return $snapshot;
    }

    private function table(string $name): string
    {
        return $this->db->table($name);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['adapter' => 'postgres-catalog-queries'];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('PdoCatalogQueries cannot be serialized');
    }
}
