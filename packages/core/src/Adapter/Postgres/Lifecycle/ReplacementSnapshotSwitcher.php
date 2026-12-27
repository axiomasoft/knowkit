<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Lifecycle;

use KnowKit\Adapter\Postgres\Catalog\{Connection, PdoCatalogTransaction};
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Port\{DependencyStore, Outbox};

/** Verifies replacement readiness and performs guarded active-snapshot switching during lifecycle corrections. */
final readonly class ReplacementSnapshotSwitcher
{
    /** @param \Closure(D\TenantId,string,D\Ulid,D\Decimal,string,JsonObject):D\DomainEvent $createEvent */
    public function __construct(
        private Connection $db,
        private PdoCatalogTransaction $tx,
        private D\TenantId $tenant,
        private DependencyStore $dependencies,
        private Outbox $outbox,
        private \Closure $createEvent,
    ) {}

    public function assertReplacementReady(D\SourceVersionRef $oldVersion, D\SourceVersionRef $replacement): void
    {
        if (!$replacement->tenantId->equals($this->tenant)) {
            self::fail('scope_mismatch', D\Outcome::Denied);
        }
        if (!$replacement->sourceId->equals($oldVersion->sourceId) || $replacement->sourceVersionId->equals($oldVersion->sourceVersionId)) {
            self::fail('immutable_conflict');
        }
        $rep = $this->db->row(
            'SELECT v.*, st.usability, r.state AS blob_state FROM ' . $this->db->table('source_versions') . ' v JOIN '
            . $this->db->table('source_version_state') . ' st ON st.tenant_id=v.tenant_id AND st.id=v.id JOIN '
            . $this->db->table('resource_ledger') . ' r ON r.tenant_id=v.tenant_id AND r.id=v.blob_resource_id WHERE v.tenant_id=? AND v.id=?',
            [$this->tenant->value, $replacement->sourceVersionId->value],
        );
        if ($rep === null) {
            self::fail('replacement_not_ready');
        }
        if ($rep['source_id'] !== $replacement->sourceId->value || $rep['source_digest'] !== $replacement->sourceDigest->value) {
            self::fail('immutable_conflict');
        }
        if ($rep['usability'] !== 'usable' || $rep['blob_state'] !== 'accepted') {
            self::fail('replacement_not_ready');
        }
        $pendingJob = $this->db->row(
            'SELECT id FROM ' . $this->db->table('jobs')
            . " WHERE tenant_id=? AND source_version_id=? AND state IN ('pending','leased','failed') LIMIT 1",
            [$this->tenant->value, $replacement->sourceVersionId->value],
        );
        if ($pendingJob !== null) {
            self::fail('replacement_not_ready');
        }
        $unknownCoverage = $this->db->row(
            'SELECT id FROM ' . $this->db->table('document_revisions')
            . " WHERE tenant_id=? AND source_version_id=? AND coverage_state='unknown' LIMIT 1",
            [$this->tenant->value, $replacement->sourceVersionId->value],
        );
        if ($unknownCoverage !== null) {
            self::fail('replacement_not_ready');
        }
        $oldHasRevisions = $this->db->row(
            'SELECT id FROM ' . $this->db->table('document_revisions')
            . ' WHERE tenant_id=? AND source_version_id=? LIMIT 1',
            [$this->tenant->value, $oldVersion->sourceVersionId->value],
        ) !== null;
        if ($oldHasRevisions) {
            $repHasExtracted = $this->db->row(
                'SELECT c.id FROM ' . $this->db->table('chunks') . ' c JOIN '
                . $this->db->table('chunk_sets') . ' cs ON cs.tenant_id=c.tenant_id AND cs.id=c.chunk_set_id JOIN '
                . $this->db->table('document_revisions') . ' dr ON dr.tenant_id=cs.tenant_id AND dr.id=cs.revision_id WHERE dr.tenant_id=? AND dr.source_version_id=? LIMIT 1',
                [$this->tenant->value, $replacement->sourceVersionId->value],
            ) !== null;
            if (!$repHasExtracted) {
                self::fail('replacement_not_ready');
            }
        }
    }

    public function switchAffected(D\KbId $kbId, D\SourceVersionId $oldVersionId, ?D\SourceVersionId $replacementId): void
    {
        $kb = $this->db->row(
            'SELECT active_snapshot_id, pointer_version FROM ' . $this->db->table('knowledge_bases')
            . ' WHERE tenant_id=? AND id=? AND removed_at IS NULL',
            [$this->tenant->value, $kbId->value],
        );
        if ($kb === null || $kb['active_snapshot_id'] === null) {
            return;
        }
        $containsOld = $this->db->row(
            'SELECT id FROM ' . $this->db->table('snapshot_memberships')
            . ' WHERE tenant_id=? AND kb_id=? AND snapshot_id=? AND source_version_id=? LIMIT 1',
            [$this->tenant->value, $kbId->value, $kb['active_snapshot_id'], $oldVersionId->value],
        ) !== null;
        if (!$containsOld) {
            return;
        }
        $candidate = $this->findReplacementSnapshot($kbId, new D\SnapshotId((string) $kb['active_snapshot_id']), $oldVersionId, $replacementId);
        if ($candidate === null) {
            return;
        }
        // An unusable derivative is not a ready replacement, even before propagation catches up.
        $candidateId = new D\SnapshotId((string) $candidate['id']);
        $this->requireSnapshotAncestors($candidateId);
        $expectedPointer = new D\Decimal((string) $kb['pointer_version']);
        if (!$this->tx->casPointer($kbId, $candidateId, $expectedPointer)) {
            return;
        }
        $this->emitActivated($kbId, $candidateId, (string) $candidate['manifest_digest'], $expectedPointer->next());
    }

    public function activateVerified(
        D\Scope $scope,
        D\SourceVersionRef $version,
        D\SnapshotId $snapshot,
        D\Decimal $expectedPointerVersion,
    ): void {
        $candidate = $this->db->row(
            'SELECT manifest_digest FROM ' . $this->db->table('publication_snapshots')
            . ' WHERE tenant_id=? AND kb_id=? AND id=? AND sealed',
            [$this->tenant->value, $scope->kbId->value, $snapshot->value],
        );
        $containsVersion = $this->db->row(
            'SELECT id FROM ' . $this->db->table('snapshot_memberships')
            . ' WHERE tenant_id=? AND kb_id=? AND snapshot_id=? AND source_version_id=? LIMIT 1',
            [$this->tenant->value, $scope->kbId->value, $snapshot->value, $version->sourceVersionId->value],
        );
        if ($candidate === null || $containsVersion === null) {
            self::fail('replacement_not_ready');
        }
        $invalid = $this->db->row(
            'SELECT m.id FROM ' . $this->db->table('snapshot_memberships') . ' m JOIN '
            . $this->db->table('sources') . ' s ON s.tenant_id=m.tenant_id AND s.id=m.source_id JOIN '
            . $this->db->table('source_version_state') . ' st ON st.tenant_id=m.tenant_id AND st.id=m.source_version_id'
            . " WHERE m.tenant_id=? AND m.snapshot_id=? AND (s.lifecycle_state<>'active' OR st.usability<>'usable' OR EXISTS (SELECT 1 FROM "
            . $this->db->table('tombstones') . ' t WHERE t.tenant_id=m.tenant_id AND t.source_id=m.source_id)) LIMIT 1',
            [$this->tenant->value, $snapshot->value],
        );
        if ($invalid !== null) {
            self::fail('source_unusable', D\Outcome::Denied);
        }
        $this->requireSnapshotAncestors($snapshot);
        if (!$this->tx->casPointer($scope->kbId, $snapshot, $expectedPointerVersion)) {
            self::fail('POLICY_CHANGED', D\Outcome::Denied);
        }
        $this->emitActivated($scope->kbId, $snapshot, (string) $candidate['manifest_digest'], $expectedPointerVersion->next());
    }

    public function requireSnapshotAncestors(D\SnapshotId $snapshot): void
    {
        $rows = $this->db->execute(
            'SELECT DISTINCT source_version_id FROM ' . $this->db->table('snapshot_memberships')
            . ' WHERE tenant_id=? AND snapshot_id=? ORDER BY source_version_id',
            [$this->tenant->value, $snapshot->value],
        )->fetchAll(\PDO::FETCH_COLUMN);
        $refs = array_values(array_map(
            fn($id): D\ResourceRef => new D\ResourceRef($this->tenant, 'source_version', new D\SourceVersionId((string) $id)),
            $rows,
        ));
        $report = $this->dependencies->checkAncestors(new D\NodeRefs($this->tenant, $refs));
        if ($report->decision !== D\Decision::Allow) {
            self::fail(
                $report->decision === D\Decision::Deny ? 'source_unusable' : 'ancestor_unknown',
                $report->decision === D\Decision::Deny ? D\Outcome::Denied : D\Outcome::Unknown,
            );
        }
    }

    /** @return array<string, mixed>|null */
    private function findReplacementSnapshot(
        D\KbId $kbId,
        D\SnapshotId $activeId,
        D\SourceVersionId $oldVersionId,
        ?D\SourceVersionId $replacementId,
    ): ?array {
        if ($replacementId === null) {
            return null; // Urgent invalidation never guesses a new default.
        }
        $params = [
            $this->tenant->value,
            $kbId->value,
            $activeId->value,
            $oldVersionId->value,
            $replacementId->value,
            $activeId->value,
            $oldVersionId->value,
            $activeId->value,
            $oldVersionId->value,
            $replacementId->value,
            $replacementId->value,
        ];
        return $this->db->row(
            'SELECT ps.id, ps.manifest_digest FROM ' . $this->db->table('publication_snapshots') . ' ps'
            . ' WHERE ps.tenant_id=? AND ps.kb_id=? AND ps.sealed AND ps.id<>?'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->db->table('snapshot_memberships') . ' m WHERE m.tenant_id=ps.tenant_id AND m.snapshot_id=ps.id AND m.source_version_id=?)'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->db->table('snapshot_memberships') . ' m JOIN ' . $this->db->table('source_version_state')
            . " st ON st.tenant_id=m.tenant_id AND st.id=m.source_version_id JOIN " . $this->db->table('sources')
            . " s ON s.tenant_id=m.tenant_id AND s.id=m.source_id WHERE m.tenant_id=ps.tenant_id AND m.snapshot_id=ps.id AND (st.usability<>'usable' OR s.lifecycle_state<>'active'))"
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->db->table('snapshot_memberships') . ' m JOIN ' . $this->db->table('tombstones')
            . ' t ON t.tenant_id=m.tenant_id AND t.source_id=m.source_id WHERE m.tenant_id=ps.tenant_id AND m.snapshot_id=ps.id)'
            // Preserve every unaffected immutable content member in both directions.
            . ' AND NOT EXISTS ((SELECT source_id,source_version_id,revision_id,chunk_set_id,profile_id FROM ' . $this->db->table('snapshot_memberships')
            . ' WHERE tenant_id=ps.tenant_id AND snapshot_id=ps.id AND source_version_id<>?) EXCEPT (SELECT source_id,source_version_id,revision_id,chunk_set_id,profile_id FROM '
            . $this->db->table('snapshot_memberships') . ' WHERE tenant_id=ps.tenant_id AND snapshot_id=? AND source_version_id<>?))'
            . ' AND NOT EXISTS ((SELECT source_id,source_version_id,revision_id,chunk_set_id,profile_id FROM ' . $this->db->table('snapshot_memberships')
            . ' WHERE tenant_id=ps.tenant_id AND snapshot_id=? AND source_version_id<>?) EXCEPT (SELECT source_id,source_version_id,revision_id,chunk_set_id,profile_id FROM '
            . $this->db->table('snapshot_memberships') . ' WHERE tenant_id=ps.tenant_id AND snapshot_id=ps.id AND source_version_id<>?))'
            . ' AND EXISTS (SELECT 1 FROM ' . $this->db->table('snapshot_memberships')
            . ' mr WHERE mr.tenant_id=ps.tenant_id AND mr.snapshot_id=ps.id AND mr.source_version_id=?)'
            . ' ORDER BY ps.created_at DESC, ps.id DESC LIMIT 1',
            $params,
        );
    }

    private function emitActivated(D\KbId $kbId, D\SnapshotId $snapshotId, string $manifestDigest, D\Decimal $pointerVersion): void
    {
        $this->outbox->append(($this->createEvent)(
            $this->tenant,
            'knowledge_base',
            $kbId,
            $pointerVersion,
            'snapshot.activated',
            new JsonObject([
                'kbId' => $kbId->value,
                'snapshotId' => $snapshotId->value,
                'manifestDigest' => $manifestDigest,
                'pointerVersion' => $pointerVersion->value,
            ]),
        ));
    }

    private static function fail(string $code, D\Outcome $outcome = D\Outcome::Incompatible): never
    {
        throw new D\DomainFailure($outcome, $code);
    }
}
