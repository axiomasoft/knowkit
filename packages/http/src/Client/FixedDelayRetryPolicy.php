<?php

declare(strict_types=1);

namespace KnowKit\Http\Client;

/** Fixed-delay retry policy preserving default client retry semantics. */
final readonly class FixedDelayRetryPolicy implements RetryPolicy
{
    public function __construct(
        private int $delayMs = 100,
    ) {
        if ($delayMs < 0 || $delayMs > 60000) {
            throw new \InvalidArgumentException('delayMs must be between 0 and 60000');
        }
    }

    public function delayMs(int $attempt, ?int $retryAfterMs = null): int
    {
        if ($attempt < 1) {
            throw new \InvalidArgumentException('attempt must be >= 1');
        }

        return $retryAfterMs !== null ? max($this->delayMs, $retryAfterMs) : $this->delayMs;
    }
}
