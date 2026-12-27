<?php

declare(strict_types=1);

namespace KnowKit\TrainingExport\Application;

use KnowKit\Domain\{
    DomainFailure,
    JobType,
    Outcome,
    ProfileId,
    Sha256,
    SnapshotRef,
    TenantId,
    Ulid,
    UtcInstant,
};
use KnowKit\Domain\Contract\ContractValidator;
use KnowKit\TrainingExport\Domain\{
    ExportShardReceipt,
    ShardPolicy,
    TrainingExportManifest,
    TrainingFormat,
    TrainingTraceRecord,
};
use KnowKit\TrainingExport\Port\TraceExporter;

final readonly class TrainingExportJobHandler
{
    /** @var array<string, TraceExporter> */
    private array $customExporters;

    /**
     * @param array<string, TraceExporter> $customExporters Optional overrides keyed by TrainingFormat->value.
     */
    public function __construct(
        private ExportAdmissionGate $admissionGate,
        private ProfileId $piiRedactorId,
        private TraceExporter $distillExporter = new ContextDistillationExporter(),
        private TraceExporter $sftExporter = new GroundedSftExporter(),
        private TraceExporter $grpoExporter = new GrpoTaskExporter(),
        array $customExporters = [],
        private ?ShardPolicy $shardPolicy = null,
    ) {
        if ($piiRedactorId->value !== $admissionGate->redactorId()->value) {
            throw new \InvalidArgumentException('piiRedactorId must be the id of the redactor that admits traces');
        }
        $validated = [];
        foreach ($customExporters as $formatKey => $exporter) {
            /** @var int|string $formatKey */
            /** @var mixed $exporter */
            if (!is_string($formatKey) || TrainingFormat::tryFrom($formatKey) === null || !$exporter instanceof TraceExporter) {
                throw new \InvalidArgumentException('Custom trace exporters must be keyed by valid TrainingFormat values');
            }
            $validated[$formatKey] = $exporter;
        }
        $this->customExporters = $validated;
    }

    public static function jobType(): JobType
    {
        return new JobType('export_training_traces');
    }

    /**
     * @param list<TrainingTraceRecord> $traces
     * @return array{
     *   manifest: TrainingExportManifest,
     *   shardsContent: array<string, string>,
     *   auditExcluded: list<array{traceId: string, reason: string}>
     * }
     */
    public function handle(
        Ulid $exportId,
        TenantId $tenantId,
        TrainingFormat $format,
        UtcInstant $createdAt,
        array $traces,
        ContractValidator $validator,
        string $shardDir = 'shards',
    ): array {
        $sortedTraces = $traces;
        usort($sortedTraces, static fn (TrainingTraceRecord $a, TrainingTraceRecord $b): int => strcmp($a->traceId->value, $b->traceId->value));

        $shardsContent = [];
        $result = $this->handleStream(
            exportId: $exportId,
            tenantId: $tenantId,
            format: $format,
            createdAt: $createdAt,
            traces: $sortedTraces,
            validator: $validator,
            shardWriter: static function (string $path, string $chunk) use (&$shardsContent): void {
                $shardsContent[$path] = ($shardsContent[$path] ?? '') . $chunk;
            },
            shardDir: $shardDir,
        );

        return [
            'manifest' => $result['manifest'],
            'shardsContent' => $shardsContent,
            'auditExcluded' => $result['auditExcluded'],
        ];
    }

    /**
     * Stream traces through admission and export directly to $shardWriter(string $shardPath, string $chunk)
     * with incremental SHA-256 hashing and O(1) shard buffering. Callers requiring deterministic
     * traceId-sorted output across runs should supply traces already ordered by traceId.
     *
     * @param iterable<TrainingTraceRecord> $traces
     * @param callable(string, string): void $shardWriter
     * @return array{
     *   manifest: TrainingExportManifest,
     *   auditExcluded: list<array{traceId: string, reason: string}>
     * }
     */
    public function handleStream(
        Ulid $exportId,
        TenantId $tenantId,
        TrainingFormat $format,
        UtcInstant $createdAt,
        iterable $traces,
        ContractValidator $validator,
        callable $shardWriter,
        string $shardDir = 'shards',
    ): array {
        $exporter = $this->exporterFor($format);
        $prefix = rtrim($shardDir, '/') . '/' . $format->value;
        $multiShard = $this->shardPolicy !== null && $this->shardPolicy->isMultiShard();
        $maxRecords = $multiShard ? $this->shardPolicy->maxRecordsPerShard : null;
        $maxBytes = $multiShard ? $this->shardPolicy->maxBytesPerShard : null;

        $excludedCounts = [];
        $auditExcluded = [];
        $layerStackDigests = [];
        $snapshotRefs = [];
        $includedCount = 0;

        /** @var list<ExportShardReceipt> $shards */
        $shards = [];
        $shardIndex = 1;
        $currentPath = sprintf('%s-%04d.jsonl', $prefix, $shardIndex);
        $currentHash = hash_init('sha256');
        $currentRecords = 0;
        $currentBytes = 0;

        foreach ($traces as $trace) {
            try {
                if (!$trace->scope->tenantId->equals($tenantId)) {
                    throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
                }
                foreach ($trace->snapshotRefs as $snap) {
                    if (!$snap->tenantId->equals($tenantId)) {
                        throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
                    }
                }
                foreach ($trace->sourceRefs as $src) {
                    if (!$src->tenantId->equals($tenantId)) {
                        throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
                    }
                }
                $admitted = $this->admissionGate->admit($trace);
                if (!$admitted->scope->tenantId->equals($tenantId)) {
                    throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
                }
                $line = $exporter->exportJsonlLine($admitted);
                foreach ($admitted->snapshotRefs as $snap) {
                    if (!$snap->tenantId->equals($tenantId)) {
                        throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
                    }
                    $key = $snap->tenantId->value . ':' . $snap->kbId->value . ':' . $snap->snapshotId->value . ':' . $snap->manifestDigest->value;
                    $snapshotRefs[$key] ??= $snap;
                }
                $layerStackDigests[$admitted->layerStackDigest->value] ??= $admitted->layerStackDigest;

                $chunk = $line . "\n";
                $lineBytes = strlen($chunk);
                if (
                    $multiShard
                    && $currentRecords > 0
                    && (
                        ($maxRecords !== null && $currentRecords >= $maxRecords)
                        || ($maxBytes !== null && $currentBytes + $lineBytes > $maxBytes)
                    )
                ) {
                    $shards[] = new ExportShardReceipt(
                        path: $currentPath,
                        recordCount: $currentRecords,
                        sha256: new Sha256(hash_final($currentHash)),
                        byteLength: $currentBytes,
                    );
                    ++$shardIndex;
                    $currentPath = sprintf('%s-%04d.jsonl', $prefix, $shardIndex);
                    $currentHash = hash_init('sha256');
                    $currentRecords = 0;
                    $currentBytes = 0;
                }
                $shardWriter($currentPath, $chunk);
                hash_update($currentHash, $chunk);
                ++$currentRecords;
                $currentBytes += $lineBytes;
                ++$includedCount;
            } catch (DomainFailure $failure) {
                $code = $failure->errorCode;
                $excludedCounts[$code] = ($excludedCounts[$code] ?? 0) + 1;
                // Audit log records ONLY traceId and machine reason code — never plaintext!
                $auditExcluded[] = [
                    'traceId' => $trace->traceId->value,
                    'reason' => $code,
                ];
            }
        }

        if ($includedCount === 0) {
            $shardWriter($currentPath, '');
            $shards[] = new ExportShardReceipt(
                path: $currentPath,
                recordCount: 0,
                sha256: new Sha256(hash_final($currentHash)),
                byteLength: 0,
            );
        } elseif ($currentRecords > 0) {
            $shards[] = new ExportShardReceipt(
                path: $currentPath,
                recordCount: $currentRecords,
                sha256: new Sha256(hash_final($currentHash)),
                byteLength: $currentBytes,
            );
        }

        ksort($layerStackDigests, SORT_STRING);
        ksort($snapshotRefs, SORT_STRING);

        $manifest = TrainingExportManifest::create(
            exportId: $exportId,
            tenantId: $tenantId,
            format: $format,
            createdAt: $createdAt,
            layerStackDigests: array_values($layerStackDigests),
            snapshotRefs: array_values($snapshotRefs),
            shards: $shards,
            includedCount: $includedCount,
            excludedCountsByReason: $excludedCounts,
            piiRedactorId: $this->piiRedactorId,
            validator: $validator,
        );

        return [
            'manifest' => $manifest,
            'auditExcluded' => $auditExcluded,
        ];
    }

    private function exporterFor(TrainingFormat $format): TraceExporter
    {
        return $this->customExporters[$format->value] ?? match ($format) {
            TrainingFormat::DistillPairsV1 => $this->distillExporter,
            TrainingFormat::GroundedSftV1 => $this->sftExporter,
            TrainingFormat::GrpoTasksV1 => $this->grpoExporter,
        };
    }
}
