<?php

declare(strict_types=1);

namespace KnowKit\Tests\Lifecycle\Dependencies;

use KnowKit\Adapter\Postgres\Dependencies\NodeMetadata;
use KnowKit\Adapter\Postgres\Reading\PdoCitations;
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\{HashDomain, JsonObject, StrictJson};
use KnowKit\Tests\Contract\Ports\PortFixture;
use KnowKit\Tests\Ingest\Validation\{StorageFixture, ValidationFixture};
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixture.php';
require_once dirname(__DIR__, 2) . '/ingest/validation/bootstrap.php';
require_once dirname(__DIR__, 2) . '/ingest/validation/StorageFixture.php';

/** Counts every executed PDO statement to catch N+1 SQL regressions. */
final class CountingStatement extends \PDOStatement
{
    public static int $executions = 0;

    protected function __construct()
    {
    }

    /** @param array<int|string, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        self::$executions++;

        return parent::execute($params);
    }
}

#[Group('lifecycle:dependencies')]
final class QueryCountRegressionTest extends TestCase
{
    public function testCheckAncestorsRecordUsageAndCitationsUseConstantQueryCounts(): void
    {
        Fixture::run(function (Fixture $f): void {
            $pdo = $f->catalog->db->pdo;
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CountingStatement::class, []]);
            $f->catalog->db->clearStatementCache();

            $f->chunks();
            $db = $f->catalog->db;
            $t = Fixture::id(1);
            $extraChunkIds = [];
            for ($i = 0; $i < 12; $i++) {
                $cid = 500 + $i;
                $resId = 600 + $i;
                $f->catalog->resource($resId, 2, 1, 'owned', hash('sha256', 'chunk-res-' . $i));
                $spans = '[{"kind":"segment","segmentId":"segment-1","blockId":"block-1","byteStart":0,"byteEnd":4,"textDigest":"' . str_repeat('d', 64) . '"}]';
                $db->execute(
                    "INSERT INTO chunks VALUES (?,?,?,?,?,?,'{}',15,'[]',?)",
                    [$t, Fixture::id($cid), Fixture::id(10), hash('sha256', 'chunk-content-' . $i), Fixture::id(5), $spans, Fixture::id($resId)]
                );
                $extraChunkIds[] = $cid;
            }
            $f->atomic(function () use ($f, $extraChunkIds): void {
                $parent = $f->ref('document_revision', 4);
                foreach ($extraChunkIds as $cid) {
                    $f->register('chunk', $cid, [$parent]);
                }
            });

            // 1) checkAncestors() must execute the same O(1) SQL count for 1 chunk vs 13 chunks.
            $oneRef = new D\NodeRefs($f->tenant, [$f->ref('chunk', 11)]);
            $manyRefs = new D\NodeRefs($f->tenant, [
                $f->ref('chunk', 11),
                ...array_map(fn (int $cid): D\ResourceRef => $f->ref('chunk', $cid), $extraChunkIds),
            ]);

            $f->atomic(function () use ($f, $oneRef, $manyRefs): void {
                // Warm prepared statements
                $f->graph->checkAncestors($oneRef);

                CountingStatement::$executions = 0;
                $small = $f->graph->checkAncestors($oneRef);
                $smallQueries = CountingStatement::$executions;

                CountingStatement::$executions = 0;
                $large = $f->graph->checkAncestors($manyRefs);
                $largeQueries = CountingStatement::$executions;

                self::assertSame(D\Decision::Allow, $small->decision);
                self::assertSame(D\Decision::Allow, $large->decision);
                self::assertSame($smallQueries, $largeQueries);
                self::assertLessThanOrEqual(8, $largeQueries);
            });

            // 2) recordUsage() must execute the same O(1) SQL count for 1 fragment vs 12 fragments.
            $smallUsage = $this->multiChunkUsage($f, 701, [$extraChunkIds[0]]);
            $largeUsage = $this->multiChunkUsage($f, 702, $extraChunkIds);

            $smallUsageQueries = $f->atomic(function () use ($f, $smallUsage): int {
                CountingStatement::$executions = 0;
                $f->graph->recordUsage($smallUsage);

                return CountingStatement::$executions;
            });
            $largeUsageQueries = $f->atomic(function () use ($f, $largeUsage): int {
                CountingStatement::$executions = 0;
                $f->graph->recordUsage($largeUsage);

                return CountingStatement::$executions;
            });
            self::assertSame($smallUsageQueries, $largeUsageQueries);
            self::assertLessThanOrEqual(14, $largeUsageQueries);
            self::assertSame(13, $f->catalog->count('usage_refs'));

            // 3) PdoCitations::save() must execute 1 batched INSERT regardless of citation count.
            $citations = new PdoCitations($db);
            $onePrepared = $this->preparedDisclosureFor($f, $smallUsage, [$extraChunkIds[0]]);
            $manyPrepared = $this->preparedDisclosureFor($f, $largeUsage, $extraChunkIds);

            $smallCiteQueries = $f->atomic(function () use ($citations, $onePrepared): int {
                CountingStatement::$executions = 0;
                $citations->save($onePrepared);

                return CountingStatement::$executions;
            });
            $largeCiteQueries = $f->atomic(function () use ($citations, $manyPrepared): int {
                CountingStatement::$executions = 0;
                $citations->save($manyPrepared);

                return CountingStatement::$executions;
            });
            self::assertSame(1, $smallCiteQueries);
            self::assertSame(1, $largeCiteQueries);
            self::assertSame(13, $f->catalog->count('citations'));
        });
    }

    public function testDocumentStoreSaveBatchesPagesBlocksSegmentsInConstantDepthQueries(): void
    {
        StorageFixture::run(function (StorageFixture $smallFixture, D\IrDocument $smallIr): void {
            $pdo = $smallFixture->catalog->db->pdo;
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CountingStatement::class, []]);
            $smallFixture->catalog->db->clearStatementCache();

            $smallStorage = $smallFixture->storage($smallIr);
            CountingStatement::$executions = 0;
            $smallFixture->write($smallIr, $smallStorage);
            $smallQueries = CountingStatement::$executions;

            // Build a much larger 2-level IR (12 segments, 12 top-level heading blocks, 24 child paragraph blocks)
            $segments = [];
            $blocks = [];
            for ($i = 1; $i <= 12; $i++) {
                $segId = 'seg-' . $i;
                $text = 'Section ' . $i . ' body paragraph text alpha beta.';
                $segments[] = [
                    'segmentId' => $segId,
                    'text' => $text,
                    'textDigest' => hash('sha256', $text),
                    'status' => 'ok',
                ];
                $headingId = 'blk-h-' . $i;
                $blocks[] = [
                    'blockId' => $headingId,
                    'parentId' => null,
                    'kind' => 'heading',
                    'origin' => 'source',
                    'provenance' => ['kind' => 'verbatim', 'supportingRefs' => []],
                    'order' => ($i - 1) * 3,
                    'spans' => [[
                        'kind' => 'segment',
                        'segmentId' => $segId,
                        'blockId' => $headingId,
                        'byteStart' => 0,
                        'byteEnd' => strlen('Section ' . $i),
                    ]],
                ];
                for ($c = 1; $c <= 2; $c++) {
                    $pId = 'blk-p-' . $i . '-' . $c;
                    $blocks[] = [
                        'blockId' => $pId,
                        'parentId' => $headingId,
                        'kind' => 'text',
                        'origin' => 'source',
                        'provenance' => ['kind' => 'verbatim', 'supportingRefs' => []],
                        'order' => ($i - 1) * 3 + $c,
                        'spans' => [[
                            'kind' => 'segment',
                            'segmentId' => $segId,
                            'blockId' => $pId,
                            'byteStart' => 0,
                            'byteEnd' => strlen($text),
                        ]],
                    ];
                }
            }
            $base = json_decode($smallIr->canonical(), true, 512, JSON_THROW_ON_ERROR);
            $base['pages'] = [];
            $base['assets'] = [];
            $base['segments'] = $segments;
            $base['blocks'] = $blocks;
            $base['coverage']['counts'] = [
                'expected' => 12,
                'processed' => 12,
                'empty' => 0,
                'failed' => 0,
                'skipped' => 0,
            ];
            $largeIr = new D\IrDocument(StrictJson::decode(json_encode($base, JSON_THROW_ON_ERROR)), PortFixture::validator());
            $largeRevision = new D\DocumentRevisionRef(
                $smallFixture->input->source->ref,
                new D\DocumentRevisionId(ValidationFixture::id(901)),
                new D\IrDigest(hash('sha256', $largeIr->canonical())),
                $smallFixture->input->revision->parserSignature,
            );
            $largeStorage = $smallFixture->storage($largeIr);

            CountingStatement::$executions = 0;
            $smallFixture->write($largeIr, $largeStorage, null, $largeRevision);
            $largeQueries = CountingStatement::$executions;

            // Without batching, 12 segments + 36 blocks would execute ~65+ queries; with depth-level batching it stays <= 24.
            self::assertLessThanOrEqual(24, $largeQueries);
            self::assertLessThanOrEqual($smallQueries + 2, $largeQueries);
        });
    }

    /** @param list<int> $chunkIds */
    private function multiChunkUsage(Fixture $f, int $usageId, array $chunkIds): D\Usage
    {
        $refs = array_map(fn (int $cid): D\ResourceRef => $f->ref('chunk', $cid), $chunkIds);
        $meta = $f->atomic(fn (): array => (new NodeMetadata($f->catalog->db, $f->catalog->tx))->resolveMany($f->tenant, $refs));
        $fragments = [];
        foreach ($refs as $idx => $ref) {
            $chunkWire = $meta[NodeMetadata::key($ref)]['identity'];
            $fragments[] = new JsonObject([
                'chunkRef' => $chunkWire,
                'fragmentDigest' => $chunkWire->get('chunkDigest'),
            ]);
        }
        $wire = new JsonObject([
            'usageId' => Fixture::id($usageId),
            'tenantId' => Fixture::id(1),
            'disclosureAttemptId' => Fixture::id(2000 + $usageId),
            'selectionId' => Fixture::id(15),
            'actorId' => Fixture::id(101),
            'purpose' => 'catalog.test',
            'hostScopeHash' => str_repeat('a', 64),
            'runRef' => 'perf-run',
            'fragmentRefs' => $fragments,
            'checkedAt' => '2026-11-06T12:00:00Z',
            'policyBindingDigest' => str_repeat('b', 64),
            'status' => 'prepared_disclosure',
        ]);
        $f->catalog->db->execute(
            "INSERT INTO evidence_usages VALUES (?,?,?,?,?,'catalog.test',?,?,?,?,'2026-11-06T12:00:00Z',NULL,?,NULL)",
            [
                Fixture::id(1), Fixture::id($usageId), Fixture::id(2000 + $usageId), Fixture::id(100),
                Fixture::id(101), 'perf-run', Fixture::id(15), str_repeat('a', 64), str_repeat('b', 64), str_repeat('c', 64),
            ]
        );

        return new D\Usage($wire, PortFixture::validator());
    }

