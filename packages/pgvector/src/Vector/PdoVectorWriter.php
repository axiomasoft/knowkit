<?php

declare(strict_types=1);

namespace KnowKit\PgVector\Vector;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Adapter\Postgres\Catalog\PdoCatalogTransaction;
use KnowKit\Adapter\Postgres\IndexGenerations\ResourceInventory;
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\Jcs;
use KnowKit\PgVector\Domain\DocumentVectors;
use KnowKit\PgVector\Domain\ManifestView;
use KnowKit\PgVector\Domain\VectorPayload;
use KnowKit\Port\IdGenerator;

/** Caller owns the catalog transaction and tenant update guard. All provider I/O is already complete. */
final readonly class PdoVectorWriter
{
    private const WRITE_BATCH_SIZE = 256;

    public function __construct(
        private Connection $db,
        private PdoCatalogTransaction $tx,
        private PdoGenerationBackend $backend,
        private DocumentVectors $documents,
        private IdGenerator $ids,
    ) {
        if ($db !== $tx->db) {
            throw new \InvalidArgumentException('Shared catalog connection required');
        }
    }

    public function index(ManifestView $view, D\ChunkSet $set, D\EmbeddingSpace $space): D\IndexReceipt
    {
        $this->tx->requireTenant($view->tenant, true);
        if (!$view->tenant->equals($set->revisionRef->sourceRef->tenantId)) {
            self::denied();
        }
        $generation = $this->backend->generation($view);
        if ($generation['state'] !== 'building') {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'generation_sealed');
        }
        $digest = $view->setDigest($set);
        $this->documents->assertInventory($view);
        $payloads = $this->documents->forSet($set, $space);
        (new ResourceInventory($this->db))->assertExact($view->candidate);
        $this->stageSpace($view, $space);
        $this->writeBatch($view, $set->chunks, $payloads, $space);
        $this->db->execute('UPDATE ' . $this->db->table('index_generations') . ' g SET chunk_count=(SELECT count(*) FROM '
            . $this->db->table('index_memberships') . ' i WHERE i.tenant_id=g.tenant_id AND i.generation_id=g.id)
            WHERE g.tenant_id=? AND g.id=?', [$view->tenant->value, $view->generation->value]);

        return new D\IndexReceipt($view->tenant, $view->generation, $set->chunkSetId, $digest,
            count($set->chunks), $view->fingerprint);
    }

    private function stageSpace(ManifestView $view, D\EmbeddingSpace $space): void
    {
        $table = $this->db->table('vector_generations');
        $this->db->execute("INSERT INTO $table (tenant_id,generation_id,manifest_digest,space_digest,space_json,storage_format)
            VALUES (?,?,?,?,?,?) ON CONFLICT (tenant_id,generation_id) DO NOTHING",
            [$view->tenant->value, $view->generation->value, $view->candidate->digest->value,
                $space->digest()->value, Jcs::canonicalize($space->toWire()), $space->storageFormat]);
        $this->backend->assertSpaceReceipt($view);
    }

    /**
     * @param list<D\Chunk> $chunks
     * @param array<string, VectorPayload> $payloads
     */
    private function writeBatch(ManifestView $view, array $chunks, array $payloads, D\EmbeddingSpace $space): void
    {
        if ($chunks === []) {
            return;
        }
        $format = VectorStorageFormat::fromString($space->storageFormat);
        $membersTable = $this->db->table('index_memberships');
        $vectorsTable = $format->table($this->db);
        $tenantId = $view->tenant->value;
        $generationId = $view->generation->value;
        $spaceDigest = $view->fingerprint->value;

        foreach (array_chunk($chunks, self::WRITE_BATCH_SIZE) as $batch) {
            $memberRows = [];
            $vectorRows = [];
            foreach ($batch as $chunk) {
                $ref = $chunk->ref;
                $chunkId = $ref->chunkId->value;
                $payload = $payloads[$chunkId];
                $memberRows[] = [
                    'id' => $this->ids->next()->value,
                    'chunk_id' => $chunkId,
                    'chunk_digest' => $ref->chunkDigest->value,
                    'source_version_id' => $ref->revisionRef->sourceRef->sourceVersionId->value,
                    'revision_id' => $ref->revisionRef->documentRevisionId->value,
                    'chunk_set_id' => $ref->chunkSetId->value,
                ];
                if ($format === VectorStorageFormat::BinaryQuantized) {
                    $vectorRows[] = [
                        'chunk_id' => $chunkId,
                        'vector_digest' => $payload->digest,
                        'bits' => VectorStorageFormat::bitString($payload->values),
                        'literal' => $payload->literal,
                    ];
                } else {
                    $vectorRows[] = [
                        'chunk_id' => $chunkId,
                        'vector_digest' => $payload->digest,
                        'literal' => $payload->literal,
                    ];
                }
            }

            $memberJson = json_encode($memberRows, JSON_THROW_ON_ERROR);
            $insertedMembers = $this->db->execute(
                "INSERT INTO $membersTable (id,tenant_id,generation_id,chunk_id,chunk_digest,source_version_id,revision_id,chunk_set_id)
                 SELECT r.id,?,?,r.chunk_id,r.chunk_digest,r.source_version_id,r.revision_id,r.chunk_set_id
                 FROM jsonb_to_recordset(?::jsonb) AS r(
                     id text, chunk_id text, chunk_digest text, source_version_id text, revision_id text, chunk_set_id text
                 )
                 ON CONFLICT (tenant_id,generation_id,chunk_id) DO NOTHING
                 RETURNING chunk_id",
                [$tenantId, $generationId, $memberJson],
            )->fetchAll(\PDO::FETCH_COLUMN);
            if (count($insertedMembers) < count($memberRows)) {
                $matched = (int) $this->db->execute(
                    "SELECT count(*) FROM $membersTable m
                     JOIN jsonb_to_recordset(?::jsonb) AS r(
                         id text, chunk_id text, chunk_digest text, source_version_id text, revision_id text, chunk_set_id text
                     ) ON m.tenant_id=? AND m.generation_id=? AND m.chunk_id=r.chunk_id
                         AND m.chunk_digest=r.chunk_digest AND m.source_version_id=r.source_version_id
                         AND m.revision_id=r.revision_id AND m.chunk_set_id=r.chunk_set_id",
                    [$memberJson, $tenantId, $generationId],
                )->fetchColumn();
                if ($matched !== count($memberRows)) {
                    self::conflict();
                }
            }

            $vectorJson = json_encode($vectorRows, JSON_THROW_ON_ERROR);
            if ($format === VectorStorageFormat::Halfvec) {
                $inserted = $this->db->execute(
                    "INSERT INTO $vectorsTable (tenant_id,generation_id,chunk_id,space_digest,vector_digest,embedding)
                     SELECT ?,?,r.chunk_id,?,r.vector_digest,CAST(r.literal AS public.halfvec)
                     FROM jsonb_to_recordset(?::jsonb) AS r(chunk_id text, vector_digest text, literal text)
                     ON CONFLICT (tenant_id,generation_id,chunk_id) DO NOTHING
                     RETURNING chunk_id",
                    [$tenantId, $generationId, $spaceDigest, $vectorJson],
                )->fetchAll(\PDO::FETCH_COLUMN);
                if (count($inserted) < count($vectorRows)) {
                    $matched = (int) $this->db->execute(
                        "SELECT count(*) FROM $vectorsTable v
                         JOIN jsonb_to_recordset(?::jsonb) AS r(chunk_id text, vector_digest text, literal text)
                           ON v.tenant_id=? AND v.generation_id=? AND v.chunk_id=r.chunk_id
                              AND v.space_digest=? AND v.vector_digest=r.vector_digest
                              AND v.embedding OPERATOR(public.=) CAST(r.literal AS public.halfvec)",
                        [$vectorJson, $tenantId, $generationId, $spaceDigest],
                    )->fetchColumn();
                    if ($matched !== count($vectorRows)) {
                        self::conflict();
                    }
                }
            } elseif ($format === VectorStorageFormat::BinaryQuantized) {
                $inserted = $this->db->execute(
                    "INSERT INTO $vectorsTable (tenant_id,generation_id,chunk_id,space_digest,vector_digest,quantized,rescore_halfvec)
                     SELECT ?,?,r.chunk_id,?,r.vector_digest,CAST(r.bits AS bit varying),CAST(r.literal AS public.halfvec)
                     FROM jsonb_to_recordset(?::jsonb) AS r(chunk_id text, vector_digest text, bits text, literal text)
                     ON CONFLICT (tenant_id,generation_id,chunk_id) DO NOTHING
                     RETURNING chunk_id",
                    [$tenantId, $generationId, $spaceDigest, $vectorJson],
                )->fetchAll(\PDO::FETCH_COLUMN);
                if (count($inserted) < count($vectorRows)) {
                    $matched = (int) $this->db->execute(
                        "SELECT count(*) FROM $vectorsTable v
                         JOIN jsonb_to_recordset(?::jsonb) AS r(chunk_id text, vector_digest text, bits text, literal text)
                           ON v.tenant_id=? AND v.generation_id=? AND v.chunk_id=r.chunk_id
                              AND v.space_digest=? AND v.vector_digest=r.vector_digest
                              AND v.quantized = CAST(r.bits AS bit varying)
                              AND v.rescore_halfvec OPERATOR(public.=) CAST(r.literal AS public.halfvec)",
                        [$vectorJson, $tenantId, $generationId, $spaceDigest],
                    )->fetchColumn();
                    if ($matched !== count($vectorRows)) {
                        self::conflict();
                    }
                }
            } else {
                $inserted = $this->db->execute(
                    "INSERT INTO $vectorsTable (tenant_id,generation_id,chunk_id,space_digest,vector_digest,embedding)
                     SELECT ?,?,r.chunk_id,?,r.vector_digest,CAST(r.literal AS public.vector)
                     FROM jsonb_to_recordset(?::jsonb) AS r(chunk_id text, vector_digest text, literal text)
                     ON CONFLICT (tenant_id,generation_id,chunk_id) DO NOTHING
                     RETURNING chunk_id",
                    [$tenantId, $generationId, $spaceDigest, $vectorJson],
                )->fetchAll(\PDO::FETCH_COLUMN);
                if (count($inserted) < count($vectorRows)) {
                    $matched = (int) $this->db->execute(
                        "SELECT count(*) FROM $vectorsTable v
                         JOIN jsonb_to_recordset(?::jsonb) AS r(chunk_id text, vector_digest text, literal text)
                           ON v.tenant_id=? AND v.generation_id=? AND v.chunk_id=r.chunk_id
                              AND v.space_digest=? AND v.vector_digest=r.vector_digest
                              AND v.embedding OPERATOR(public.=) CAST(r.literal AS public.vector)",
                        [$vectorJson, $tenantId, $generationId, $spaceDigest],
                    )->fetchColumn();
                    if ($matched !== count($vectorRows)) {
                        self::conflict();
                    }
                }
            }
        }
    }

    private static function conflict(): never
    {
        throw new D\DomainFailure(D\Outcome::Incompatible, 'immutable_conflict');
    }

    private static function denied(): never
    {
        throw new D\DomainFailure(D\Outcome::Denied, 'scope_mismatch');
    }
}
