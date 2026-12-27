<?php

declare(strict_types=1);

namespace KnowKit\Http\Client;

/** Computes bounded retry delay in milliseconds for a retryable attempt (1-indexed). */
interface RetryPolicy
{
    public function delayMs(int $attempt, ?int $retryAfterMs = null): int;
}
