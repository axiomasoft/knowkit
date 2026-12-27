<?php

declare(strict_types=1);

namespace KnowKit\Port;

/** Active quota lease that MUST be released when the bounded operation finishes. */
interface QuotaLease
{
    public function release(): void;
}
