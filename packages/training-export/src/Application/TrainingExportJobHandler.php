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

        $exporter = $this->exporterFor($format);
        $lines = [];
        $excludedCounts = [];
        $auditExcluded = [];
        $layerStackDigests = [];
        $snapshotRefs = [];

        foreach ($sortedTraces as $trace) {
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
                $lines[] = $exporter->exportJsonlLine($admitted);
                foreach ($admitted->snapshotRefs as $snap) {
                    if (!$snap->tenantId->equals($tenantId)) {
                        throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
                    }
                    $key = $snap->tenantId->value . ':' . $snap->kbId->value . ':' . $snap->snapshotId->value . ':' . $snap->manifestDigest->value;
                    $snapshotRefs[$key] ??= $snap;
                }
                $layerStackDigests[$admitted->layerStackDigest->value] ??= $admitted->layerStackDigest;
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

        ksort($layerStackDigests, SORT_STRING);
        ksort($snapshotRefs, SORT_STRING);

        [$shards, $shardsContent] = $this->partitionShards($lines, $format, $shardDir);

        $manifest = TrainingExportManifest::create(
            exportId: $exportId,
            tenantId: $tenantId,
            format: $format,
            createdAt: $createdAt,
            layerStackDigests: array_values($layerStackDigests),
            snapshotRefs: array_values($snapshotRefs),
            shards: $shards,
            includedCount: count($lines),
            excludedCountsByReason: $excludedCounts,
            piiRedactorId: $this->piiRedactorId,
            validator: $validator,
        );

        return [
            'manifest' => $manifest,
            'shardsContent' => $shardsContent,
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

    /**
     * @param list<string> $lines
     * @return array{0: list<ExportShardReceipt>, 1: array<string, string>}
     */
    private function partitionShards(array $lines, TrainingFormat $format, string $shardDir): array
    {
        $prefix = rtrim($shardDir, '/') . '/' . $format->value;
        if ($lines === [] || $this->shardPolicy === null || !$this->shardPolicy->isMultiShard()) {
            $path = sprintf('%s-%04d.jsonl', $prefix, 1);
            $bytes = $lines === [] ? '' : implode("\n", $lines) . "\n";

            return [
                [
                    new ExportShardReceipt(
                        path: $path,
                        recordCount: count($lines),
                        sha256: new Sha256(hash('sha256', $bytes)),
                        byteLength: strlen($bytes),
                    ),
                ],
                [$path => $bytes],
            ];
        }

        $maxRecords = $this->shardPolicy->maxRecordsPerShard;
        $maxBytes = $this->shardPolicy->maxBytesPerShard;
        /** @var list<list<string>> $groups */
        $groups = [];
        $current = [];
        $currentBytes = 0;

        foreach ($lines as $line) {
            $lineBytes = strlen($line) + 1;
            if (
                $current !== []
                && (
                    ($maxRecords !== null && count($current) >= $maxRecords)
                    || ($maxBytes !== null && $currentBytes + $lineBytes > $maxBytes)
                )
            ) {
                $groups[] = $current;
                $current = [];
                $currentBytes = 0;
            }
            $current[] = $line;
            $currentBytes += $lineBytes;
        }
        $groups[] = $current;

        $receipts = [];
        $content = [];
        foreach ($groups as $index => $group) {
            $path = sprintf('%s-%04d.jsonl', $prefix, $index + 1);
            $bytes = implode("\n", $group) . "\n";
            $receipts[] = new ExportShardReceipt(
                path: $path,
                recordCount: count($group),
                sha256: new Sha256(hash('sha256', $bytes)),
                byteLength: strlen($bytes),
            );
            $content[$path] = $bytes;
        }

        return [$receipts, $content];
    }
}
