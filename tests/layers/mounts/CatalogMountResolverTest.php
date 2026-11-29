<?php

declare(strict_types=1);

namespace KnowKit\Tests\Layers\Mounts;

require_once dirname(__DIR__, 2) . '/storage/catalog/bootstrap.php';

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Adapter\Postgres\Layers\PdoCatalogMountResolver;
use KnowKit\Adapter\Postgres\Layers\PdoCatalogMountStore;
use KnowKit\Contracts\CatalogMountResolver;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Fingerprint;
use KnowKit\Domain\KbId;
use KnowKit\Domain\Layers\CatalogMountRef;
use KnowKit\Domain\Layers\DisclosureMode;
use KnowKit\Domain\LockMode;
use KnowKit\Domain\Operation;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\ResourceRef;
use KnowKit\Domain\SnapshotId;
use KnowKit\Domain\SnapshotRef;
use KnowKit\Domain\TenantId;
use KnowKit\Domain\Ulid;
use KnowKit\Tests\Storage\Catalog\CatalogFixture;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('layers:mounts')]
final class CatalogMountResolverTest extends TestCase
{
    public function testCatalogMountResolverSpiAttributeAndTwoDbIsolation(): void
    {
        $attrs = (new \ReflectionClass(CatalogMountResolver::class))->getAttributes(Spi::class);
        self::assertCount(1, $attrs);
        $spi = $attrs[0]->newInstance();
        self::assertSame(SpiKind::Implement, $spi->kind);
        self::assertSame('1.0', $spi->since);

        CatalogFixture::run(function (CatalogFixture $sharedFx): void {
            CatalogFixture::run(function (CatalogFixture $privateFx) use ($sharedFx): void {
                $sharedFx->tenant(1);
                $sharedFx->kb(1);
                $scope = $sharedFx->scope(1);

                $catalogTenantId = new TenantId(CatalogFixture::id(2));
                $catalogKbId = new KbId(CatalogFixture::id(102));
                $snapshotId = new SnapshotId(CatalogFixture::id(202));
                $manifestDigest = new Fingerprint(str_repeat('f', 64));

                $sharedFx->tx->run(function () use ($sharedFx, $catalogTenantId, $catalogKbId, $snapshotId, $manifestDigest): void {
                    $sharedFx->tx->lockTenant($catalogTenantId, LockMode::Update);
                    $sharedFx->db->execute(
                        'INSERT INTO ' . $sharedFx->db->table('tenants') . " (id, name, serving_state, isolation_kind) VALUES (?, ?, 'ready', 'shared_catalog_readonly')",
                        [$catalogTenantId->value, 'catalog-' . $catalogTenantId->value],
                    );
                    $sharedFx->db->execute(
                        'INSERT INTO ' . $sharedFx->db->table('knowledge_bases') .
                        " (tenant_id, id, name, policy_ref, coverage_policy, default_profile) VALUES (?, ?, 'Shared Catalog', 'owner:catalog', '{}'::jsonb, 'postgres-fts-simple-v1')",
                        [$catalogTenantId->value, $catalogKbId->value],
                    );
                    $sharedFx->db->execute(
                        'INSERT INTO ' . $sharedFx->db->table('publication_snapshots') .
                        ' (tenant_id, id, kb_id, manifest_digest, created_at, sealed) VALUES (?, ?, ?, ?, ?, true)',
                        [$catalogTenantId->value, $snapshotId->value, $catalogKbId->value, $manifestDigest->value, $sharedFx->clock->now()->value],
                    );
                });

                $snapshotRef = new SnapshotRef($catalogTenantId, $catalogKbId, $snapshotId, $manifestDigest);
                $mountId = new Ulid(CatalogFixture::id(901));
                $sharedMount = new CatalogMountRef(
                    mountId: $mountId,
                    tenantId: $scope->tenantId,
                    catalogTenantId: $catalogTenantId,
                    snapshotRef: $snapshotRef,
                    maxDisclosureMode: DisclosureMode::DerivedOnly,
                    sealed: true,
                    mountGrantDigest: CatalogMountRef::grantDigest($mountId, $scope->tenantId, $catalogTenantId, $snapshotRef, DisclosureMode::DerivedOnly),
                    privateTenant: false,
                );

                $store = new PdoCatalogMountStore($sharedFx->db, $sharedFx->tx, $sharedFx->clock, $sharedFx->ids);
                $receipt = $sharedFx->owner->decide($scope, new ResourceRef($scope->tenantId, 'knowledge_base', $scope->kbId), Operation::CatalogMount);
                $store->mount($scope, $sharedMount, $receipt);

                $privateConn = new Connection($privateFx->db->pdo, $privateFx->db->schema);
                $sharedConn = new Connection($sharedFx->db->pdo, $sharedFx->db->schema);
                $resolver = new PdoCatalogMountResolver($store, $sharedConn, $privateConn);

                $active = $resolver->activeMountsForTenant($scope->tenantId);
                self::assertCount(1, $active);
                self::assertSame($mountId->value, $active[0]->mountId->value);
                self::assertSame($sharedMount->mountId->value, $resolver->resolveMount($scope->tenantId, $mountId)?->mountId->value);
                self::assertSame($sharedConn->pdo, $resolver->resolveCatalogConnection($scope->tenantId, $sharedMount));

                $otherTenant = new TenantId(CatalogFixture::id(99));
                self::assertSame([], $resolver->activeMountsForTenant($otherTenant));
                self::assertNull($resolver->resolveMount($otherTenant, $mountId));

                $ownSnapshotRef = new SnapshotRef(
                    $scope->tenantId,
                    new KbId(CatalogFixture::id(103)),
                    new SnapshotId(CatalogFixture::id(203)),
                    $manifestDigest,
                );

                // Calling with a different tenant identity fails closed with catalog_mount_denied.
                try {
                    $resolver->resolveCatalogConnection($otherTenant, $sharedMount);
                    self::fail('Expected catalog_mount_denied for foreign caller tenant');
                } catch (DomainFailure $e) {
                    self::assertSame(Outcome::Denied, $e->outcome);
                    self::assertSame('catalog_mount_denied', $e->errorCode);
                }

                $unsealedMount = new CatalogMountRef(
                    mountId: new Ulid(CatalogFixture::id(903)),
                    tenantId: $scope->tenantId,
                    catalogTenantId: $scope->tenantId,
                    snapshotRef: $ownSnapshotRef,
                    maxDisclosureMode: DisclosureMode::DerivedOnly,
                    sealed: false,
                    mountGrantDigest: CatalogMountRef::grantDigest(new Ulid(CatalogFixture::id(903)), $scope->tenantId, $scope->tenantId, $ownSnapshotRef, DisclosureMode::DerivedOnly),
                    privateTenant: true,
                );
                try {
                    $resolver->resolveCatalogConnection($scope->tenantId, $unsealedMount);
                    self::fail('Expected catalog_mount_denied');
                } catch (DomainFailure $e) {
                    self::assertSame(Outcome::Denied, $e->outcome);
                    self::assertSame('catalog_mount_denied', $e->errorCode);
                }

                $ownPrivateMount = new CatalogMountRef(
                    mountId: new Ulid(CatalogFixture::id(904)),
                    tenantId: $scope->tenantId,
                    catalogTenantId: $scope->tenantId,
                    snapshotRef: $ownSnapshotRef,
                    maxDisclosureMode: DisclosureMode::VerbatimAllowed,
                    sealed: true,
                    mountGrantDigest: CatalogMountRef::grantDigest(new Ulid(CatalogFixture::id(904)), $scope->tenantId, $scope->tenantId, $ownSnapshotRef, DisclosureMode::VerbatimAllowed),
                    privateTenant: true,
                );
                self::assertSame($privateConn->pdo, $resolver->resolveCatalogConnection($scope->tenantId, $ownPrivateMount));
            });
        });
    }
}
