<?php

declare(strict_types=1);

namespace KnowKit\Tests\Semantic\Vector;

require_once __DIR__ . '/bootstrap.php';

use KnowKit\Domain as D;
use KnowKit\PgVector\Domain\DocumentVectors;
use KnowKit\PgVector\Domain\QueryVector;
use KnowKit\PgVector\Domain\SearchPolicy;
use KnowKit\PgVector\Domain\VectorPayload;
use KnowKit\PgVector\Vector\PdoVectorSearch;
use KnowKit\PgVector\Vector\PdoVectorWriter;
use KnowKit\PgVector\Vector\PgVectorSchema;
use KnowKit\PgVector\Vector\SearchSql;
use KnowKit\Tests\Contract\Ports\PortFixture;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('semantic:vector')]
final class PersistentHnswAndExtensionSchemaTest extends TestCase
{
    public function testCustomExtSchemaSupportsHalfvecAndBinary1024PersistentHnswWithRelaxedOrder(): void
    {
        self::assertSame('ext', PgVectorSchema::normalize('ext'));
        $migrationSql = PgVectorSchema::migrationSql('ext');
        self::assertStringContainsString('embedding ext.halfvec NOT NULL', $migrationSql);
        self::assertStringContainsString('vector_documents_halfvec_hnsw_1024_idx', $migrationSql);
        self::assertStringContainsString('vector_documents_binary_hnsw_1024_idx', $migrationSql);
        self::assertStringNotContainsString('{{extension_schema}}', $migrationSql);

        try {
            PgVectorSchema::normalize('ext; DROP TABLE users');
            self::fail('Expected InvalidArgumentException on unsafe extension_schema');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $baseDsn = getenv('TEST_VECTOR_PG_DSN') ?: 'pgsql:host=127.0.0.1;port=55433;dbname=knowkit_test';
        $extDsn = preg_replace('/dbname=[a-zA-Z0-9_]+/', 'dbname=knowkit_ext_test', $baseDsn);
        $admin = new \PDO($baseDsn, getenv('TEST_PG_USER') ?: 'knowkit_test', getenv('TEST_PG_PASSWORD') ?: null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        $exists = $admin->query("SELECT 1 FROM pg_database WHERE datname = 'knowkit_ext_test'")->fetchColumn();
        if ($exists === false) {
            $admin->exec('CREATE DATABASE knowkit_ext_test');
        }
        $prevVectorDsn = getenv('TEST_VECTOR_PG_DSN');
        putenv('TEST_VECTOR_PG_DSN=' . $extDsn);
        try {
        foreach (['halfvec', 'binary_quantized'] as $format) {
            Fixture::run(function (Fixture $f) use ($format): void {
                $db = $f->lexical->catalog->db;
                $space = new D\SpaceRef(
                    'openai',
                    'text-embedding-3-large',
                    'r1',
                    1024,
                    'l2',
                    'v1',
                    'doc',
                    'query',
                    $format,
                    1024,
                );
                $profile = SearchSql::profileForFormat($format);
                $baseManifest = $f->candidates['1:501']->manifest;
                $genId = new D\GenerationId(Fixture::id(504));
                $manifest = new D\IndexManifest(
                    $baseManifest->toWire()
                        ->with('generationId', $genId->value)
                        ->with('profile', $baseManifest->toWire()->get('profile')->with('id', $profile))
                        ->with('embeddingSpaceDigest', $space->digest()->value),
                    PortFixture::validator(),
                );
                $view = $f->backend($space)->view($manifest);
                $db->execute(
                    "INSERT INTO index_generations (tenant_id,id,kb_id,profile_id,state,manifest_json,manifest_digest,embedding_space_digest)
                     VALUES (?,?,?,?,'building',?,?,?)",
                    [Fixture::id(1), $genId->value, Fixture::id(100), $profile, $manifest->canonical(), $view->candidate->digest->value, $space->digest()->value],
                );

                $vectors = [];
                $refs = [];
                $valuesMap = [
                    'allowed' => self::vector1024(1.0, 0.0, 0.0),
                    'tie' => self::vector1024(0.0, 1.0, 0.0),
                    'denied' => self::vector1024(1.0, 0.0, 0.0),
                ];
                foreach (['allowed', 'tie', 'denied'] as $name) {
                    foreach ($f->lexical->sets[$name]->chunkSet->chunks as $chunk) {
                        $vectors[$chunk->ref->chunkId->value] = new D\Vector($valuesMap[$name], $space);
                        $refs[$chunk->ref->chunkId->value] = $chunk->ref;
                    }
                }

                $writer = new PdoVectorWriter(
                    $db,
                    $f->lexical->catalog->tx,
                    $f->backend($space),
                    new DocumentVectors($space, $space->documentRole, $vectors, $refs),
                    $f->lexical->catalog->ids,
                    'ext',
                );
                $tx = $f->lexical->catalog->tx;
                $tx->run(function () use ($tx, $writer, $view, $f, $space): void {
                    $tx->lockTenant($view->tenant, D\LockMode::Update);
                    foreach (['allowed', 'tie', 'denied'] as $name) {
                        $writer->index($view, $f->lexical->sets[$name]->chunkSet, $space);
                    }
                });

                // Seed 30 extra 1024-dim vectors in the denied source and ANALYZE so planner uses persistent HNSW iterative scan.
                $deniedChunk = $f->lexical->sets['denied']->chunkSet->chunks[0]->ref;
                $deniedRev = $f->lexical->sets['denied']->chunkSet->revisionRef;
                $deniedRow = $db->row(
                    'SELECT content_digest, document_id, spans_json, provenance_json, byte_length, structure_path, canonical_payload_ref FROM chunks WHERE tenant_id = ? AND id = ?',
                    [Fixture::id(1), $deniedChunk->chunkId->value],
                );
                $extraVec = new VectorPayload(new D\Vector(self::vector1024(1.0, 0.0, 0.0), $space));
                $tx->run(function () use ($tx, $db, $f, $genId, $space, $format, $deniedChunk, $deniedRev, $deniedRow, $extraVec): void {
                    $tx->lockTenant($f->lexical->catalog->scope(1)->tenantId, D\LockMode::Update);
                    for ($n = 0; $n < 30; ++$n) {
                        $cid = $f->lexical->catalog->ids->next()->value;
                        $db->execute(
                            'INSERT INTO chunks (tenant_id,id,chunk_set_id,content_digest,document_id,spans_json,provenance_json,byte_length,structure_path,canonical_payload_ref)
                             VALUES (?,?,?,?,?,CAST(? AS jsonb),CAST(? AS jsonb),?,CAST(? AS jsonb),?)',
                            [Fixture::id(1), $cid, $deniedChunk->chunkSetId->value, $deniedRow['content_digest'],
                                $deniedRow['document_id'], $deniedRow['spans_json'], $deniedRow['provenance_json'],
                                $deniedRow['byte_length'], $deniedRow['structure_path'], $deniedRow['canonical_payload_ref']],
                        );
                        $db->execute(
                            'INSERT INTO index_memberships (id,tenant_id,generation_id,chunk_id,chunk_digest,source_version_id,revision_id,chunk_set_id)
                             VALUES (?,?,?,?,?,?,?,?)',
                            [$f->lexical->catalog->ids->next()->value, Fixture::id(1), $genId->value, $cid, $deniedRow['content_digest'],
                                $deniedRev->sourceRef->sourceVersionId->value, $deniedRev->documentRevisionId->value, $deniedChunk->chunkSetId->value],
                        );
                        if ($format === 'halfvec') {
                            $db->execute(
                                'INSERT INTO vector_documents_halfvec (tenant_id,generation_id,chunk_id,space_digest,vector_digest,embedding)
                                 VALUES (?,?,?,?,?,CAST(? AS ext.halfvec))',
                                [Fixture::id(1), $genId->value, $cid, $space->digest()->value, $extraVec->digest, $extraVec->literal],
                            );
                        } else {
                            $bits = str_repeat('1', 1) . str_repeat('0', 1023);
                            $db->execute(
                                'INSERT INTO vector_documents_binary (tenant_id,generation_id,chunk_id,space_digest,vector_digest,quantized,rescore_halfvec)
                                 VALUES (?,?,?,?,?,CAST(? AS bit varying),CAST(? AS ext.halfvec))',
                                [Fixture::id(1), $genId->value, $cid, $space->digest()->value, $extraVec->digest, $bits, $extraVec->literal],
                            );
                        }
                    }
                });
                $role = $db->execute('SELECT current_user')->fetchColumn();
                $db->pdo->exec('RESET ROLE');
                try {
                    $db->pdo->exec('ANALYZE ' . $db->table($format === 'halfvec' ? 'vector_documents_halfvec' : 'vector_documents_binary'));
                } finally {
                    $db->pdo->exec('SET ROLE ' . $role);
                }

                $db->execute("UPDATE index_generations SET state='sealed' WHERE tenant_id=? AND id=?", [Fixture::id(1), $genId->value]);
                $db->execute(
                    'INSERT INTO publication_snapshots (tenant_id,id,kb_id,manifest_digest,created_at) VALUES (?,?,?,?,clock_timestamp())',
                    [Fixture::id(1), Fixture::id(512), Fixture::id(100), str_repeat('b', 64)],
                );
                $db->execute('INSERT INTO snapshot_generations VALUES (?,?,?,?,?)', [Fixture::id(1), Fixture::id(512), Fixture::id(100), $genId->value, $profile]);
                foreach (['allowed', 'tie', 'denied'] as $name) {
                    $r = $f->lexical->sets[$name]->chunkSet->revisionRef;
                    $db->execute(
                        'INSERT INTO snapshot_memberships VALUES (?,?,?,?,?,?,?,?,?,?)',
                        [Fixture::id(1), $f->lexical->catalog->ids->next()->value, Fixture::id(512), Fixture::id(100),
                            $r->sourceRef->sourceId->value, $r->sourceRef->sourceVersionId->value, $r->documentRevisionId->value,
                            $f->lexical->sets[$name]->chunkSet->chunkSetId->value, $genId->value, $profile],
                    );
                }
                $db->execute('UPDATE publication_snapshots SET sealed=true WHERE tenant_id=? AND id=?', [Fixture::id(1), Fixture::id(512)]);

                $policy = new SearchPolicy('persistent-hnsw', 40, 'exact', 'sql-prefilter', 'relaxed_order', 5000, 4);
                $search = new PdoVectorSearch($db, $policy, 'ext');
                $scope = $f->scope(['allowed', 'tie'], 1, 504, 512, $space);
                $queryVec = new VectorPayload(new D\Vector(self::vector1024(1.0, 0.0, 0.0), $space));

                $res = $tx->run(function () use ($db, $search, $scope, $view, $queryVec, $format): mixed {
                    $r = $search->search($scope, new D\Query('q'), 1, $view, $queryVec, $format);
                    self::assertSame('relaxed_order', $db->execute('SHOW hnsw.iterative_scan')->fetchColumn());
                    self::assertSame(
                        0,
                        (int) $db->execute("SELECT count(*) FROM pg_tables WHERE schemaname LIKE 'pg_temp_%' AND tablename LIKE 'kk_authorized_%'")->fetchColumn(),
                    );
                    return $r;
                });

                self::assertSame('persistent-hnsw', $res->effectiveMode);
                self::assertFalse($res->fallbackUsed);
                self::assertSame(2, $res->permittedCount);
                self::assertSame(['allowed'], $f->names($res->candidates));

                $planSql = SearchSql::persistentAnn($db, $format, 1024, 'ext');
                $values = SearchSql::values($scope, new D\Query('q'), $view);
                $planParams = $format === 'binary_quantized'
                    ? [...$values, str_repeat('1', 1) . str_repeat('0', 1023), 1, 4, $queryVec->literal, 1]
                    : [...$values, $queryVec->literal, $queryVec->literal, 1];
                $planJson = $tx->run(static function () use ($db, $planSql, $planParams): string {
                    $db->execute('SET LOCAL enable_seqscan = off');
                    return (string) $db->execute('EXPLAIN (FORMAT JSON) ' . $planSql, $planParams)->fetchColumn();
                });
                $expectedIdx = $format === 'halfvec'
                    ? 'vector_documents_halfvec_hnsw_1024_idx'
                    : 'vector_documents_binary_hnsw_1024_idx';
                self::assertStringContainsString($expectedIdx, $planJson);
                self::assertStringNotContainsString('kk_authorized_', $planJson);
                $extNamespace = $f->lexical->catalog->db->execute(
                    "SELECT n.nspname FROM pg_extension e JOIN pg_namespace n ON n.oid = e.extnamespace WHERE e.extname = 'vector'",
                )->fetchColumn();
                self::assertSame('ext', $extNamespace);
                $publicHalfvecCount = (int) $f->lexical->catalog->db->execute(
                    "SELECT count(*) FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE t.typname = 'halfvec' AND n.nspname = 'public'",
                )->fetchColumn();
                self::assertSame(0, $publicHalfvecCount);
            }, true, 'ext');
        }
        } finally {
            putenv($prevVectorDsn === false ? 'TEST_VECTOR_PG_DSN' : 'TEST_VECTOR_PG_DSN=' . $prevVectorDsn);
        }
    }

    /** @return list<float> */
    private static function vector1024(float $a, float $b, float $c): array
    {
        $v = array_fill(0, 1024, 0.0);
        $v[0] = $a;
        $v[1] = $b;
        $v[2] = $c;
        return $v;
    }
}
