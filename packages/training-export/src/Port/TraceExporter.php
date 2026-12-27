<?php

declare(strict_types=1);

namespace KnowKit\TrainingExport\Port;

use KnowKit\TrainingExport\Domain\TrainingTraceRecord;

/**
 * Strategy interface for exporting an admitted, PII-redacted TrainingTraceRecord to a deterministic JSONL line.
 */
interface TraceExporter
{
    /** @return array<string, mixed> */
    public function exportRecord(TrainingTraceRecord $trace): array;

    public function exportJsonlLine(TrainingTraceRecord $trace): string;
}
