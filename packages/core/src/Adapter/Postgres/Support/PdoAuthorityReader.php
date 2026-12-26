<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Support;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Domain\{DomainFailure, Outcome, Scope, SourceVersionId};
use KnowKit\Port\SourceUsabilityChecker;

/** Authoritative KnowKit SQL reader verifying source versions are active, un-tombstoned, and usable. */
final readonly class PdoAuthorityReader implements SourceUsabilityChecker
{
    public function __construct(private Connection $db) {}

    /** @param list<SourceVersionId> $sourceVersionIds */
    public function assertUsable(Scope $scope, array $sourceVersionIds): void
    {
        if ($sourceVersionIds === []) {
            return;
        }
        $ids = [];
        foreach ($sourceVersionIds as $id) {
            $ids[$id->value] = $id->value;
        }
        $uniqueIds = array_values($ids);
        $stmt = $this->db->execute(
            'SELECT sv.id'
            . ' FROM ' . $this->db->table('source_versions') . ' sv'
            . ' JOIN ' . $this->db->table('sources') . ' s ON s.tenant_id=sv.tenant_id AND s.id=sv.source_id'
            . ' JOIN ' . $this->db->table('tenants') . ' t ON t.id=sv.tenant_id'
            . ' JOIN ' . $this->db->table('knowledge_bases') . ' k ON k.tenant_id=sv.tenant_id AND k.id=?'
            . ' JOIN ' . $this->db->table('source_memberships') . ' m ON m.tenant_id=k.tenant_id AND m.kb_id=k.id AND m.source_id=s.id'
            . ' JOIN ' . $this->db->table('source_version_state') . ' v ON v.tenant_id=sv.tenant_id AND v.id=sv.id'
            . ' WHERE sv.tenant_id=?'
            . ' AND sv.id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))'
            . " AND t.serving_state='ready'"
            . ' AND k.removed_at IS NULL'
            . " AND s.lifecycle_state='active'"
            . " AND v.usability='usable'"
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->db->table('tombstones') . ' z WHERE z.tenant_id=s.tenant_id AND z.source_id=s.id)'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->db->table('lifecycle_events') . " e WHERE e.tenant_id=s.tenant_id AND e.source_id=s.id AND (e.type IN ('source.revoked','source.deletion_requested') OR (e.type='source_version.corrected' AND e.source_version_id=sv.id)))"
            . ' GROUP BY sv.id',
            [$scope->kbId->value, $scope->tenantId->value, json_encode($uniqueIds, JSON_THROW_ON_ERROR)],
        );
        $usable = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $stmt->closeCursor();
        if (count($usable) !== count($uniqueIds)) {
            throw new DomainFailure(Outcome::Denied, 'source_unusable');
        }
    }
}
