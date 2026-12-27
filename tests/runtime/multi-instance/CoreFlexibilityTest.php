<?php

declare(strict_types=1);

namespace KnowKit\Tests\Runtime\MultiInstance;

use KnowKit\Adapter\LocalQuota\TenantQuota;
use KnowKit\Adapter\ProcessWorker\{ProcessWorkerSupervisor, SandboxRuntime, WorkerIngressBundleValidator};
use KnowKit\Adapter\Pruning\DeterministicSentencePruner;
use KnowKit\Application\Artifacts\DeterministicOutlineBuilder;
use KnowKit\Application\Retrieval\Disclosure\CanonicalBuffer;
use KnowKit\Application\Runtime\KnowledgeFacadeBuilder;
use KnowKit\Conformance\SchemaLoader;
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\{JsonObject, StrictJson};
use KnowKit\Domain\Origins\DocumentInput;
use KnowKit\Port\{Clock, ObservationSink, QuotaGate, QuotaLease, SpanSplitter};
use KnowKit\Registry\{AdapterRegistry, HostProfile, HostProfileBuilder};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/packages/core/conformance/autoload.php';

#[Group('runtime:multi-instance')]
final class CoreFlexibilityTest extends TestCase
{
    public function testTenantQuotaCustomClockAndLanesImplementsQuotaGate(): void
    {
        $now = new D\UtcInstant('2026-06-01T12:00:00Z');
        $clock = new class ($now) implements Clock {
            public function __construct(public D\UtcInstant $current) {}
            public function now(): D\UtcInstant { return $this->current; }
        };

        $root = sys_get_temp_dir() . '/knowkit-quota-flex-' . bin2hex(random_bytes(6));
        mkdir($root, 0700, true);
        try {
            $quota = new TenantQuota($root, $clock, ['search', 'ingest', 'worker', 'custom-lane']);
            self::assertInstanceOf(QuotaGate::class, $quota);

            $tenant = new D\TenantId('01J00000000000000000000001');
            $lease = $quota->acquire($tenant, 'custom-lane', 1, 1);
            self::assertInstanceOf(QuotaLease::class, $lease);

            // Concurrent limit hit.
            try {
                $quota->acquire($tenant, 'custom-lane', 1, 5);
                self::fail('Expected quota_exceeded on concurrent limit');
            } catch (D\DomainFailure $e) {
                self::assertSame('quota_exceeded', $e->errorCode);
            }

            $lease->release();

            // Per-minute limit hit before clock advances.
            try {
                $quota->acquire($tenant, 'custom-lane', 1, 1);
                self::fail('Expected quota_exceeded on per-minute limit');
            } catch (D\DomainFailure $e) {
                self::assertSame('quota_exceeded', $e->errorCode);
            }

            // Advance custom clock by 61 seconds -> quota window resets.
            $clock->current = $clock->current->plusSeconds(61);
            $lease2 = $quota->acquire($tenant, 'custom-lane', 1, 1);
            $lease2->release();
            $this->addToAssertionCount(1);

            // Disallowed lane rejected.
            $this->expectException(\InvalidArgumentException::class);
            $quota->acquire($tenant, 'unapproved', 1, 10);
        } finally {
            foreach (glob($root . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($root);
        }
    }

    public function testProcessWorkerSupervisorAcceptsCustomQuotaGateAndBounds(): void
    {
        $customGate = new class () implements QuotaGate {
            public function acquire(D\TenantId $tenant, string $lane, int $concurrent, int $perMinute): QuotaLease
            {
                return new class () implements QuotaLease {
                    public function release(): void {}
                };
            }
        };

        $validator = SchemaLoader::load(dirname(__DIR__, 3) . '/schemas');
        $runtime = new SandboxRuntime('/tmp/rt', '/tmp/stage', '/sys/fs/cgroup', '/usr/bin/python3', '/tmp/launch.py');
        $supervisor = new ProcessWorkerSupervisor(
            $runtime,
            new WorkerIngressBundleValidator($validator),
            $customGate,
            maxConcurrentPerTenant: 4,
            maxPerMinutePerTenant: 120,
            maxInputBytes: 1024,
        );
        self::assertInstanceOf(ProcessWorkerSupervisor::class, $supervisor);

        // Input limit cannot exceed SourceBytes::MAX_BYTES.
        $this->expectException(\InvalidArgumentException::class);
        new ProcessWorkerSupervisor(
            $runtime,
            new WorkerIngressBundleValidator($validator),
            $customGate,
            maxInputBytes: D\SourceBytes::MAX_BYTES + 1,
        );
    }

    public function testDisclosureBufferConfigBoundsAndDefaults(): void
    {
        $default = new D\DisclosureBufferConfig();
        self::assertSame(8388608, $default->maxPreloadBytes);
        self::assertSame(262144, $default->maxDerivedArtifactBytes);
        self::assertSame(' … ', $default->prunedJoiner);
        self::assertFalse($default->strictAtomRejection);

        $custom = new D\DisclosureBufferConfig(
            maxPreloadBytes: 1048576,
            maxDerivedArtifactBytes: 65536,
            prunedJoiner: ' [...] ',
            strictAtomRejection: true,
        );
        self::assertSame(' [...] ', $custom->prunedJoiner);
        self::assertTrue($custom->strictAtomRejection);

        // Hard ceilings enforced.
        $this->expectException(\InvalidArgumentException::class);
        new D\DisclosureBufferConfig(maxPreloadBytes: D\DisclosureBufferConfig::HARD_MAX_PRELOAD_BYTES + 1);
    }

    public function testDeterministicSentencePrunerCustomMarkersSplitterAndScorer(): void
    {
        $bytes = "Intro alpha.\nFollowup beta.\nOutro gamma.";
        $revision = new D\DocumentRevisionRef(
            new D\ExactSourceRef(
                new D\TenantId('01J00000000000000000000009'),
                new D\SourceId('01J00000000000000000000010'),
                new D\SourceVersionId('01J00000000000000000000011'),
                new D\SourceDigest(str_repeat('1', 64)),
            ),
            new D\DocumentRevisionId('01J00000000000000000000012'),
            new D\IrDigest(str_repeat('2', 64)),
            new D\ParserSignature('text', '1', new D\Fingerprint(str_repeat('3', 64))),
        );
        $span = new D\Span(
            D\TextLocator::segment(new D\LocalId('seg-1'), new D\LocalId('b-1'), 0, strlen($bytes)),
            new D\Sha256(hash('sha256', $bytes)),
        );
        $chunk = new D\Chunk(
            new D\ChunkRef(
                $revision,
                new D\ChunkSetId('01J00000000000000000000013'),
                new D\ChunkId('01J00000000000000000000014'),
                new D\Sha256(hash('sha256', $bytes)),
            ),
            new D\DocumentId('01J00000000000000000000015'),
            [$span],
            $bytes,
        );
        $unit = new D\Pruning\PrunableUnit($chunk, [], 0);
        $query = new D\QueryBinding(
            new D\Query('gamma'),
            new D\Query('gamma'),
            'rev1',
            new D\EffectiveProfile('test', '1.0', []),
            D\SelectionLimits::profile('compact'),
        );
        $policy = new D\Pruning\PruningPolicy(
            thresholdPermille: 100,
            alwaysKeepContext: false,
            keepAdjacentForCoreference: true,
            minKeptBytes: 8,
            maxKeptBytes: 25,
        );

        // Custom line-based SpanSplitter + custom anaphoric marker ('followup') + custom scorer preferring 'Outro'.
        $lineSplitter = new class () implements SpanSplitter {
            public function split(string $utf8): array
            {
                $parts = preg_split('/(?<=\n)/', $utf8, -1, PREG_SPLIT_NO_EMPTY);
                return $parts === false ? [$utf8] : $parts;
            }
        };

        $pruner = new DeterministicSentencePruner(
            anaphoricMarkers: ['followup'],
            spanSplitter: $lineSplitter,
            segmentScorer: static fn (string $seg, array $terms): int => str_contains($seg, 'Outro') ? 500 : 1,
        );
        $selections = $pruner->prune($query, [$unit], $policy);
        self::assertCount(1, $selections);
        $keptText = implode('', array_map(
            static fn ($s): string => substr($bytes, $s->startByte, $s->endByte - $s->startByte),
            $selections[0]->subspans,
        ));
        self::assertStringContainsString('Outro gamma.', $keptText);

        // Non-byte-exact SpanSplitter MUST fail closed.
        $badSplitter = new class () implements SpanSplitter {
            public function split(string $utf8): array { return ['tampered']; }
        };
        $badPruner = new DeterministicSentencePruner(spanSplitter: $badSplitter);
        $this->expectException(D\DomainFailure::class);
        $badPruner->prune($query, [$unit], $policy);
    }

    public function testDeterministicOutlineBuilderCustomStopwordsAndMaxTitleBytes(): void
    {
        $text = "SpecialTitle Alpha Beta Gamma\nBody text customstopword customstopword uniqueterm uniqueterm.";
        $ir = new D\IrDocument(new JsonObject([
            'schemaVersion' => 'ir-1.0',
            'tenantId' => '01J00000000000000000000020',
            'sourceVersionId' => '01J00000000000000000000021',
            'parserSignature' => new JsonObject([
                'name' => 'text',
                'version' => '1',
                'profileDigest' => str_repeat('a', 64),
            ]),
            'pages' => [new JsonObject([
                'pageId' => 'page-1',
                'physicalNo' => 1,
                'printedLabel' => null,
                'text' => $text,
                'textDigest' => hash('sha256', $text),
                'status' => 'ok',
            ])],
            'segments' => [],
            'blocks' => [
                new JsonObject([
                    'blockId' => 'b-1',
                    'kind' => 'heading',
                    'parentId' => null,
                    'order' => 0,
                    'origin' => 'source',
                    'spans' => [new JsonObject([
                        'kind' => 'page',
                        'blockId' => 'b-1',
                        'pageId' => 'page-1',
                        'physicalNo' => 1,
                        'printedLabel' => null,
                        'byteStart' => 0,
                        'byteEnd' => 29,
                    ])],
                    'provenance' => new JsonObject(['kind' => 'verbatim', 'supportingRefs' => []]),
                ]),
                new JsonObject([
                    'blockId' => 'b-2',
                    'kind' => 'text',
                    'parentId' => null,
                    'order' => 1,
                    'origin' => 'source',
                    'spans' => [new JsonObject([
                        'kind' => 'page',
                        'blockId' => 'b-2',
                        'pageId' => 'page-1',
                        'physicalNo' => 1,
                        'printedLabel' => null,
                        'byteStart' => 30,
                        'byteEnd' => strlen($text),
                    ])],
                    'provenance' => new JsonObject(['kind' => 'verbatim', 'supportingRefs' => []]),
                ]),
            ],
            'assets' => [],
            'coverage' => new JsonObject([
                'state' => 'complete',
                'counts' => new JsonObject(['processed' => 1, 'empty' => 0, 'failed' => 0, 'skipped' => 0]),
                'missingFeatures' => [],
                'diagnostics' => [],
            ]),
        ]), SchemaLoader::load(dirname(__DIR__, 3) . '/schemas'));

        $rev = new D\DocumentRevisionRef(
            new D\SourceVersionRef(
                new D\TenantId('01J00000000000000000000020'),
                new D\SourceId('01J00000000000000000000022'),
                new D\SourceVersionId('01J00000000000000000000021'),
                new D\SourceDigest(str_repeat('1', 64)),
            ),
            new D\DocumentRevisionId('01J00000000000000000000023'),
            new D\IrDigest(str_repeat('2', 64)),
            new D\ParserSignature('text', '1', new D\Fingerprint(str_repeat('a', 64))),
        );

        $builder = new DeterministicOutlineBuilder(
            stopwords: ['customstopword'],
            maxTitleBytes: 12,
        );
        $tree = $builder->build($ir, $rev);
        self::assertCount(1, $tree->nodes);
        self::assertLessThanOrEqual(12, strlen($tree->nodes[0]->title));
        self::assertNotContains('customstopword', $tree->nodes[0]->terms);
        self::assertContains('uniqueterm', $tree->nodes[0]->terms);
    }

    public function testHostProfileBuilderCredentialRefAndFromProfileRoundTrip(): void
    {
        $registry = new AdapterRegistry();
        $descriptor = new \KnowKit\Registry\AdapterDescriptor(
            new D\AdapterId('knowkit-test-clock-v1'),
            D\AdapterKind::Clock,
            '1',
            new JsonObject([
                '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                '$id' => 'urn:knowkit:test:clock:1.0',
                'type' => 'object',
                'properties' => new JsonObject([
                    'cred' => new JsonObject([
                        'type' => 'object',
                        'required' => ['handle', 'present'],
                        'properties' => new JsonObject([
                            'handle' => new JsonObject(['type' => 'string']),
                            'present' => new JsonObject(['type' => 'boolean']),
                        ]),
                        'unevaluatedProperties' => false,
                    ]),
                ]),
                'unevaluatedProperties' => false,
            ]),
            [],
        );
        $registry->register($descriptor, new class () implements \KnowKit\Registry\Factory {
            public function create(D\EffectiveProfile $profile): object
            {
                return new \KnowKit\Application\SystemClock();
            }
        });
        $registry->boot();

        $base = (new HostProfileBuilder('flex-host', '1'))
            ->bind(
                D\AdapterKind::Clock,
                new D\AdapterId('knowkit-test-clock-v1'),
                ['cred' => new D\CredentialRef('env:pg_dsn', true)],
                [],
            )
            ->parserProfile('text-v1', '1', new D\Fingerprint(str_repeat('1', 64)))
            ->searchProfile('fts-v1', '1', new D\Fingerprint(str_repeat('2', 64)))
            ->coveragePolicy('1', 'complete')
            ->quotas(8192, 8, 0)
            ->build($registry);

        // Round-tripping through HostProfileBuilder::fromProfile preserves identical digest!
        $cloned = HostProfileBuilder::fromProfile($base)->build($registry);
        self::assertTrue($base->digest()->equals($cloned->digest()));

        // Mutating via toBuilder() produces a new valid HostProfile with a distinct digest.
        $modified = $base->toBuilder()->quotas(16384, 16, 0)->build($registry);
        self::assertFalse($base->digest()->equals($modified->digest()));
    }

    public function testDocumentInputAssertMimeCustomValidatorsAndUnconditionalArchiveRejection(): void
    {
        $customBytes = '{"knowkit":true}';
        DocumentInput::assertMime(
            $customBytes,
            'application/x-custom-json',
            extraValidators: [
                'application/x-custom-json' => static fn (string $b): bool => str_starts_with($b, '{'),
            ],
        );
        $this->addToAssertionCount(1);

        // Custom validator returning false rejects.
        try {
            DocumentInput::assertMime(
                'not-json',
                'application/x-custom-json',
                extraValidators: [
                    'application/x-custom-json' => static fn (string $b): bool => str_starts_with($b, '{'),
                ],
            );
            self::fail('Expected origin_media_type');
        } catch (D\DomainFailure $e) {
            self::assertSame('origin_media_type', $e->errorCode);
        }

        // Security invariant: ZIP archive magic MUST STILL BE REJECTED even if extraValidator returns true!
        $zipMagic = "PK\x03\x04fake-archive-bytes";
        $this->expectException(D\DomainFailure::class);
        DocumentInput::assertMime(
            $zipMagic,
            'application/x-custom-any',
            extraValidators: [
                'application/x-custom-any' => static fn (string $b): bool => true,
            ],
        );
    }

    public function testKnowledgeFacadeBuilderFluentMethodsValidateRedactionKey(): void
    {
        $builder = (new KnowledgeFacadeBuilder())
            ->defaultLimits(D\SelectionLimits::profile('compact'))
            ->bufferConfig(new D\DisclosureBufferConfig(prunedJoiner: ' | '))
            ->snapshotSelector(static fn (D\Scope $s): D\SnapshotSelector => D\SnapshotSelector::active());
        self::assertInstanceOf(KnowledgeFacadeBuilder::class, $builder);

        $sink = new class () implements ObservationSink {
            public function emit(D\Observability\Observation $observation): void {}
        };
        $builder->observationSink($sink, str_repeat('k', 32));
        $this->addToAssertionCount(1);

        $this->expectException(\InvalidArgumentException::class);
        $builder->observationSink($sink, 'too-short');
    }
}
