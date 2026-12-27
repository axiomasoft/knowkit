<?php

declare(strict_types=1);

namespace KnowKit\TrainingExport\Domain;

/** Optional deterministic sharding bounds for JSONL training trace exports (null = single shard). */
final readonly class ShardPolicy
{
    public function __construct(
        public ?int $maxRecordsPerShard = null,
        public ?int $maxBytesPerShard = null,
    ) {
        if ($maxRecordsPerShard !== null && $maxRecordsPerShard < 1) {
            throw new \InvalidArgumentException('maxRecordsPerShard must be >= 1');
        }
        if ($maxBytesPerShard !== null && $maxBytesPerShard < 1) {
            throw new \InvalidArgumentException('maxBytesPerShard must be >= 1');
        }
    }

    public function isMultiShard(): bool
    {
        return $this->maxRecordsPerShard !== null || $this->maxBytesPerShard !== null;
    }
}
