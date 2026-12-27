<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Catalog;

use KnowKit\Domain\{Decimal, DomainFailure, GenerationId, JobId, KbId, LockMode, Outcome, SnapshotId, SourceId, TenantId, Ulid};
use KnowKit\Port\CatalogTransaction;

/** AgenTools transaction/rollback pattern adapted; ordered semantic guards are KnowKit-specific. */
final class PdoCatalogTransaction implements CatalogTransaction
{
    private ?TenantId $tenant = null;
    private ?LockMode $tenantMode = null;
    private int $stage = 0;
    /** @var array<int, string> */
    private array $last = [];
    /** @var array<int, array<string, LockMode>> */
    private array $held = [];

    public function __construct(
        public readonly Connection $db,
        private readonly TransactionTimeouts $timeouts = new TransactionTimeouts(),
    ) {}

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(callable $operation): mixed
    {
        if ($this->db->pdo->inTransaction()) {
            throw new \LogicException('Caller transaction already active');
        }
        $this->tenant = null;
        $this->tenantMode = null;
        $this->stage = 0;
        $this->last = [];
        $this->held = [];
        $started = hrtime(true);
        $committing = false;
        try {
            $this->db->pdo->beginTransaction();
            $this->db->execute('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->db->row(
                "SELECT set_config('lock_timeout', ?, true), set_config('statement_timeout', ?, true)",
                [$this->timeouts->lockTimeout, $this->timeouts->statementTimeout],
            );
            $result = $operation();
            if (hrtime(true) - $started >= $this->timeouts->deadlineNs) {
                throw new DomainFailure(Outcome::Unavailable, 'transaction_deadline');
            }
            $committing = true;
            if (!$this->db->pdo->commit()) {
                throw new DomainFailure(Outcome::Unknown, 'commit_unknown');
            }
            return $result;
        } catch (\Throwable $error) {
            try {
                $this->rollbackIfActive();
            } catch (\Throwable) {
                // A lost connection must never replace an ambiguous commit with response bytes.
            }
            if ($committing) {
                throw new DomainFailure(Outcome::Unknown, 'commit_unknown');
            }
            if ($error instanceof \PDOException) {
                throw new DomainFailure(Outcome::Unavailable, 'storage_unavailable');
            }
            throw $error;
        } finally {
            $this->tenant = null;
            $this->tenantMode = null;
            $this->last = [];
            $this->held = [];
        }
    }

    private function rollbackIfActive(): void
    {
        if ($this->db->pdo->inTransaction()) {
            $this->db->pdo->rollBack();
        }
    }

    public function requireTenant(TenantId $tenant, bool $write = false): void
    {
        if (!$this->db->pdo->inTransaction() || $this->tenant === null || !$this->tenant->equals($tenant)) {
            throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
        }
        if ($write && $this->tenantMode !== LockMode::Update) {
            throw new \LogicException('Tenant update guard required');
        }
    }

    /**
     * A tenant update barrier is sufficient; shared usage writes require every affected source guard.
     *
     * @param list<string> $sources
     */
    public function requireUsageGuards(TenantId $tenant, KbId $kb, array $sources): void
    {
        $this->requireTenant($tenant);
        if ($this->tenantMode === LockMode::Update) {
            return;
        }
        if (!isset($this->held[1][$kb->value])) {
            throw new \LogicException('Usage KB guard required');
        }
        foreach ($sources as $source) {
            if (!isset($this->held[2][$source])) {
                throw new \LogicException('Usage ancestor source guard required');
            }
        }
    }

    public function lockTenant(TenantId $tenantId, LockMode $mode = LockMode::Update): void
    {
        if (!$this->db->pdo->inTransaction() || $this->tenant !== null) {
            throw new \LogicException('Tenant guard must be first');
        }
        $lockFn = $mode === LockMode::Share ? 'pg_advisory_xact_lock_shared' : 'pg_advisory_xact_lock';
        $this->db->execute(
            'SELECT ' . $lockFn . '(hashtextextended(?,0))',
            [$this->db->schema . ':tenant:' . $tenantId->value],
        );
        $this->db->execute(
            'SELECT id FROM ' . $this->db->table('tenants') . ' WHERE id=? FOR ' . ($mode === LockMode::Update ? 'UPDATE' : 'SHARE'),
            [$tenantId->value],
        );
        $this->tenant = $tenantId;
        $this->tenantMode = $mode;
    }

