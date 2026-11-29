<?php

declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Layers;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Contracts\CatalogMountResolver;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Layers\CatalogMountRef;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\TenantId;
use KnowKit\Domain\Ulid;
use KnowKit\Port\CatalogMountStore;

/**
 * Two-DB aware mount resolver separating shared-catalog connections from private-tenant connections.
 * Never returns unsealed mounts or crosses tenant mount boundaries.
 */
final readonly class PdoCatalogMountResolver implements CatalogMountResolver
{
    public function __construct(
        private CatalogMountStore $mounts,
        private ?Connection $sharedCatalogConnection = null,
        private ?Connection $privateTenantConnection = null,
    ) {
    }

    /** @return list<CatalogMountRef> */
    public function activeMountsForTenant(TenantId $tenantId): array
    {
        $active = [];
        foreach ($this->mounts->listActiveMounts($tenantId) as $mount) {
            if ($mount->sealed && $mount->tenantId->equals($tenantId)) {
                $active[] = $mount;
            }
        }
        return $active;
    }

    public function resolveMount(TenantId $tenantId, Ulid $mountId): ?CatalogMountRef
    {
        foreach ($this->activeMountsForTenant($tenantId) as $mount) {
            if ($mount->mountId->equals($mountId)) {
                return $mount;
            }
        }
        return null;
    }

    public function resolveCatalogConnection(TenantId $callerTenantId, CatalogMountRef $mount): ?\PDO
    {
        if (!$mount->sealed || !$mount->tenantId->equals($callerTenantId)) {
            throw new DomainFailure(Outcome::Denied, 'catalog_mount_denied');
        }
        if ($mount->privateTenant) {
            if (!$mount->catalogTenantId->equals($callerTenantId)) {
                throw new DomainFailure(Outcome::Denied, 'private_catalog_tenant_mismatch');
            }
            return $this->privateTenantConnection?->pdo;
        }

        return $this->sharedCatalogConnection?->pdo;
    }
}
