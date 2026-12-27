<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Reconciliation;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\{Jcs, JsonObject};
use KnowKit\Port\IdGenerator;

/** Reconciles object/ledger/manifest/outbox recovery stages, records findings, and enforces the ready gate. */
final readonly class StageReconciler
{
    public function __construct(
        private Connection $db,
        private D\TenantId $tenant,
        private IdGenerator $ids,
    ) {}

    /** @param list<JsonObject> $rows */
    public function reconcileObjects(D\RecoveryPlan $plan, array $rows): void
    {
        foreach ($rows as $row) {
            $this->reconcileObject($plan, $row);
        }
    }

    /**
     * @param list<JsonObject> $actual
     * @param list<JsonObject> $rows
     * @param list<string> $outcomes
     */
    public function reconcileScannedStage(D\RecoveryPlan $plan, string $stage, array $actual, array $rows, array $outcomes): void
    {
        // Metadata is frozen between scan, external verification, and this commit.
        if (Jcs::canonicalize($actual) !== Jcs::canonicalize($rows)) {
            self::fail('recovery_inventory_changed');
        }
        foreach ($rows as $i => $row) {
            $result = $outcomes[$i];
            if ($stage === 'ledger') {
                $result = $this->classifyLedgerOutcome($row, $result);
            }
            if (!in_array($result, ['verified', 'absent'], true)) {
                $this->recordFinding($plan, $stage, $row, $result);
            }
        }
    }

    /** @param array<string, mixed> $before */
    public function checkInventoryComplete(D\RecoveryPlan $plan, array $before): void
    {
        $stage = (string) $before['stage'];
        $count = $before['count'];
        $digest = (string) $before['digest'];
        $expected = $plan->inventories[$stage];
        if ($count !== $expected->get('count') || !hash_equals($expected->get('digest'), $digest)) {
            // Inventory-level evidence binds the run itself, not an invented resource identity.
            $this->recordFinding(
                $plan,
                $stage,
                new JsonObject([
                    'tenantId' => $this->tenant->value,
                    'id' => $plan->id->value,
                    'count' => $count,
                    'digest' => $digest,
                    'expectedCount' => $expected->get('count'),
                    'expectedDigest' => $expected->get('digest'),
                ]),
                'inventory_incomplete',
            );
        }
    }

    /** Verifies readiness invariants before opening serving; returns 'blocked' if findings exist, else 'ready'. */
    public function evaluateReadyGate(D\RecoveryPlan $plan): string
    {
        if ($this->db->row('SELECT id FROM ' . $this->db->table('jobs') . ' WHERE tenant_id=? AND uncertain_external_effect LIMIT 1', [$this->tenant->value]) !== null) {
            self::fail('recovery_writer_uncertain');
        }
        $stage = $this->db->row(
            'SELECT resource_id FROM ' . $this->db->table('reconciliation_findings') . ' WHERE tenant_id=? AND run_id=? LIMIT 1',
            [$this->tenant->value, $plan->id->value],
        ) !== null ? 'blocked' : 'ready';
        // Replayed source floors/tombstones are checked again immediately before opening the gate.
        if ($this->db->row(
            'SELECT s.id FROM ' . $this->db->table('sources') . ' s JOIN ' . $this->db->table('tombstones')
            . " t ON t.tenant_id=s.tenant_id AND t.source_id=s.id WHERE s.tenant_id=? AND s.lifecycle_state='active' LIMIT 1",
            [$this->tenant->value],
        ) !== null) {
            self::fail('recovery_lifecycle_conflict');
        }
        return $stage;
    }

    public function recordFinding(D\RecoveryPlan $plan, string $stage, JsonObject $row, string $outcome): string
    {
        $digest = hash('sha256', $stage . '\n' . Jcs::canonicalize($row));
        $id = $row->get('id') ?? $this->ids->next()->value;
        $this->db->execute(
            'INSERT INTO ' . $this->db->table('reconciliation_findings')
            . ' (tenant_id,run_id,identity_digest,resource_id,source_id,stage,outcome) VALUES (?,?,?,?,?,?,?) ON CONFLICT DO NOTHING',
            [$this->tenant->value, $plan->id->value, $digest, $id, $row->get('sourceId') ?? $row->get('source_id'), $stage, $outcome],
        );
        $stored = $this->db->row(
            'SELECT resource_id FROM ' . $this->db->table('reconciliation_findings') . ' WHERE tenant_id=? AND run_id=? AND identity_digest=?',
            [$this->tenant->value, $plan->id->value, $digest],
        );
        if ($stored === null) {
            self::fail('storage_unavailable', D\Outcome::Unavailable);
        }
        return (string) $stored['resource_id'];
    }

    private function classifyLedgerOutcome(JsonObject $row, string $result): string
    {
        $open = $this->db->row(
            'SELECT id FROM ' . $this->db->table('resource_writers') . " WHERE tenant_id=? AND resource_id=? AND state<>'closed' LIMIT 1",
            [$this->tenant->value, $row->get('id')],
        );
        if ($open !== null || in_array($row->get('state'), ['reserved', 'uploaded', 'unknown', 'deleting'], true)) {
            $result = 'unknown';
        }
        if ($result === 'absent' && $row->get('state') !== 'deleted') {
            $result = 'missing_object';
        }
        if ($result === 'verified' && $row->get('state') === 'deleted') {
            $result = 'unexpected_object';
        }
        return $result;
    }

    private function reconcileObject(D\RecoveryPlan $plan, JsonObject $row): void
    {
        if ($row->get('tenantId') !== $this->tenant->value) {
            self::fail('scope_mismatch', D\Outcome::Denied);
        }
        $key = $row->get('storageKey');
        if (!is_string($key) || !str_starts_with($key, $this->tenant->value . '/') || strlen($key) > 1024) {
            self::fail('scope_mismatch', D\Outcome::Denied);
        }
        if ($row->get('sourceId') === null) {
            $this->recordFinding($plan, 'objects', $row, 'unknown_object');
            return;
        }
        $source = new D\SourceId($row->get('sourceId'));
        if (!str_starts_with($key, $this->tenant->value . '/' . $source->value . '/')) {
            self::fail('scope_mismatch', D\Outcome::Denied);
        }
        $r = $this->db->row(
            'SELECT * FROM ' . $this->db->table('resource_ledger') . ' WHERE tenant_id=? AND source_id=? AND storage_id=? AND storage_key=?',
            [$this->tenant->value, $source->value, $row->get('storageId'), $key],
        );
        if (
            $r !== null
            && $r['state'] !== 'deleted'
            && $r['state'] !== 'unknown'
            && (($r['staging_id'] !== null && $r['staging_id'] === $row->get('stagingId')) || $r['object_version'] === $row->get('objectVersion'))
        ) {
            return;
        }
        $resource = $this->recordFinding($plan, 'objects', $r === null ? $row : $row->with('id', $r['id']), 'unknown_object');
        if ($r === null && $this->db->row('SELECT id FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?', [$this->tenant->value, $source->value]) !== null) {
            $this->db->execute(
                'INSERT INTO ' . $this->db->table('resource_ledger')
                . " (tenant_id,id,source_id,owner_kind,storage_id,storage_key,object_version,state,retention_hold) VALUES (?,?,?,'owned',?,?,?,'unknown',true) ON CONFLICT (tenant_id,id) DO NOTHING",
                [$this->tenant->value, $resource, $source->value, $row->get('storageId'), $key, $row->get('objectVersion')],
            );
            $this->db->execute(
                'UPDATE ' . $this->db->table('reconciliation_findings') . ' SET registered_resource=true WHERE tenant_id=? AND run_id=? AND resource_id=? AND stage=?',
                [$this->tenant->value, $plan->id->value, $resource, 'objects'],
            );
        }
    }

    private static function fail(string $code, D\Outcome $outcome = D\Outcome::Unknown): never
    {
        throw new D\DomainFailure($outcome, $code);
    }
}
