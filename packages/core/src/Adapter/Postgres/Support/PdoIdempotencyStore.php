<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Support;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Domain\{DomainFailure, Outcome};
use KnowKit\Domain\Contract\{Jcs, JsonObject, StrictJson};

/** Shared canonical JCS idempotency check for append-only PostgreSQL rows. */
final readonly class PdoIdempotencyStore
{
    public function __construct(private Connection $db) {}

    public function assertMatchesJson(
        string $table,
        string $tenantId,
        string $id,
        string $jsonColumn,
        JsonObject|string $expectedCanonical,
        string $conflictCode = 'idempotency_conflict',
    ): void {
        if (preg_match('/\A[a-z_][a-z0-9_]*\z/D', $table) !== 1 || preg_match('/\A[a-z_][a-z0-9_]*\z/D', $jsonColumn) !== 1) {
            throw new \InvalidArgumentException('Unsafe SQL identifier');
        }
        $row = $this->db->row(
            'SELECT ' . $jsonColumn . ' FROM ' . $this->db->table($table) . ' WHERE tenant_id=? AND id=?',
            [$tenantId, $id],
        );
        if ($row === null || $row[$jsonColumn] === null) {
            throw new DomainFailure(Outcome::Incompatible, $conflictCode);
        }
        $expected = is_string($expectedCanonical) ? $expectedCanonical : Jcs::canonicalize($expectedCanonical);
        if (Jcs::canonicalize(StrictJson::decode((string) $row[$jsonColumn])) !== $expected) {
            throw new DomainFailure(Outcome::Incompatible, $conflictCode);
        }
    }
}
