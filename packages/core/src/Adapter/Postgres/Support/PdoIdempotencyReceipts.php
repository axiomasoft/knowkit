<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Support;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Domain\{DomainFailure, Outcome, TenantId, UtcInstant};
use KnowKit\Domain\Contract\{JsonObject, StrictJson};

/** Shared replay and acceptance helper for `idempotency_receipts` with constant-time fingerprint checks. */
final readonly class PdoIdempotencyReceipts
{
    public function __construct(private Connection $db) {}

    public function replayJson(
        TenantId $tenantId,
        string $key,
        string $operation,
        string $fingerprint,
        string $conflictCode = 'idempotency_conflict',
        Outcome $conflictOutcome = Outcome::Incompatible,
    ): ?string {
        $row = $this->db->row(
            'SELECT operation, request_fingerprint, response_blob FROM ' . $this->db->table('idempotency_receipts') . ' WHERE tenant_id=? AND key=?',
            [$tenantId->value, $key],
        );
        if ($row === null) {
            return null;
        }
        if ($row['operation'] !== $operation || !hash_equals($fingerprint, (string) $row['request_fingerprint'])) {
            throw new DomainFailure($conflictOutcome, $conflictCode);
        }
        return (string) $row['response_blob'];
    }

    public function replayObject(
        TenantId $tenantId,
        string $key,
        string $operation,
        string $fingerprint,
        string $conflictCode = 'idempotency_conflict',
        Outcome $conflictOutcome = Outcome::Incompatible,
    ): ?JsonObject {
        $json = $this->replayJson($tenantId, $key, $operation, $fingerprint, $conflictCode, $conflictOutcome);
        if ($json === null) {
            return null;
        }
        $decoded = StrictJson::decode($json);
        if (!$decoded instanceof JsonObject) {
            throw new DomainFailure($conflictOutcome, $conflictCode);
        }
        return $decoded;
    }

    /** @return array<string, mixed>|null */
    public function replayArray(
        TenantId $tenantId,
        string $key,
        string $operation,
        string $fingerprint,
        string $conflictCode = 'idempotency_conflict',
        Outcome $conflictOutcome = Outcome::Incompatible,
    ): ?array {
        $json = $this->replayJson($tenantId, $key, $operation, $fingerprint, $conflictCode, $conflictOutcome);
        if ($json === null) {
            return null;
        }
        /** @var array<string, mixed> */
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function accept(
        TenantId $tenantId,
        string $receiptId,
        string $key,
        string $operation,
        string $fingerprint,
        string $responseJson,
        UtcInstant $acceptedAt,
    ): void {
        $this->db->execute(
            'INSERT INTO ' . $this->db->table('idempotency_receipts')
            . ' (tenant_id,id,key,operation,request_fingerprint,response_blob,accepted_at) VALUES (?,?,?,?,?,?::jsonb,?)',
            [
                $tenantId->value,
                $receiptId,
                $key,
                $operation,
                $fingerprint,
                $responseJson,
                $acceptedAt->value,
            ],
        );
    }

    /**
     * Atomically reserves a receipt or validates an existing replay using ON CONFLICT DO NOTHING.
     *
     * @return array{inserted: bool, responseJson: string}
     */
    public function reserveOrReplay(
        TenantId $tenantId,
        string $receiptId,
        string $key,
        string $operation,
        string $fingerprint,
        string $responseJson,
        ?UtcInstant $acceptedAt = null,
        string $conflictCode = 'idempotency_conflict',
    ): array {
        if ($acceptedAt === null) {
            $this->db->execute(
                'INSERT INTO ' . $this->db->table('idempotency_receipts')
                . ' (tenant_id,id,key,operation,request_fingerprint,response_blob,accepted_at) VALUES (?,?,?,?,?,?::jsonb,clock_timestamp())'
                . ' ON CONFLICT (tenant_id,key) DO NOTHING',
                [$tenantId->value, $receiptId, $key, $operation, $fingerprint, $responseJson],
            );
        } else {
            $this->db->execute(
                'INSERT INTO ' . $this->db->table('idempotency_receipts')
                . ' (tenant_id,id,key,operation,request_fingerprint,response_blob,accepted_at) VALUES (?,?,?,?,?,?::jsonb,?)'
                . ' ON CONFLICT (tenant_id,key) DO NOTHING',
                [$tenantId->value, $receiptId, $key, $operation, $fingerprint, $responseJson, $acceptedAt->value],
            );
        }
        $stored = $this->db->row(
            'SELECT id, operation, request_fingerprint, response_blob FROM ' . $this->db->table('idempotency_receipts') . ' WHERE tenant_id=? AND key=?',
            [$tenantId->value, $key],
        );
        if ($stored === null || $stored['operation'] !== $operation || !hash_equals($fingerprint, (string) $stored['request_fingerprint'])) {
            throw new DomainFailure(Outcome::Incompatible, $conflictCode);
        }
        return [
            'inserted' => $stored['id'] === $receiptId,
            'responseJson' => (string) $stored['response_blob'],
        ];
    }
}
