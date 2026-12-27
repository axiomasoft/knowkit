<?php
declare(strict_types=1);

namespace KnowKit\Application;

use KnowKit\Domain\UtcInstant;
use KnowKit\Port\Clock;

/** Default UTC system clock for callers that do not inject a deterministic Clock. */
final readonly class SystemClock implements Clock
{
    public function now(): UtcInstant
    {
        return new UtcInstant((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'));
    }
}
