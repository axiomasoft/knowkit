<?php

declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\TenantId;

/** Shared tenant concurrency and rate quota gate for single-host or distributed deployments. */
interface QuotaGate
{
    public function acquire(TenantId $tenant, string $lane, int $concurrent, int $perMinute): QuotaLease;
}
