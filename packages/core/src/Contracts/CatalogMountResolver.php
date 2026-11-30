<?php

declare(strict_types=1);

namespace KnowKit\Contracts;

use KnowKit\Domain\Layers\CatalogMountRef;
use KnowKit\Domain\TenantId;
use KnowKit\Domain\Ulid;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Upstream SPI for resolving sealed tenant catalog mounts and their isolated storage connections.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CatalogMountResolver
{
    /** @return list<CatalogMountRef> */
    public function activeMountsForTenant(TenantId $tenantId): array;

    public function resolveMount(TenantId $tenantId, Ulid $mountId): ?CatalogMountRef;

    public function resolveCatalogConnection(TenantId $callerTenantId, CatalogMountRef $mount): ?CatalogConnection;
}
