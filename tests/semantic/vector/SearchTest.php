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
use KnowKit\Tests\Retrieval\Lexical\LexicalFixture;
use KnowKit\Tests\Storage\Catalog\CatalogFixture;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('semantic:vector')]
final class SearchTest extends TestCase
{
    public function testDeniedNearestNeighborsTenantAndSnapshotAreExcludedBeforeTopK(): void
    {
        Fixture::run(function (Fixture $f): void {
            $index = $f->index();
            $query = new D\Query('synthetic question');
            self::assertSame(Fixture::corpus()['expected']['restrictedTop1'], $f->names($index->search($f->scope(), $query, 1, Fixture::space())));
            self::assertSame(Fixture::corpus()['expected']['restrictedTop2'], $f->names($index->search($f->scope(), $query, 2, Fixture::space())));
            self::assertSame(['denied'], $f->names($index->search($f->scope(['allowed', 'denied']), $query, 1, Fixture::space())));
            self::assertSame(['foreign'], $f->names($f->index(2)->search($f->scope(['foreign'], 2), $query, 1, Fixture::space())));
            // Tenant-qualified IDs intentionally collide; tenant A still resolves only A's chunk.
            self::assertSame(['allowed'], $f->names($index->search($f->scope(['foreign']), $query, 1, Fixture::space())));
            self::assertSame([], $f->names($index->search($f->scope(['other-snapshot']), $query, 1, Fixture::space())));
            self::assertSame([], $index->search($f->scope([]), $query, 1, Fixture::space())->candidates);
            self::assertSame(2, $index->searchWithDiagnostics($f->scope(), $query, 1, Fixture::space())->permittedCount);
            self::assertSame(0, $index->searchWithDiagnostics($f->scope([]), $query, 1, Fixture::space())->permittedCount);
            $tieVersion = $f->lexical->sets['tie']->chunkSet->revisionRef->sourceRef->sourceVersionId;
            self::assertSame(['tie'], $f->names($index->search($f->scope(), new D\Query('same', [$tieVersion]), 1, Fixture::space())));
            self::assertSame([], $index->search($f->scope(), new D\Query('same', null, []), 1, Fixture::space())->candidates);
            $this->assertPrefilterPlan($f, $query);
        });
    }