    private function lock(string $table, Ulid $id, LockMode $mode, int $stage): void
    {
        $tenant = $this->tenant;
        if ($tenant === null) {
            throw new \LogicException('Tenant guard required');
        }
        $this->requireTenant($tenant);
        if ($stage < $this->stage || (isset($this->last[$stage]) && strcmp($id->value, $this->last[$stage]) <= 0)) {
            throw new \LogicException('Sorted unique lock order required');
        }
        $this->stage = $stage;
        $this->last[$stage] = $id->value;
        $row = $this->db->row(
            'SELECT id FROM ' . $this->db->table($table) . ' WHERE tenant_id=? AND id=? FOR ' .
            ($mode === LockMode::Update ? 'UPDATE' : 'SHARE'),
            [$tenant->value, $id->value],
        );
        if ($row === null) {
            throw new DomainFailure(Outcome::Incompatible, 'resource_missing');
        }
        $this->held[$stage][$id->value] = $mode;
    }

    public function lockKb(KbId $kbId, LockMode $mode): void
    {
        $this->lock('knowledge_bases', $kbId, $mode, 1);
    }

    public function lockSources(array $sourceIds, LockMode $mode): void
    {
        $tenant = $this->tenant;
        if ($tenant === null) {
            throw new \LogicException('Tenant guard required');
        }
        $this->requireTenant($tenant);
        if ($sourceIds === []) {
            return;
        }
        $values = [];
        $last = $this->last[2] ?? null;
        if (2 < $this->stage) {
            throw new \LogicException('Sorted unique lock order required');
        }
        foreach ($sourceIds as $id) {
            $source = $this->sourceId($id);
            if ($last !== null && strcmp($source->value, $last) <= 0) {
                throw new \LogicException('Sorted unique lock order required');
            }
            $last = $source->value;
            $values[] = $source->value;
        }
        $this->stage = 2;
        $this->last[2] = $last;
        if (count($values) === 1) {
            $row = $this->db->row(
                'SELECT id FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=? FOR ' .
                ($mode === LockMode::Update ? 'UPDATE' : 'SHARE'),
                [$tenant->value, $values[0]],
            );
            if ($row === null) {
                throw new DomainFailure(Outcome::Incompatible, 'resource_missing');
            }
        } else {
            $stmt = $this->db->execute(
                'SELECT id FROM ' . $this->db->table('sources')
                . ' WHERE tenant_id=? AND id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))'
                . ' ORDER BY id COLLATE "C" FOR ' . ($mode === LockMode::Update ? 'UPDATE' : 'SHARE'),
                [$tenant->value, json_encode($values, JSON_THROW_ON_ERROR)],
            );
            $found = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            $stmt->closeCursor();
            if (count($found) !== count($values)) {
                throw new DomainFailure(Outcome::Incompatible, 'resource_missing');
            }
        }
        foreach ($values as $value) {
            $this->held[2][$value] = $mode;
        }
    }

    private function sourceId(mixed $id): SourceId
    {
        if (!$id instanceof SourceId) {
            throw new \InvalidArgumentException('Source IDs required');
        }
        return $id;
    }

    public function lockGeneration(GenerationId $generationId, LockMode $mode): void
    {
        $this->lock('index_generations', $generationId, $mode, 3);
    }

    public function lockJob(JobId $jobId, LockMode $mode): void
    {
        $this->lock('jobs', $jobId, $mode, 4);
    }

    public function casPointer(KbId $kbId, SnapshotId $snapshotId, Decimal $expectedPointerVersion): bool
    {
        $tenant = $this->tenant;
        if ($tenant === null) {
            throw new \LogicException('Tenant guard required');
        }
        $this->requireTenant($tenant, true);
        if (($this->held[1][$kbId->value] ?? null) !== LockMode::Update) {
            throw new \LogicException('KB update guard required');
        }
        return $this->db->execute(
            'UPDATE ' . $this->db->table('knowledge_bases') . ' k SET active_snapshot_id=?,pointer_version=pointer_version+1
            WHERE tenant_id=? AND id=? AND pointer_version=? AND EXISTS (SELECT 1 FROM ' . $this->db->table('publication_snapshots') .
            ' s WHERE s.tenant_id=k.tenant_id AND s.kb_id=k.id AND s.id=? AND s.sealed)',
            [$snapshotId->value, $tenant->value, $kbId->value, $expectedPointerVersion->value, $snapshotId->value],
        )->rowCount() === 1;
    }
}
