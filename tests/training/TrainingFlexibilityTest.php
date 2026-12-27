<?php

declare(strict_types=1);

namespace KnowKit\Tests\Training;

require_once __DIR__ . '/TrainingTestSupport.php';

use KnowKit\Domain\{DomainFailure, ProfileId, Sha256, Ulid, UtcInstant};
use KnowKit\TrainingExport\Adapter\{CompositePiiRedactor, StrictRegexPiiRedactor};
use KnowKit\TrainingExport\Application\{ExportAdmissionGate, GrpoTaskExporter, TrainingExportJobHandler};
use KnowKit\TrainingExport\Domain\{ShardPolicy, TrainingFormat, TrainingTraceRecord};
use KnowKit\TrainingExport\Port\TraceExporter;
use KnowKit\TrainingExport\Rewards\{DeterministicRewardSuite, HostDomainRewardHook};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('training:export')]
final class TrainingFlexibilityTest extends TestCase
{
    public function testStrictRegexPiiRedactorCustomRulesRequireCustomProfileIdAndCompositeFailsClosed(): void
    {
        // Security invariant: extra rules MUST NOT reuse the default ProfileId!
        try {
            new StrictRegexPiiRedactor(extraRedactRules: ['/\bEMP-\d{4}\b/' => '[REDACTED_EMP]']);
            self::fail('Expected InvalidArgumentException when custom rules reuse default ProfileId');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $customId = new ProfileId('strict-regex-pii-emp-v1');
        $empRedactor = new StrictRegexPiiRedactor(
            extraRedactRules: ['/\bEMP-\d{4}\b/' => '[REDACTED_EMP]'],
            extraResidualPatterns: ['/\bSECRET_TOKEN_[A-Z]+\b/'],
            profileId: $customId,
        );
        self::assertSame('strict-regex-pii-emp-v1', $empRedactor->id()->value);
        self::assertSame('User [REDACTED_EMP]', $empRedactor->redactOrFail('User EMP-1234'));
        self::assertTrue($empRedactor->containsResidualPii('Leaked SECRET_TOKEN_ALPHA'));

        // CompositePiiRedactor runs all children sequentially and fails closed if ANY child detects residual PII.
        $composite = new CompositePiiRedactor(
            new ProfileId('composite-pii-v1'),
            [new StrictRegexPiiRedactor(), $empRedactor],
        );
        $redacted = $composite->redactOrFail('Email alice@example.com for EMP-9999');
        self::assertStringNotContainsString('alice@example.com', $redacted);
        self::assertStringNotContainsString('EMP-9999', $redacted);

        $this->expectException(DomainFailure::class);
        $composite->redactOrFail('Leaked SECRET_TOKEN_BETA');
    }

    public function testShardPolicySplitsExportsDeterministicallyAndSupportsCustomTraceExporter(): void
    {
        $scope = TrainingTestSupport::makeScope();
        $clock = TrainingTestSupport::clock();
        $redactor = new StrictRegexPiiRedactor();
        $gate = new ExportAdmissionGate(
            TrainingTestSupport::allowAccessPolicy($scope),
            TrainingTestSupport::allowRightsPolicy(),
            TrainingTestSupport::allowDependencyStore(),
            $redactor,
            $clock,
        );

        $traces = [
            TrainingTestSupport::makeTrace(traceId: new Ulid('01J00000000000000000000101')),
            TrainingTestSupport::makeTrace(traceId: new Ulid('01J00000000000000000000102')),
            TrainingTestSupport::makeTrace(traceId: new Ulid('01J00000000000000000000103')),
        ];

        $customExporterCalls = 0;
        $customExporter = new class ($customExporterCalls) implements TraceExporter {
            public function __construct(private int &$calls) {}

            public function exportRecord(TrainingTraceRecord $trace): array
            {
                return ['customTraceId' => $trace->traceId->value];
            }

            public function exportJsonlLine(TrainingTraceRecord $trace): string
            {
                ++$this->calls;
                return json_encode($this->exportRecord($trace), JSON_THROW_ON_ERROR);
            }
        };

        $handler = new TrainingExportJobHandler(
            admissionGate: $gate,
            piiRedactorId: $redactor->id(),
            customExporters: [TrainingFormat::GroundedSftV1->value => $customExporter],
            shardPolicy: new ShardPolicy(maxRecordsPerShard: 2),
        );

        $bundle = $handler->handle(
            exportId: new Ulid('01J00000000000000000000201'),
            tenantId: $scope->tenantId,
            format: TrainingFormat::GroundedSftV1,
            createdAt: new UtcInstant('2026-11-27T12:00:00Z'),
            traces: $traces,
            validator: TrainingTestSupport::validator(),
        );

        self::assertSame(3, $customExporterCalls);
        self::assertCount(2, $bundle['manifest']->shards, '3 records with maxRecordsPerShard=2 must produce 2 shards');
        self::assertSame(2, $bundle['manifest']->shards[0]->recordCount);
        self::assertSame(1, $bundle['manifest']->shards[1]->recordCount);
        self::assertStringContainsString('customTraceId', $bundle['shardsContent'][$bundle['manifest']->shards[0]->path]);
    }

    public function testDeterministicRewardSuiteMultipleHooksWeightsBpsAndGrpoExtraVerifiers(): void
    {
        $trace = TrainingTestSupport::makeTrace(
            promptEnvelopeDigest: new Sha256(str_repeat('7', 64)),
            lockedInvariants: ['answer.must_cite' => true],
        );

        $hookA = new class () implements HostDomainRewardHook {
            public function id(): string { return 'domain_accuracy'; }
            public function evaluate(TrainingTraceRecord $trace, string $candidateResponse): int { return 8000; }
        };
        $hookB = new class () implements HostDomainRewardHook {
            public function id(): string { return 'domain_style'; }
            public function evaluate(TrainingTraceRecord $trace, string $candidateResponse): int { return 4000; }
        };

        $suite = new DeterministicRewardSuite(
            hostHook: [$hookA, $hookB],
            weightsBps: ['grounding' => 10000, 'invariants' => 10000, 'domain_accuracy' => 20000, 'domain_style' => 5000],
        );
        $evaluation = $suite->evaluate($trace, 'Grounded answer [#1].', ['[#1]']);
        self::assertSame(16000, $evaluation->breakdown['domain_accuracy']);
        self::assertSame(2000, $evaluation->breakdown['domain_style']);

        // Extra verifier specs on GrpoTaskExporter.
        $grpo = new GrpoTaskExporter(
            extraVerifierSpecs: [['id' => 'math_equiv', 'version' => '1', 'weightBps' => 5000]],
        );
        $decoded = json_decode($grpo->exportJsonlLine($trace), true, 512, JSON_THROW_ON_ERROR);
        self::assertContains(['id' => 'math_equiv', 'version' => '1', 'weightBps' => 5000], $decoded['verifierSpecs']);
    }
}
