<?php

declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Graph;

use KnowKit\Adapter\Postgres\Catalog\{Connection, PdoCatalogTransaction};
use KnowKit\Adapter\Postgres\Support\TenantTxRunner;
use KnowKit\Domain\{ChunkId, ConceptEdge, TenantId, Ulid, ValueGuard};
use KnowKit\Port\ConceptEdgeIndex;

/** PostgreSQL 17 adapter for snapshot-scoped concept_edges. */
final readonly class PdoConceptEdgeIndex implements ConceptEdgeIndex
{
    /** Eight bound columns. 512 stays under PostgreSQL's 65535-parameter limit. */
    private const INSERT_BATCH = 512;
    public function __construct(
        private Connection $db,
        private PdoCatalogTransaction $tx,
    ) {
        if ($db !== $tx->db) {
            throw new \InvalidArgumentException('Shared transaction required');
        }
    }

    /** @param list<ConceptEdge> $edges */
    public function putEdges(Ulid $tenantId, Ulid $kbId, Ulid $snapshotId, array $edges): void
    {
        ValueGuard::objects($edges, ConceptEdge::class, 8192);
        if ($edges === []) {
            return;
        }

        $tenant = $tenantId instanceof TenantId ? $tenantId : new TenantId($tenantId->value);
        (new TenantTxRunner($this->tx, $tenant))->write(function () use ($tenant, $kbId, $snapshotId, $edges): void {
            $sql = 'INSERT INTO ' . $this->db->table('concept_edges')
                . ' (tenant_id, kb_id, snapshot_id, from_chunk_id, to_chunk_id, relation, weight_bps, origin)'
                . ' SELECT ?, ?, ?, r.from_chunk_id, r.to_chunk_id, r.relation, r.weight_bps, r.origin'
                . ' FROM jsonb_to_recordset(?::jsonb) AS r('
                . 'from_chunk_id text, to_chunk_id text, relation text, weight_bps integer, origin text)'
                . ' ON CONFLICT (tenant_id, kb_id, snapshot_id, from_chunk_id, relation, to_chunk_id) DO NOTHING';
            foreach (array_chunk($edges, self::INSERT_BATCH) as $batch) {
                $records = [];
                foreach ($batch as $edge) {
                    $records[] = [
                        'from_chunk_id' => $edge->fromChunkId->value,
                        'to_chunk_id' => $edge->toChunkId->value,
                        'relation' => $edge->relation,
                        'weight_bps' => $edge->weightBps,
                        'origin' => $edge->origin,
                    ];
                }
                $this->db->execute($sql, [
                    $tenant->value,
                    $kbId->value,
                    $snapshotId->value,
                    json_encode($records, JSON_THROW_ON_ERROR),
                ]);
            }
        });
    }

    /**
     * @param list<Ulid> $fromChunkIds
     * @param list<string> $allowedRelations
     * @return list<ConceptEdge>
     */
    public function neighbors(
        Ulid $tenantId,
        Ulid $kbId,
        Ulid $snapshotId,
        array $fromChunkIds,
        array $allowedRelations,
        int $limit,
    ): array {
        ValueGuard::objects($fromChunkIds, Ulid::class, 512);
        ValueGuard::strings($allowedRelations, unique: true, codes: true);
        if ($limit < 1 || $limit > 1024) {
            throw new \InvalidArgumentException('limit must be integer 1..1024');
        }
        if ($fromChunkIds === [] || $allowedRelations === []) {
            return [];
        }

        $sql = 'SELECT from_chunk_id, to_chunk_id, relation, weight_bps, origin'
            . ' FROM ' . $this->db->table('concept_edges')
            . ' WHERE tenant_id = ? AND kb_id = ? AND snapshot_id = ?'
            . ' AND from_chunk_id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))'
            . ' AND relation IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))'
            . ' ORDER BY weight_bps DESC, from_chunk_id ASC, relation ASC, to_chunk_id ASC'
            . ' LIMIT ?';

        $stmt = $this->db->execute($sql, [
            $tenantId->value,
            $kbId->value,
            $snapshotId->value,
            json_encode(array_map(static fn (Ulid $id): string => $id->value, $fromChunkIds), JSON_THROW_ON_ERROR),
            json_encode($allowedRelations, JSON_THROW_ON_ERROR),
            $limit,
        ]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $result = [];
        foreach ($rows as $row) {
            $result[] = new ConceptEdge(
                new ChunkId((string) $row['from_chunk_id']),
                new ChunkId((string) $row['to_chunk_id']),
                (string) $row['relation'],
                (int) $row['weight_bps'],
                (string) $row['origin'],
            );
        }

        return $result;
    }
}
