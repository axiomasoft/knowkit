<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Reconciliation;

use KnowKit\Adapter\Postgres\Catalog\{Connection, PdoCatalogTransaction};
use KnowKit\Adapter\Postgres\Support\{PgTime, TenantTxRunner};
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\{Jcs, JsonObject, StrictJson};
use KnowKit\Port\{IdGenerator, ReconciliationStore};

/** Tenant guard and checkpoint CAS adapt the pinned PostgresGraph; P3.7-reuse.json. */
final readonly class PdoReconciliationStore implements ReconciliationStore
{
    private TenantTxRunner $runner;
    private JournalReplayer $journalReplayer;
    private StageReconciler $stageReconciler;

    public function __construct(
        private Connection $db,
        PdoCatalogTransaction $tx,
        private D\TenantId $tenant,
        IdGenerator $ids,
    ) {
        if ($tx->db !== $db) {
            throw new \InvalidArgumentException('Shared transaction required');
        }
        $this->runner = new TenantTxRunner($tx, $tenant);
        $this->journalReplayer = new JournalReplayer($db, $tx, $tenant);
        $this->stageReconciler = new StageReconciler($db, $tenant, $ids);
    }

    private function scoped(D\RecoveryPlan $plan): void
    {
        if (!$this->tenant->equals($plan->tenantId)) {
            self::fail('scope_mismatch', D\Outcome::Denied);
        }
    }

    /**
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    private function guarded(D\RecoveryPlan $plan, \Closure $call): mixed
    {
        $this->scoped($plan);
        return $this->runner->write(function () use ($plan, $call): mixed {
            $this->db->execute("SELECT set_config('knowkit.recovery_run',?,true)", [$plan->id->value]);
            return $call();
        });
    }

    public function start(D\RecoveryPlan $plan): void
    {
        $this->guarded($plan, function () use ($plan): void {
            $t = $this->db->row('SELECT * FROM ' . $this->db->table('tenants') . ' WHERE id=?', [$this->tenant->value]);
            if ($t === null) {
                self::fail('scope_mismatch', D\Outcome::Denied);
            }
            $existing = $this->db->row(
                'SELECT fingerprint FROM ' . $this->db->table('reconciliation_runs') . ' WHERE tenant_id=? AND id=?',
                [$this->tenant->value, $plan->id->value],
            );
            if ($existing !== null) {
                if ($existing['fingerprint'] !== $plan->fingerprint() || $t['reconciliation_run_id'] !== $plan->id->value) {
                    self::fail('recovery_identity_conflict', D\Outcome::Incompatible);
                }
                return;
            }
            $this->db->execute(
                'INSERT INTO ' . $this->db->table('reconciliation_runs')
                . " (tenant_id,id,fingerprint,plan_json,stage,digest,recovery_sequence) VALUES (?,?,?,?::jsonb,'journal',?,?)",
                [
                    $this->tenant->value,
                    $plan->id->value,
                    $plan->fingerprint(),
                    Jcs::canonicalize($plan->wire()),
                    $plan->backupJournalDigest->value,
                    $plan->backupSequence->value,
                ],
            );
            $this->db->execute(
                'UPDATE ' . $this->db->table('tenants') . " SET serving_state='blocked',restore_receipt_id=NULL,reconciliation_run_id=? WHERE id=?",
                [$plan->id->value, $this->tenant->value],
            );
        });
    }

    /** @phpstan-impure */
    public function checkpoint(D\RecoveryPlan $plan): array
    {
        $this->scoped($plan);
        $r = $this->db->row(
            'SELECT r.* FROM ' . $this->db->table('reconciliation_runs') . ' r JOIN ' . $this->db->table('tenants')
            . ' t ON t.id=r.tenant_id AND t.reconciliation_run_id=r.id WHERE r.tenant_id=? AND r.id=? AND r.fingerprint=?',
            [$this->tenant->value, $plan->id->value, $plan->fingerprint()],
        );
        if ($r === null) {
            self::fail('recovery_identity_conflict', D\Outcome::Incompatible);
        }
        return RecoveryCheckpoint::fromRow($r)->toArray();
    }

    public function scan(D\RecoveryPlan $plan, string $stage, ?string $after, int $limit): array
    {
        $this->scoped($plan);
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Bounded scan required');
        }
        if ($after !== null) {
            new D\Ulid($after);
        }
        $table = match ($stage) {
            'ledger' => 'resource_ledger',
            'manifests' => 'index_generations',
            'outbox' => 'outbox',
            default => throw new \InvalidArgumentException('Known scan required'),
        };
        $columns = match ($stage) {
            'ledger' => 'id,source_id,owner_kind,storage_id,storage_key,object_version,staging_id,digest,byte_length::text,state,resource_class,retention_hold,retention_until',
            'manifests' => 'id,kb_id,profile_id,state,manifest_digest,manifest_json::text,embedding_space_digest,chunk_count::text',
            'outbox' => 'id,event_json::text,payload_digest,aggregate_version::text',
        };
        $filter = $stage === 'ledger'
            ? ' AND NOT EXISTS (SELECT 1 FROM ' . $this->db->table('reconciliation_findings')
              . ' f WHERE f.tenant_id=r.tenant_id AND f.run_id=? AND f.resource_id=r.id AND f.registered_resource)'
            : '';
        $values = [$this->tenant->value, $after, $after];
        if ($stage === 'ledger') {
            $values[] = $plan->id->value;
        }
        $rows = $this->db->execute(
            'SELECT ' . $columns . ' FROM ' . $this->db->table($table) . ' r'
            . ' WHERE r.tenant_id=? AND (CAST(? AS text) IS NULL OR r.id>?)' . $filter . ' ORDER BY r.id LIMIT ' . $limit,
            $values,
        )->fetchAll(\PDO::FETCH_ASSOC);
        return array_values(array_map(function ($r) use ($stage): JsonObject {
            $json = match ($stage) {
                'manifests' => 'manifest_json',
                'outbox' => 'event_json',
                default => null,
            };
            if ($json !== null && $r[$json] !== null) {
                $r[$json] = Jcs::canonicalize(StrictJson::decode($r[$json]));
            }
            if ($stage === 'ledger' && $r['retention_until'] !== null) {
                $r['retention_until'] = PgTime::normalize((string) $r['retention_until']);
            }
            return new JsonObject(['tenantId' => $this->tenant->value, ...$r]);
        }, $rows));
    }

    public function advance(D\RecoveryPlan $plan, array $before, array $after, array $rows, array $outcomes): void
    {
        $this->guarded($plan, function () use ($plan, $before, $after, $rows, $outcomes): void {
            if ($this->checkpoint($plan) !== $before) {
                self::fail('recovery_checkpoint_conflict', D\Outcome::Incompatible);
            }
            if ($before['stage'] === 'journal') {
                $this->journalReplayer->replayBatch($rows);
            } elseif ($before['stage'] === 'objects') {
                $this->stageReconciler->reconcileObjects($plan, $rows);
            } elseif (in_array($before['stage'], ['ledger', 'manifests', 'outbox'], true)) {
                $actual = $this->scan($plan, $before['stage'], $before['cursor'], max(1, count($rows)));
                $this->stageReconciler->reconcileScannedStage($plan, $before['stage'], $actual, $rows, $outcomes);
            }
            if (in_array($before['stage'], ['objects', 'ledger', 'manifests', 'outbox'], true) && $rows === [] && $after['stage'] !== $before['stage']) {
                $this->stageReconciler->checkInventoryComplete($plan, $before);
            }
            if ($after['stage'] === 'ready') {
                $after['stage'] = $this->stageReconciler->evaluateReadyGate($plan);
            }
            $updatedRun = $this->db->execute(
                'UPDATE ' . $this->db->table('reconciliation_runs')
                . ' SET stage=?,cursor=?,scanned=?,digest=?,recovery_sequence=?,revision=revision+1 WHERE tenant_id=? AND id=? AND revision=?',
                [$after['stage'], $after['cursor'], $after['count'], $after['digest'], $after['sequence'], $this->tenant->value, $plan->id->value, $before['revision']],
            );
            if ($updatedRun->rowCount() !== 1) {
                self::fail('recovery_checkpoint_conflict', D\Outcome::Incompatible);
            }
            if ($after['stage'] === 'ready') {
                $this->db->execute(
                    'INSERT INTO ' . $this->db->table('restore_receipts') . " VALUES (?,?,?,true,?,?,true,'ready')",
                    [$this->tenant->value, $plan->id->value, $plan->cutoff->value, $after['sequence'], $plan->journalDigest->value],
                );
                $this->db->execute(
                    'UPDATE ' . $this->db->table('tenants') . " SET serving_state='ready',restore_receipt_id=? WHERE id=?",
                    [$plan->id->value, $this->tenant->value],
                );
            }
        });
    }

    private static function fail(string $code, D\Outcome $outcome = D\Outcome::Unknown): never
    {
        throw new D\DomainFailure($outcome, $code);
    }
}
