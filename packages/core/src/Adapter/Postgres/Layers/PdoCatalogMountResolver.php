<?php

declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Layers;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Contracts\CatalogConnection;
use KnowKit\Contracts\CatalogMountResolver;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Layers\CatalogMountRef;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\TenantId;
use KnowKit\Domain\Ulid;
use KnowKit\Port\CatalogMountStore;

/**
 * Two-DB aware mount resolver separating shared-catalog connections from private-tenant connections.
 * Re-verifies live store state and preserves the target PostgreSQL handle and bound schema.
 */
final readonly class PdoCatalogMountResolver implements CatalogMountResolver
{
    /**
     * @param array<string, Connection> $catalogConnections Optional per-catalogTenantId Connection overrides
     * @param ?\Closure(CatalogMountRef): ?Connection $catalogConnectionResolver Optional topology routing callback
     */
    public function __construct(
        private CatalogMountStore $mounts,
        private ?Connection $sharedCatalogConnection = null,
        private ?Connection $privateTenantConnection = null,
        private array $catalogConnections = [],
        private ?\Closure $catalogConnectionResolver = null,
    ) {
        foreach ($this->catalogConnections as $tenantKey => $conn) {
            $this->assertConnectionEntry((string) $tenantKey, $conn);
        }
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

    public function resolveCatalogConnection(TenantId $callerTenantId, CatalogMountRef $mount): ?CatalogConnection
    {
        if (!$mount->sealed || !$mount->tenantId->equals($callerTenantId)) {
            throw new DomainFailure(Outcome::Denied, 'catalog_mount_denied');
        }

        $expectedGrant = CatalogMountRef::grantDigest(
            $mount->mountId,
            $mount->tenantId,
            $mount->catalogTenantId,
            $mount->snapshotRef,
            $mount->maxDisclosureMode,
        );
        if (!$mount->mountGrantDigest->equals($expectedGrant)) {
            throw new DomainFailure(Outcome::Denied, 'catalog_mount_denied');
        }

        $live = $this->resolveMount($callerTenantId, $mount->mountId);
        if (!$mount->privateTenant) {
            if ($live === null || !$this->mountsMatch($live, $mount)) {
                throw new DomainFailure(Outcome::Denied, 'catalog_mount_denied');
            }
        } else {
            if (!$mount->catalogTenantId->equals($callerTenantId)) {
                throw new DomainFailure(Outcome::Denied, 'private_catalog_tenant_mismatch');
            }
            if ($live !== null && !$this->mountsMatch($live, $mount)) {
                throw new DomainFailure(Outcome::Denied, 'catalog_mount_denied');
            }
        }

        $connection = $this->catalogConnectionResolver !== null
            ? ($this->catalogConnectionResolver)($mount)
            : null;

        if ($connection === null) {
            $connection = $this->catalogConnections[$mount->catalogTenantId->value]
                ?? ($mount->privateTenant ? $this->privateTenantConnection : $this->sharedCatalogConnection);
        }

        return $connection === null ? null : $this->toCatalogConnection($connection);
    }

    private function assertConnectionEntry(string $tenantKey, Connection $connection): void
    {
        if ($tenantKey === '') {
            throw new \InvalidArgumentException('catalogConnections key must be a non-empty tenant ULID string');
        }
        Connection::schema($connection->schema);
    }

    private function toCatalogConnection(Connection $connection): CatalogConnection
    {
        return new CatalogConnection($connection->pdo, $connection->schema);
    }

    private function mountsMatch(CatalogMountRef $live, CatalogMountRef $requested): bool
    {
        return $live->sealed
            && $live->mountId->equals($requested->mountId)
            && $live->tenantId->equals($requested->tenantId)
            && $live->catalogTenantId->equals($requested->catalogTenantId)
            && $live->snapshotRef->equals($requested->snapshotRef)
            && $live->maxDisclosureMode === $requested->maxDisclosureMode
            && $live->privateTenant === $requested->privateTenant
            && $live->mountGrantDigest->equals($requested->mountGrantDigest);
    }
}
