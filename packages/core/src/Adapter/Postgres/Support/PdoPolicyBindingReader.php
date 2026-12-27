<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Support;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Domain\{DomainFailure, KbId, Outcome, SourceId, TenantId};
use KnowKit\Domain\Contract\JsonObject;

/** Shared tenant readiness, KB removal, and batch source policy-epoch reader for PostgreSQL adapters. */
final readonly class PdoPolicyBindingReader
{
    public function __construct(private Connection $db) {}

    /** @return array<string, mixed> */
    public function requireReadyTenant(
        TenantId $tenantId,
        string $errorCode = 'tenant_blocked',
        Outcome $outcome = Outcome::Unavailable,
    ): array {
        $tenant = $this->db->row(
            'SELECT id, tenant_policy_epoch, serving_state FROM ' . $this->db->table('tenants') . ' WHERE id=?',
            [$tenantId->value],
        );
        if ($tenant === null || $tenant['serving_state'] !== 'ready') {
            throw new DomainFailure($outcome, $errorCode);
        }
        return $tenant;
    }

    /** @return array<string, mixed> */
    public function requireActiveKb(
        TenantId $tenantId,
        KbId $kbId,
        string $errorCode = 'scope_mismatch',
        Outcome $outcome = Outcome::Denied,
    ): array {
        $kb = $this->db->row(
            'SELECT kb_policy_epoch, removed_at FROM ' . $this->db->table('knowledge_bases') . ' WHERE tenant_id=? AND id=?',
            [$tenantId->value, $kbId->value],
        );
        if ($kb === null || $kb['removed_at'] !== null) {
            throw new DomainFailure($outcome, $errorCode);
        }
        return $kb;
    }

    /**
     * Reads a KB row once (allowing absence for create/pre-check flows) and rejects removed KBs unless permitted.
     *
     * @return array{kbEpoch: string, row: array<string, mixed>|null}
     */
    public function kbAllowingMissing(
        TenantId $tenantId,
        KbId $kbId,
        bool $allowRemoved = false,
        string $removedCode = 'knowledge_base_removed',
    ): array {
        $row = $this->db->row(
            'SELECT * FROM ' . $this->db->table('knowledge_bases') . ' WHERE tenant_id=? AND id=?',
            [$tenantId->value, $kbId->value],
        );
        if (($row['removed_at'] ?? null) !== null && !$allowRemoved) {
            throw new DomainFailure(Outcome::Denied, $removedCode);
        }
        return [
            'kbEpoch' => (string) ($row['kb_policy_epoch'] ?? '0'),
            'row' => $row,
        ];
    }

    public function findSourceEpoch(TenantId $tenantId, SourceId $sourceId): ?JsonObject
    {
        $row = $this->db->row(
            'SELECT lifecycle_epoch, source_policy_epoch FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?',
            [$tenantId->value, $sourceId->value],
        );
        if ($row === null) {
            return null;
        }
        return new JsonObject([
            'sourceId' => $sourceId->value,
            'lifecycleEpoch' => (string) $row['lifecycle_epoch'],
            'sourcePolicyEpoch' => (string) $row['source_policy_epoch'],
        ]);
    }

    /**
     * Reads policy & lifecycle epochs for a batch of sources, preserving input order.
     *
     * @param list<SourceId> $sourceIds
     * @return list<JsonObject>
     */
    public function sourceEpochs(
        TenantId $tenantId,
        array $sourceIds,
        ?KbId $requireActiveInKb = null,
        bool $checkTombstones = true,
        string $missingCode = 'source_unusable',
        Outcome $missingOutcome = Outcome::Denied,
    ): array {
        if ($sourceIds === []) {
            return [];
        }
        $idValues = array_map(static fn(SourceId $id): string => $id->value, $sourceIds);
        $idsJson = json_encode($idValues, JSON_THROW_ON_ERROR);
        if ($requireActiveInKb === null) {
            $sql = 'SELECT id, lifecycle_epoch, source_policy_epoch FROM ' . $this->db->table('sources')
                . ' WHERE tenant_id=? AND id IN (SELECT value FROM jsonb_array_elements_text(CAST(? AS jsonb)))';
            $params = [$tenantId->value, $idsJson];
        } else {
            $tombstoneClause = $checkTombstones
                ? ' AND NOT EXISTS (SELECT 1 FROM ' . $this->db->table('tombstones') . ' t WHERE t.tenant_id=s.tenant_id AND t.source_id=s.id)'
                : '';
            $sql = 'SELECT s.id, s.lifecycle_epoch, s.source_policy_epoch FROM ' . $this->db->table('sources') . ' s'
                . " WHERE s.tenant_id=? AND s.lifecycle_state='active'"
                . ' AND s.id IN (SELECT value FROM jsonb_array_elements_text(CAST(? AS jsonb)))'
                . ' AND EXISTS (SELECT 1 FROM ' . $this->db->table('source_memberships') . ' m WHERE m.tenant_id=s.tenant_id AND m.kb_id=? AND m.source_id=s.id)'
                . $tombstoneClause;
            $params = [$tenantId->value, $idsJson, $requireActiveInKb->value];
        }
        $byId = [];
        foreach ($this->db->execute($sql, $params)->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $byId[(string) $row['id']] = $row;
        }
        $epochs = [];
        foreach ($sourceIds as $sourceId) {
            $row = $byId[$sourceId->value] ?? null;
            if ($row === null) {
                throw new DomainFailure($missingOutcome, $missingCode);
            }
            $epochs[] = new JsonObject([
                'sourceId' => $sourceId->value,
                'sourcePolicyEpoch' => (string) $row['source_policy_epoch'],
                'lifecycleEpoch' => (string) $row['lifecycle_epoch'],
            ]);
        }
        return $epochs;
    }

    /** @param list<JsonObject> $sources */
    public static function binding(string $tenantPolicyEpoch, string $kbPolicyEpoch, array $sources = []): JsonObject
    {
        return new JsonObject([
            'tenantPolicyEpoch' => $tenantPolicyEpoch,
            'kbPolicyEpoch' => $kbPolicyEpoch,
            'sources' => $sources,
        ]);
    }
}