    private function assertPrefilterPlan(Fixture $f, D\Query $query): void
    {
        $db = $f->lexical->catalog->db;
        $view = $f->backend()->sealed($f->scope());
        $values = SearchSql::values($f->scope(), $query, $view);
        $plan = json_decode($db->execute('EXPLAIN (ANALYZE,VERBOSE,FORMAT JSON) ' . SearchSql::exact($db),
            [...$values, '[0,0,0]', 1])->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Limit', $plan[0]['Plan']['Node Type']);
        $walk = function (array $node) use (&$walk): ?array {
            if (($node['Subplan Name'] ?? '') === 'CTE permitted') {
                return $node;
            }
            foreach ($node['Plans'] ?? [] as $child) {
                $found = $walk($child);
                if ($found !== null) {
                    return $found;
                }
            }

            return null;
        };
        $permitted = $walk($plan[0]['Plan']);
        self::assertNotNull($permitted);
        $permittedRows = $permitted['Actual Rows'];
        self::assertTrue($permittedRows === 2 || $permittedRows === 2.0, 'Expected permitted Actual Rows === 2');
        self::assertStringNotContainsString('"Node Type":"Limit"', json_encode($permitted));
        self::assertStringNotContainsString('<->', json_encode($permitted));
        $raw = $db->execute('SELECT chunk_id FROM vector_documents WHERE tenant_id=? AND generation_id=?
            ORDER BY embedding OPERATOR(public.<->) CAST(? AS public.vector) LIMIT 1', [Fixture::id(1), Fixture::id(501), '[0,0,0]'])->fetchColumn();
        self::assertSame($f->lexical->sets['denied']->chunkSet->chunks[0]->ref->chunkId->value, $raw);
    }

    public function testUnsupportedPrefilterIsRejectedBeforeAnyProviderCall(): void
    {
        $calls = 0;
        foreach (['postfilter-only', 'none', 'unapproved-namespace'] as $capability) {
            LexicalFixture::failure(static function () use ($capability, &$calls): void {
                new SearchPolicy(filterCapability: $capability);
                ++$calls;
            }, 'prefilter_unsupported');
        }
        self::assertSame(0, $calls);
    }

    public function testEveryEqualDimensionSpaceMutationIsIncompatibleBeforeEmbedding(): void
    {
        Fixture::run(function (Fixture $f): void {
            foreach (Fixture::corpus()['mutations'] as $field => $case) {
                $space = Fixture::space([$field => $case['value']]);
                self::assertSame($case['digest'], $space->digest()->value);
                LexicalFixture::failure(fn () => $f->index()->search($f->scope(), new D\Query('private question'), 1, $space), 'space_mismatch');
            }
            self::assertSame(0, $f->queryCalls);
        });
    }

    public function testDocumentQueryRolesAndQueryBindingsAreEnforced(): void
    {
        Fixture::run(function (Fixture $f): void {
            $query = new D\Query('first question');
            $f->queryResponse = static fn ($scope, $q, $space): QueryVector => QueryVector::bind(
                new D\Vector([0, 0, 0], Fixture::space()), $space->documentRole, $scope, $q);
            LexicalFixture::failure(fn () => $f->index()->search($f->scope(), $query, 1, Fixture::space()), 'embedding_role_mismatch');
            $f->queryResponse = static fn ($scope, $q, $space): QueryVector => QueryVector::bind(
                new D\Vector([0, 0, 0], Fixture::space()), $space->queryRole, $scope, new D\Query('other question'));
            LexicalFixture::failure(fn () => $f->index()->search($f->scope(), $query, 1, Fixture::space()), 'scope_mismatch', D\Outcome::Denied);
            $f->queryResponse = static fn ($scope, $q, $space): QueryVector => QueryVector::bind(
                new D\Vector([0, 0, 0], Fixture::space()), $space->queryRole, $f->scope(generation: 502, snapshot: 511), $q);
            LexicalFixture::failure(fn () => $f->index()->search($f->scope(), $query, 1, Fixture::space()), 'scope_mismatch', D\Outcome::Denied);
            $f->queryResponse = static fn ($scope, $q, $space): QueryVector => QueryVector::bind(
                new D\Vector([0, 0, 0], Fixture::space(['revision' => 'r2'])), $space->queryRole, $scope, $q);
            LexicalFixture::failure(fn () => $f->index()->search($f->scope(), $query, 1, Fixture::space()), 'space_mismatch');
            foreach ([D\Outcome::Denied, D\Outcome::Unknown, D\Outcome::Unavailable, D\Outcome::Incompatible] as $outcome) {
                $f->queryResponse = static function () use ($outcome): never {
                    throw new D\DomainFailure($outcome, 'provider_typed_failure');
                };
                LexicalFixture::failure(fn () => $f->index()->search($f->scope(), $query, 1, Fixture::space()), 'provider_typed_failure', $outcome);
            }
        });
    }

    public function testAuthorizedHnswMeasuresRecallAndExposesExactFallback(): void
    {
        Fixture::run(function (Fixture $f): void {
            $db = $f->lexical->catalog->db;
            $tx = $f->lexical->catalog->tx;

            // Uncompressed/non-1024 spaces fall back deterministically to exact SQL prefiltering with zero temp tables.
            $nonPersistent = $f->index(policy: new SearchPolicy('authorized-hnsw', 40))
                ->searchWithDiagnostics($f->scope(), new D\Query('question'), 2, Fixture::space());
            self::assertNull($nonPersistent->annRecall);
            self::assertSame('exact', $nonPersistent->effectiveMode);
            self::assertTrue($nonPersistent->fallbackUsed);
            LexicalFixture::failure(
                fn () => $f->index(policy: new SearchPolicy('authorized-hnsw', fallback: 'reject'))
                    ->searchWithDiagnostics($f->scope(), new D\Query('question'), 2, Fixture::space()),
                'authorized_hnsw_unavailable',
                D\Outcome::Incompatible,
            );
            self::assertSame(
                0,
                (int) $db->execute("SELECT count(*) FROM pg_tables WHERE schemaname LIKE 'pg_temp_%' AND tablename LIKE 'kk_authorized_%'")->fetchColumn(),
            );

            $space = new D\SpaceRef(
                'openai',
                'text-embedding-3-large',
                'r1',
                1024,
                'l2',
                'v1',
                'doc',
                'query',
                'halfvec',
                1024,
            );
            $profile = SearchSql::profileForFormat('halfvec');
            $baseManifest = $f->candidates['1:501']->manifest;
            $genId = new D\GenerationId(Fixture::id(505));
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

            $vec = static function (float $a, float $b, float $c): array {
                $v = array_fill(0, 1024, 0.0);
                $v[0] = $a;
                $v[1] = $b;
                $v[2] = $c;
                return $v;
            };
            $valuesMap = [
                'allowed' => $vec(1.0, 0.0, 0.0),
                'tie' => $vec(0.0, 1.0, 0.0),
                'denied' => $vec(1.0, 0.0, 0.0),
            ];
            $vectors = [];
            $refs = [];
            foreach (['allowed', 'tie', 'denied'] as $name) {
                foreach ($f->lexical->sets[$name]->chunkSet->chunks as $chunk) {
                    $vectors[$chunk->ref->chunkId->value] = new D\Vector($valuesMap[$name], $space);
                    $refs[$chunk->ref->chunkId->value] = $chunk->ref;
                }
            }

            $writer = new PdoVectorWriter(
                $db,
                $tx,
                $f->backend($space),
                new DocumentVectors($space, $space->documentRole, $vectors, $refs),
                $f->lexical->catalog->ids,
            );
            $tx->run(function () use ($tx, $writer, $view, $f, $space): void {
                $tx->lockTenant($view->tenant, D\LockMode::Update);
                foreach (['allowed', 'tie', 'denied'] as $name) {
                    $writer->index($view, $f->lexical->sets[$name]->chunkSet, $space);
                }
            });

            // Seed 30 denied 1024-dim vectors closer to the query than 'tie' so non-iterative ef_search=1 misses 'tie'.
            $deniedChunk = $f->lexical->sets['denied']->chunkSet->chunks[0]->ref;
            $deniedRev = $f->lexical->sets['denied']->chunkSet->revisionRef;
            $deniedRow = $db->row(
                'SELECT content_digest, document_id, spans_json, provenance_json, byte_length, structure_path, canonical_payload_ref FROM chunks WHERE tenant_id = ? AND id = ?',
                [Fixture::id(1), $deniedChunk->chunkId->value],
            );
            $extraVec = new VectorPayload(new D\Vector($vec(1.0, 0.0, 0.0), $space));
            $tx->run(function () use ($tx, $db, $f, $genId, $space, $deniedChunk, $deniedRev, $deniedRow, $extraVec): void {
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
                    $extSchema = PgVectorSchema::normalize(
                        (string) ($db->execute("SELECT n.nspname FROM pg_extension e JOIN pg_namespace n ON n.oid = e.extnamespace WHERE e.extname = 'vector'")->fetchColumn() ?: 'public'),
                    );
                    $db->execute(
                        "INSERT INTO vector_documents_halfvec (tenant_id,generation_id,chunk_id,space_digest,vector_digest,embedding)
                         VALUES (?,?,?,?,?,CAST(? AS {$extSchema}.halfvec))",
                        [Fixture::id(1), $genId->value, $cid, $space->digest()->value, $extraVec->digest, $extraVec->literal],
                    );
                }
            });

            $role = $db->execute('SELECT current_user')->fetchColumn();
            $db->pdo->exec('RESET ROLE');
            try {
                $db->pdo->exec('ANALYZE ' . $db->table('vector_documents_halfvec'));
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

            $scope = $f->scope(['allowed', 'tie'], 1, 505, 512, $space);
            $query = new D\Query('question');
            $queryVec = new VectorPayload(new D\Vector($vec(1.0, 0.0, 0.0), $space));

            $goodSearch = new PdoVectorSearch($db, new SearchPolicy('authorized-hnsw', 40, 'exact', 'sql-prefilter', 'relaxed_order', 5000, 4));
            $good = $tx->run(fn () => $goodSearch->search($scope, $query, 2, $view, $queryVec, 'halfvec'));
            self::assertSame(1.0, $good->annRecall);
            self::assertSame(2, $good->permittedCount);
            self::assertFalse($good->fallbackUsed);
            self::assertSame('authorized-hnsw', $good->effectiveMode);

            $lowSearch = new PdoVectorSearch($db, new SearchPolicy('authorized-hnsw', 1, 'exact', 'sql-prefilter', 'off', 1, 4));
            $low = $tx->run(fn () => $lowSearch->search($scope, $query, 2, $view, $queryVec, 'halfvec'));
            self::assertLessThan(1.0, $low->annRecall);
            self::assertTrue($low->fallbackUsed);
            self::assertSame('exact', $low->effectiveMode);
            self::assertSame('exact', $low->fallbackPolicy);
            self::assertSame(['allowed', 'tie'], $f->names($low->candidates));

            $rejectSearch = new PdoVectorSearch($db, new SearchPolicy('authorized-hnsw', 1, 'reject', 'sql-prefilter', 'off', 1, 4));
            LexicalFixture::failure(
                fn () => $tx->run(fn () => $rejectSearch->search($scope, $query, 2, $view, $queryVec, 'halfvec')),
                'ann_recall_insufficient',
                D\Outcome::Unavailable,
            );
            self::assertSame(0, (int) $db->execute("SELECT count(*) FROM pg_tables
                WHERE schemaname LIKE 'pg_temp_%' AND tablename LIKE 'kk_authorized_%'")->fetchColumn());
            $path = Fixture::root() . '/.phpunit.cache/P5.2';
            if (!is_dir($path)) {
                mkdir($path, 0700, true);
            }
            file_put_contents($path . '/ann-recall.json', json_encode(['schemaVersion' => 'vector-recall:1',
                'backend' => $db->execute("SELECT extversion FROM pg_extension WHERE extname='vector'")->fetchColumn(),
                'permittedCount' => 2, 'deniedNearestCount' => 31, 'k' => 2, 'ef40Recall' => $good->annRecall,
                'ef1Recall' => $low->annRecall, 'fallbackPolicy' => $low->fallbackPolicy,
                'fallbackUsed' => $low->fallbackUsed, 'effectiveMode' => $low->effectiveMode], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        });
    }

    public function testMissingOrChangedPersistedVectorIsNeverAnEmptyResult(): void
    {
        Fixture::run(function (Fixture $f): void {
            $db = $f->lexical->catalog->db;
            $role = $db->execute('SELECT current_user')->fetchColumn();
            $db->pdo->exec('RESET ROLE');
            try {
                $db->pdo->exec('ALTER TABLE vector_documents DISABLE TRIGGER vector_document_guard');
                $db->execute('DELETE FROM vector_documents WHERE tenant_id=? AND generation_id=? AND chunk_id=?',
                    [Fixture::id(1), Fixture::id(501), $f->lexical->sets['allowed']->chunkSet->chunks[0]->ref->chunkId->value]);
            } finally {
                $db->pdo->exec('ALTER TABLE vector_documents ENABLE TRIGGER vector_document_guard');
                $db->pdo->exec('SET ROLE ' . $role);
            }
            LexicalFixture::failure(fn () => $f->index()->search($f->scope(), new D\Query('question'), 1, Fixture::space()),
                'vector_generation_unreadable', D\Outcome::Unavailable);
            self::assertSame(0, $f->queryCalls);
        });
    }

    public function testRogueDocumentIdAndAlteredIdentityAreRejected(): void
    {
        Fixture::run(function (Fixture $f): void {
            $unknown = Fixture::id(6999);
            $original = $f->lexical->sets['allowed']->chunkSet->chunks[0]->ref;
            $unknownRef = new D\ChunkRef($original->revisionRef, $original->chunkSetId, new D\ChunkId($unknown), $original->chunkDigest);
            $documents = new DocumentVectors(Fixture::space(), 'passage', [$unknown => new D\Vector([0, 0, 0], Fixture::space())], [$unknown => $unknownRef]);
            $tx = $f->lexical->catalog->tx;
            LexicalFixture::failure(function () use ($f, $tx, $documents): void {
                $tx->run(function () use ($f, $tx, $documents): void {
                    $tx->lockTenant($f->scope()->tenantId, D\LockMode::Update);
                    $f->index(documents: $documents)->index(new D\GenerationId(Fixture::id(501)),
                        $f->lexical->sets['allowed']->chunkSet, Fixture::space());
                });
            }, 'candidate_not_in_manifest');
            CatalogFixture::sqlReject($f->lexical->catalog->db->pdo,
                'INSERT INTO vector_documents SELECT tenant_id,generation_id,?,space_digest,vector_digest,embedding FROM vector_documents LIMIT 1', [$unknown]);
            $manifest = $f->backend()->inspect($f->candidates['1:501']->manifest);
            $chunk = $manifest->chunk($f->lexical->sets['allowed']->chunkSet->chunks[0]->ref->chunkId->value);
            $ref = $chunk->ref;
            $rogue = new D\ChunkRef($ref->revisionRef, $ref->chunkSetId, $ref->chunkId, new D\Sha256(str_repeat('f', 64)));
            LexicalFixture::failure(fn () => $manifest->candidate->assertCandidate($rogue), 'candidate_not_in_manifest');
            $foreign = $f->lexical->sets['foreign']->chunkSet->chunks[0]->ref;
            $wrongTenant = new DocumentVectors(Fixture::space(), 'passage',
                [$foreign->chunkId->value => new D\Vector([0, 0, 0], Fixture::space())], [$foreign->chunkId->value => $foreign]);
            LexicalFixture::failure(fn () => $wrongTenant->assertInventory($manifest), 'scope_mismatch', D\Outcome::Denied);
            $db = $f->lexical->catalog->db;
            $other = $f->lexical->sets['other-snapshot']->chunkSet->chunks[0]->ref;
            $db->execute('INSERT INTO index_memberships (tenant_id,id,generation_id,chunk_id,chunk_digest,source_version_id,revision_id,chunk_set_id)
                VALUES (?,?,?,?,?,?,?,?)', [Fixture::id(1), Fixture::id(99991), Fixture::id(501), $other->chunkId->value,
                    $other->chunkDigest->value, $other->revisionRef->sourceRef->sourceVersionId->value,
                    $other->revisionRef->documentRevisionId->value, $other->chunkSetId->value]);
            $db->execute('INSERT INTO vector_documents SELECT tenant_id,generation_id,?,space_digest,vector_digest,embedding
                FROM vector_documents WHERE tenant_id=? AND generation_id=? LIMIT 1', [$other->chunkId->value, Fixture::id(1), Fixture::id(501)]);
            LexicalFixture::failure(fn () => $f->backend()->reload($manifest->candidate->manifest),
                'vector_generation_unreadable', D\Outcome::Unavailable);
        }, false);
    }

    public function testPersistedVectorDigestMismatchIsRejectedBeforeEmbedding(): void
    {
        Fixture::run(function (Fixture $f): void {
            $db = $f->lexical->catalog->db;
            $role = $db->execute('SELECT current_user')->fetchColumn();
            $db->pdo->exec('RESET ROLE');
            try {
                $db->pdo->exec('ALTER TABLE vector_documents DISABLE TRIGGER vector_document_guard');
                $db->execute("UPDATE vector_documents SET embedding=CAST('[9,0,0]' AS public.vector)
                    WHERE tenant_id=? AND generation_id=? AND chunk_id=?", [Fixture::id(1), Fixture::id(501),
                    $f->lexical->sets['allowed']->chunkSet->chunks[0]->ref->chunkId->value]);
            } finally {
                $db->pdo->exec('ALTER TABLE vector_documents ENABLE TRIGGER vector_document_guard');
                $db->pdo->exec('SET ROLE ' . $role);
            }
            LexicalFixture::failure(fn () => $f->index()->search($f->scope(), new D\Query('question'), 1, Fixture::space()),
                'vector_digest_mismatch');
            self::assertSame(0, $f->queryCalls);
        });
    }

    public function testLifecycleChangeDuringEmbeddingClosesTheCorpus(): void
    {
        Fixture::run(function (Fixture $f): void {
            $f->queryResponse = static function ($scope, $query, $space) use ($f): QueryVector {
                $source = $f->lexical->sets['allowed']->chunkSet->revisionRef->sourceRef->sourceId;
                $f->lexical->catalog->db->execute("UPDATE sources SET lifecycle_state='revoked',lifecycle_epoch=lifecycle_epoch+1
                    WHERE tenant_id=? AND id=?", [$scope->tenantId->value, $source->value]);

                return QueryVector::bind(new D\Vector([0, 0, 0], Fixture::space()), $space->queryRole, $scope, $query);
            };
            $result = $f->index()->search($f->scope(['allowed']), new D\Query('question'), 1, Fixture::space());
            self::assertSame([], $result->candidates);
        });
    }
}
