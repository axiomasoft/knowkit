<?php

declare(strict_types=1);

namespace KnowKit\Http\Client;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Capped exponential backoff retry policy with optional deterministic/seeded symmetric jitter.
 */
final readonly class ExponentialBackoffRetryPolicy implements RetryPolicy
{
    public function __construct(
        private int $baseDelayMs = 100,
        private int $maxDelayMs = 30000,
        private int $jitterBps = 2000,
        private ?int $seed = null,
    ) {
        if ($baseDelayMs < 1 || $baseDelayMs > 60000) {
            throw new \InvalidArgumentException('baseDelayMs must be between 1 and 60000');
        }
        if ($maxDelayMs < $baseDelayMs || $maxDelayMs > 60000) {
            throw new \InvalidArgumentException('maxDelayMs must be between baseDelayMs and 60000');
        }
        if ($jitterBps < 0 || $jitterBps > 10000) {
            throw new \InvalidArgumentException('jitterBps must be between 0 and 10000');
        }
    }

    public function delayMs(int $attempt, ?int $retryAfterMs = null): int
    {
        if ($attempt < 1) {
            throw new \InvalidArgumentException('attempt must be >= 1');
        }
        $shift = min(20, $attempt - 1);
        $raw = min($this->maxDelayMs, $this->baseDelayMs * (1 << $shift));
        $spread = intdiv($raw * $this->jitterBps, 10000);
        if ($spread > 0) {
            if ($this->seed !== null) {
                $randomizer = new Randomizer(new Mt19937($this->seed + ($attempt * 7919)));
                $delta = $randomizer->getInt(-$spread, $spread);
            } else {
                $delta = random_int(-$spread, $spread);
            }
            $raw = max(0, min($this->maxDelayMs, $raw + $delta));
        }

        if ($retryAfterMs !== null) {
            return min(60000, max($raw, $retryAfterMs));
        }

        return $raw;
    }
}
