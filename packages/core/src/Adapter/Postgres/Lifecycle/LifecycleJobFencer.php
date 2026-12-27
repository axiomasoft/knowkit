<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Lifecycle;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Domain as D;

/** Cancels active jobs and marks in-flight resource writers/ledger rows uncertain during lifecycle transitions. */
final readonly class LifecycleJobFencer
{
    public function __construct(
        private Connection $db,
        private D\TenantId $tenant,
    ) {}

    public function fenceForVersion(D\SourceId $sourceId, D\SourceVersionId $versionId): void
    {
        $jobs = $this->db->execute(
            'SELECT id, fence FROM ' . $this->db->table('jobs')
            . " WHERE tenant_id=? AND source_id=? AND source_version_id=? AND state IN ('pending','leased') ORDER BY id FOR UPDATE",
            [$this->tenant->value, $sourceId->value, $versionId->value],
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($jobs as $job) {
            $this->cancelJobRow($job);
        }
    }

    public function fenceForSource(D\SourceId $sourceId): void
    {
        $jobs = $this->db->execute(
            'SELECT id, fence FROM ' . $this->db->table('jobs')
            . " WHERE tenant_id=? AND source_id=? AND state IN ('pending','leased') ORDER BY id FOR UPDATE",
            [$this->tenant->value, $sourceId->value],
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($jobs as $job) {
            $this->cancelJobRow($job);
        }
        $writers = $this->db->execute(
            'SELECT w.id, w.resource_id FROM ' . $this->db->table('resource_writers') . ' w JOIN '
            . $this->db->table('resource_ledger') . ' r ON r.tenant_id=w.tenant_id AND r.id=w.resource_id'
            . " WHERE w.tenant_id=? AND r.source_id=? AND w.state='active' ORDER BY w.id FOR UPDATE",
            [$this->tenant->value, $sourceId->value],
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->markWritersUncertain($writers);
    }

    /** @param array<string, mixed> $job */
    private function cancelJobRow(array $job): void
    {
        $nextFence = (new D\Decimal((string) $job['fence']))->next();
        $writers = $this->db->execute(
            'SELECT id, resource_id FROM ' . $this->db->table('resource_writers')
            . " WHERE tenant_id=? AND job_id=? AND state='active' ORDER BY id FOR UPDATE",
            [$this->tenant->value, $job['id']],
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->markWritersUncertain($writers);
        $this->db->execute(
            'UPDATE ' . $this->db->table('jobs')
            . " SET state='cancelled', cancel_requested=true, fence=?, uncertain_external_effect=uncertain_external_effect OR state='leased' OR ?"
            . " WHERE tenant_id=? AND id=? AND state IN ('pending','leased')",
            [$nextFence->value, $writers !== [], $this->tenant->value, $job['id']],
        );
    }

    /** @param array<int, array<string, mixed>> $writers */
    private function markWritersUncertain(array $writers): void
    {
        foreach ($writers as $w) {
            $this->db->execute(
                'UPDATE ' . $this->db->table('resource_writers') . " SET state='uncertain' WHERE tenant_id=? AND id=? AND state='active'",
                [$this->tenant->value, $w['id']],
            );
            $this->db->execute(
                'UPDATE ' . $this->db->table('resource_ledger')
                . " SET state=CASE WHEN state IN ('accepted','deleting','deleted') THEN state ELSE 'unknown' END WHERE tenant_id=? AND id=?",
                [$this->tenant->value, $w['resource_id']],
            );
        }
    }
}