    /** @param list<int> $chunkIds */
    private function preparedDisclosureFor(Fixture $f, D\Usage $usage, array $chunkIds): D\PreparedDisclosure
    {
        $refs = array_map(fn (int $cid): D\ResourceRef => $f->ref('chunk', $cid), $chunkIds);
        $meta = $f->atomic(fn (): array => (new NodeMetadata($f->catalog->db, $f->catalog->tx))->resolveMany($f->tenant, $refs));
        $usageRefs = $usage->toWire()->get('fragmentRefs');
        $usageIdNum = $usage->id()->value === Fixture::id(701) ? 701 : 702;
        $fragments = [];
        $totalBytes = 0;
        foreach ($refs as $idx => $ref) {
            $chunkWire = $meta[NodeMetadata::key($ref)]['identity'];
            $text = 'chunk-content-' . ($chunkIds[$idx] - 500);
            $digest = hash('sha256', $text);
            $totalBytes += strlen($text);
            $citation = new JsonObject([
                'citationId' => Fixture::id(3000 + ($usageIdNum === 701 ? 0 : 100) + $idx),
                'tenantId' => $chunkWire->get('tenantId'),
                'sourceId' => $chunkWire->get('sourceId'),
                'sourceVersionId' => $chunkWire->get('sourceVersionId'),
                'documentRevisionId' => $chunkWire->get('documentRevisionId'),
                'documentId' => Fixture::id(5),
                'spans' => [D\TextLocator::segment(new D\LocalId('segment-1'), new D\LocalId('block-1'), 0, 4)->toWire()->with('textDigest', str_repeat('d', 64))],
                'sourceDigest' => $chunkWire->get('sourceDigest'),
                'irDigest' => $chunkWire->get('irDigest'),
                'contentDigest' => $digest,
                'origin' => 'source',
            ]);
            $fragments[] = new JsonObject([
                'citation' => $citation,
                'text' => $text,
                'joiner' => null,
                'fragmentDigest' => $usageRefs[$idx]->get('fragmentDigest'),
                'provenanceKind' => 'verbatim',
            ]);
        }
        $usageWire = $usage->toWire();
        $evidenceBase = new JsonObject([
            'tenantId' => $usageWire->get('tenantId'),
            'selectionId' => $usageWire->get('selectionId'),
            'disclosureAttemptId' => $usageWire->get('disclosureAttemptId'),
            'usageId' => $usage->id()->value,
            'hostScopeHash' => $usageWire->get('hostScopeHash'),
            'scopeBindingDigest' => str_repeat('c', 64),
            'snapshotRef' => new JsonObject([
                'tenantId' => Fixture::id(1),
                'kbId' => Fixture::id(100),
                'snapshotId' => Fixture::id(110),
                'manifestDigest' => str_repeat('a', 64),
            ]),
            'fragments' => $fragments,
            'totalBytes' => $totalBytes,
        ]);
        $evidence = D\EvidenceSet::prepared(
            $evidenceBase->with('evidenceSetDigest', HashDomain::EvidenceSet->digest($evidenceBase)),
            PortFixture::validator(),
            $usage,
        );
        $payload = $usageWire->without('usageId')->without('tenantId')->without('status')->with('usageId', $usage->id()->value);
        $event = new D\DomainEvent(new JsonObject([
            'eventId' => $usage->id()->value,
            'schemaVersion' => 'event-1.0',
            'tenantId' => $usageWire->get('tenantId'),
            'aggregateType' => 'usage',
            'aggregateId' => $usage->id()->value,
            'aggregateVersion' => '1',
            'type' => 'usage.prepared_disclosure',
            'occurredAt' => $usage->checkedAt()->value,
            'causationId' => null,
            'correlationId' => $usageWire->get('disclosureAttemptId'),
            'payload' => $payload,
            'payloadDigest' => HashDomain::DomainEventPayload->digest($payload),
        ]), PortFixture::validator());

        return new D\PreparedDisclosure($evidence, $usage, $event);
    }
}
