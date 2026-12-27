<?php

declare(strict_types=1);

namespace KnowKit\Tests\Training;

require_once __DIR__ . '/TrainingTestSupport.php';

use KnowKit\Domain\{DomainFailure, Ulid, UtcInstant};
use KnowKit\TrainingExport\Adapter\StrictRegexPiiRedactor;
use KnowKit\TrainingExport\Application\{ExportAdmissionGate, TrainingExportJobHandler};
use KnowKit\TrainingExport\Domain\{ShardPolicy, TrainingFormat};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('training:export')]
final class PerformanceRegressionTest extends TestCase
{
    public function testStrictRegexPiiRedactorPreGuardsCoverEveryBuiltInRuleAndFailClosedOnInvalidUtf8(): void
    {
        $redactor = new StrictRegexPiiRedactor();

        $allRules = [
            ["-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA\n-----END RSA PRIVATE KEY-----", '[REDACTED_KEY]'],
            ['eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3OCJ9.abcdefghijklmno', '[REDACTED_JWT]'],
            ['sk-live-abcdefghijklmnopqrstuvwxyz', '[REDACTED_API_KEY]'],
            ['pk-test-abcdefghijklmnopqrstuvwxyz', '[REDACTED_API_KEY]'],
            ['rk-proj-abcdefghijklmnopqrstuvwxyz', '[REDACTED_API_KEY]'],
            ['ghp_1234567890abcdefghijklmnop', '[REDACTED_API_KEY]'],
            ['AKIAIOSFODNN7EXAMPLE', '[REDACTED_API_KEY]'],
            ['Bearer abcdefghijklmnopqrstuvwx', 'Bearer [REDACTED_TOKEN]'],
            ['bearer ABCDEFGHIJKLMNOPQRSTUVWX', 'Bearer [REDACTED_TOKEN]'],
            ['api_key: supersecretvalue1234', '[REDACTED_SECRET]'],
            ['SECRET-KEY = "mySecretValue9999"', '[REDACTED_SECRET]'],
            ['access_token=abcdefghijklmnop', '[REDACTED_SECRET]'],
            ['user.name+tag@sub.example.org', '[REDACTED_EMAIL]'],
            ['112-233-445 95', '[REDACTED_SNILS]'],
            ['112-233-445-95', '[REDACTED_SNILS]'],
            ['INN: 7707083893', '[REDACTED_INN]'],
            ['инн № 770708389312', '[REDACTED_INN]'],
            ['passport series 45 09 # 123456', '[REDACTED_PASSPORT]'],
            ['Паспорт 45 09 123456', '[REDACTED_PASSPORT]'],
            ['Series: 45 09 123456', '[REDACTED_PASSPORT]'],
            ['серия 45 09 № 123456', '[REDACTED_PASSPORT]'],
            ['45 09 # 123456', '[REDACTED_PASSPORT]'],
            ['45 09 123456', '[REDACTED_PASSPORT]'],
            ['+7 (999) 123-45-67', '[REDACTED_PHONE]'],
            ['89991234567', '[REDACTED_PHONE]'],
            ['(999) 123-45-67', '[REDACTED_PHONE]'],
            ['Phone: 9991234567', '[REDACTED_PHONE]'],
            ['моб. +7 999 123-45-67', '[REDACTED_PHONE]'],
        ];

        foreach ($allRules as [$pii, $marker]) {
            $input = 'Prefix ' . $pii . ' suffix.';
            self::assertTrue($redactor->containsResidualPii($input), 'Missed residual PII for: ' . $pii);
            $out = $redactor->redactOrFail($input);
            self::assertStringContainsString($marker, $out, 'Wrong marker for: ' . $pii);
            self::assertStringNotContainsString($pii, $out, 'Unredacted PII leaked for: ' . $pii);
            self::assertFalse($redactor->containsResidualPii($out));
        }

        // Clean text without PII triggers must pass untouched.
        $clean = 'Regular technical documentation discussing cache prefixes and canonical JSON without any secrets.';
        self::assertSame($clean, $redactor->redactOrFail($clean));
        self::assertFalse($redactor->containsResidualPii($clean));

        // Invalid UTF-8 must fail closed.
        self::assertTrue($redactor->containsResidualPii("bad\xFFutf8"));
        $this->expectException(DomainFailure::class);
        $redactor->redact("bad\xFFutf8");
    }

    public function testHandleStreamMatchesHandleBitForBitAcrossSingleMultiAndEmptyShards(): void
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
        $exportId = new Ulid('01J00000000000000000000900');
        $createdAt = new UtcInstant('2026-11-06T12:00:00Z');
        $validator = TrainingTestSupport::validator();

        $traces = [
            TrainingTestSupport::makeTrace(traceId: new Ulid('01J00000000000000000000101')),
            TrainingTestSupport::makeTrace(traceId: new Ulid('01J00000000000000000000102')),
            TrainingTestSupport::makeTrace(traceId: new Ulid('01J00000000000000000000103')),
        ];

        foreach ([null, new ShardPolicy(maxRecordsPerShard: 2)] as $policy) {
            $handler = new TrainingExportJobHandler($gate, $redactor->id(), shardPolicy: $policy);
            foreach ([$traces, []] as $dataset) {
                $buffered = $handler->handle($exportId, $scope->tenantId, TrainingFormat::GroundedSftV1, $createdAt, $dataset, $validator);

                $streamedShards = [];
                $gen = (static function () use ($dataset): \Generator {
                    foreach ($dataset as $item) {
                        yield $item;
                    }
                })();
                $streamed = $handler->handleStream(
                    exportId: $exportId,
                    tenantId: $scope->tenantId,
                    format: TrainingFormat::GroundedSftV1,
                    createdAt: $createdAt,
                    traces: $gen,
                    validator: $validator,
                    shardWriter: static function (string $path, string $chunk) use (&$streamedShards): void {
                        $streamedShards[$path] = ($streamedShards[$path] ?? '') . $chunk;
                    },
                );

                self::assertSame($buffered['manifest']->digest()->value, $streamed['manifest']->digest()->value);
                self::assertSame(
                    \KnowKit\Domain\Contract\Jcs::canonicalize($buffered['manifest']->toWire()),
                    \KnowKit\Domain\Contract\Jcs::canonicalize($streamed['manifest']->toWire()),
                );
                self::assertSame($buffered['shardsContent'], $streamedShards);
                self::assertSame($buffered['auditExcluded'], $streamed['auditExcluded']);
            }
        }
    }
}
