<?php

declare(strict_types=1);

namespace KnowKit\Tests\Layers\Mounts;

require_once dirname(__DIR__, 2) . '/storage/catalog/bootstrap.php';

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Adapter\Postgres\Layers\PdoCatalogMountResolver;
use KnowKit\Adapter\Postgres\Layers\PdoCatalogMountStore;
use KnowKit\Contracts\CatalogConnection;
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
use KnowKit\Port\CatalogMountStore;
use KnowKit\Tests\Storage\Catalog\CatalogFixture;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('layers:mounts')]
final class CatalogMountResolverTest extends TestCase
{
    public function testPrivateConnectionRequiresMatchingActiveMount(): void
    {
        $tenantId = new TenantId(CatalogFixture::id(1));
        $mountId = new Ulid(CatalogFixture::id(904));
        $snapshot = new SnapshotRef(
            $tenantId,
            new KbId(CatalogFixture::id(100)),
            new SnapshotId(CatalogFixture::id(204)),
            new Fingerprint(str_repeat('f', 64)),
        );
        $mode = DisclosureMode::VerbatimAllowed;
        $mount = new CatalogMountRef(
            $mountId,
            $tenantId,
            $tenantId,
            $snapshot,
            $mode,
            true,
            CatalogMountRef::grantDigest($mountId, $tenantId, $tenantId, $snapshot, $mode),
            privateTenant: true,
        );

        $role = $this->createStub(\PDOStatement::class);
        $role->method('fetchColumn')->willReturn(false);
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('getAttribute')->willReturn('pgsql');
        $pdo->method('query')->willReturn($role);
        $connection = new Connection($pdo, 'private_catalog');
        $store = $this->createStub(CatalogMountStore::class);
        $store->method('listActiveMounts')->willReturnOnConsecutiveCalls([$mount], []);
        $resolver = new PdoCatalogMountResolver($store, privateTenantConnection: $connection);

        $resolved = $resolver->resolveCatalogConnection($tenantId, $mount);
        self::assertSame($pdo, $resolved?->pdo);
        self::assertSame('private_catalog', $resolved?->schema);

        $this->expectException(DomainFailure::class);
        $this->expectExceptionMessage('catalog_mount_denied');
        $resolver->resolveCatalogConnection($tenantId, $mount);
    }

    public function testCatalogMountResolverSpiAttributeAndTwoDbIsolation(): void
    {
        $attrs = (new \ReflectionClass(CatalogMountResolver::class))->getAttributes(Spi::class);
        self::assertCount(1, $attrs);
        $spi = $attrs[0]->newInstance();
        self::assertSame(SpiKind::Implement, $spi->kind);
        self::assertSame('1.0', $spi->since);

        CatalogFixture::run(function (CatalogFixture $privateFx): void {
            $catalogDsn = $this->resolveDistinctCatalogDsn($privateFx);
            CatalogFixture::run(function (CatalogFixture $sharedFx) use ($privateFx): void {
                $privateDbName = (string) $privateFx->db->pdo->query('SELECT current_database()')->fetchColumn();
                $sharedDbName = (string) $sharedFx->db->pdo->query('SELECT current_database()')->fetchColumn();
                self::assertNotSame($privateDbName, $sharedDbName, 'Shared and private catalogs must reside in distinct PostgreSQL databases');
                self::assertNotSame($privateFx->db->schema, $sharedFx->db->schema);

                $privateFx->tenant(1);
                $privateFx->kb(1);
                $scope = $privateFx->scope(1);

                $catalogTenantId = new TenantId(CatalogFixture::id(2));
                $catalogKbId = new KbId(CatalogFixture::id(102));
                $snapshotId = new SnapshotId(CatalogFixture::id(202));
                $manifestDigest = new Fingerprint(str_repeat('f', 64));

                $catalogTenant2Id = new TenantId(CatalogFixture::id(3));
                $catalogKb2Id = new KbId(CatalogFixture::id(103));
                $snapshot2Id = new SnapshotId(CatalogFixture::id(203));
                $manifest2Digest = new Fingerprint(str_repeat('e', 64));

                $privateFx->tx->run(function () use (
                    $privateFx,
                    $catalogTenantId,
                    $catalogKbId,
                    $snapshotId,
                    $manifestDigest,
                ): void {
                    $privateFx->tx->lockTenant($catalogTenantId, LockMode::Update);
                    $privateFx->db->execute(
                        'INSERT INTO ' . $privateFx->db->table('tenants') . " (id, name, serving_state, isolation_kind) VALUES (?, ?, 'ready', 'shared_catalog_readonly')",
                        [$catalogTenantId->value, 'catalog-' . $catalogTenantId->value],
                    );
                    $privateFx->db->execute(
                        'INSERT INTO ' . $privateFx->db->table('knowledge_bases') .
                        " (tenant_id, id, name, policy_ref, coverage_policy, default_profile) VALUES (?, ?, 'Shared Catalog', 'owner:catalog', '{}'::jsonb, 'postgres-fts-simple-v1')",
                        [$catalogTenantId->value, $catalogKbId->value],
                    );
                    $privateFx->db->execute(
                        'INSERT INTO ' . $privateFx->db->table('publication_snapshots') .
                        ' (tenant_id, id, kb_id, manifest_digest, created_at, sealed) VALUES (?, ?, ?, ?, ?, true)',
                        [$catalogTenantId->value, $snapshotId->value, $catalogKbId->value, $manifestDigest->value, $privateFx->clock->now()->value],
                    );
                });

                $privateFx->tx->run(function () use (
                    $privateFx,
                    $catalogTenant2Id,
                    $catalogKb2Id,
                    $snapshot2Id,
                    $manifest2Digest,
                ): void {
                    $privateFx->tx->lockTenant($catalogTenant2Id, LockMode::Update);
                    $privateFx->db->execute(
                        'INSERT INTO ' . $privateFx->db->table('tenants') . " (id, name, serving_state, isolation_kind) VALUES (?, ?, 'ready', 'shared_catalog_readonly')",
                        [$catalogTenant2Id->value, 'catalog-' . $catalogTenant2Id->value],
                    );
                    $privateFx->db->execute(
                        'INSERT INTO ' . $privateFx->db->table('knowledge_bases') .
                        " (tenant_id, id, name, policy_ref, coverage_policy, default_profile) VALUES (?, ?, 'Second Catalog', 'owner:catalog-2', '{}'::jsonb, 'postgres-fts-simple-v1')",
                        [$catalogTenant2Id->value, $catalogKb2Id->value],
                    );
                    $privateFx->db->execute(
                        'INSERT INTO ' . $privateFx->db->table('publication_snapshots') .
                        ' (tenant_id, id, kb_id, manifest_digest, created_at, sealed) VALUES (?, ?, ?, ?, ?, true)',
                        [$catalogTenant2Id->value, $snapshot2Id->value, $catalogKb2Id->value, $manifest2Digest->value, $privateFx->clock->now()->value],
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

                $snapshot2Ref = new SnapshotRef($catalogTenant2Id, $catalogKb2Id, $snapshot2Id, $manifest2Digest);
                $mount2Id = new Ulid(CatalogFixture::id(902));
                $sharedMount2 = new CatalogMountRef(
                    mountId: $mount2Id,
                    tenantId: $scope->tenantId,
                    catalogTenantId: $catalogTenant2Id,
                    snapshotRef: $snapshot2Ref,
                    maxDisclosureMode: DisclosureMode::DerivedOnly,
                    sealed: true,
                    mountGrantDigest: CatalogMountRef::grantDigest($mount2Id, $scope->tenantId, $catalogTenant2Id, $snapshot2Ref, DisclosureMode::DerivedOnly),
                    privateTenant: false,
                );

                $store = new PdoCatalogMountStore($privateFx->db, $privateFx->tx, $privateFx->clock, $privateFx->ids);
                $receipt = $privateFx->owner->decide($scope, new ResourceRef($scope->tenantId, 'knowledge_base', $scope->kbId), Operation::CatalogMount);
                $store->mount($scope, $sharedMount, $receipt);
                $store->mount($scope, $sharedMount2, $receipt);

                $privateConn = new Connection($privateFx->db->pdo, $privateFx->db->schema);
                $sharedConn = new Connection($sharedFx->db->pdo, $sharedFx->db->schema);
                $routedConn2 = new Connection($sharedFx->db->pdo, $sharedFx->db->schema);
                $resolver = new PdoCatalogMountResolver(
                    $store,
                    $sharedConn,
                    $privateConn,
                    [$catalogTenant2Id->value => $routedConn2],
                );

                $active = $resolver->activeMountsForTenant($scope->tenantId);
                self::assertCount(2, $active);
                self::assertSame($mountId->value, $active[0]->mountId->value);
                self::assertSame($sharedMount->mountId->value, $resolver->resolveMount($scope->tenantId, $mountId)?->mountId->value);

                $resolvedShared = $resolver->resolveCatalogConnection($scope->tenantId, $sharedMount);
                self::assertInstanceOf(CatalogConnection::class, $resolvedShared);
                self::assertSame($sharedConn->pdo, $resolvedShared->pdo);
                self::assertSame($sharedConn->schema, $resolvedShared->schema);
                self::assertSame($sharedDbName, (string) $resolvedShared->pdo->query('SELECT current_database()')->fetchColumn());

                $resolvedPerCatalog = $resolver->resolveCatalogConnection($scope->tenantId, $sharedMount2);
                self::assertInstanceOf(CatalogConnection::class, $resolvedPerCatalog);
                self::assertSame($routedConn2->pdo, $resolvedPerCatalog->pdo);
                self::assertSame($routedConn2->schema, $resolvedPerCatalog->schema);

                $otherTenant = new TenantId(CatalogFixture::id(99));
                self::assertSame([], $resolver->activeMountsForTenant($otherTenant));
                self::assertNull($resolver->resolveMount($otherTenant, $mountId));

                $ownSnapshotRef = new SnapshotRef(
                    $scope->tenantId,
                    new KbId(CatalogFixture::id(104)),
                    new SnapshotId(CatalogFixture::id(204)),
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

                // Cached stale/tampered mount ref fails closed against live store.
                $staleCatalogSnapshotRef = new SnapshotRef(
                    $catalogTenantId,
                    $catalogKbId,
                    new SnapshotId(CatalogFixture::id(299)),
                    $manifestDigest,
                );
                $tamperedMount = new CatalogMountRef(
                    mountId: $mountId,
                    tenantId: $scope->tenantId,
                    catalogTenantId: $catalogTenantId,
                    snapshotRef: $staleCatalogSnapshotRef,
                    maxDisclosureMode: DisclosureMode::DerivedOnly,
                    sealed: true,
                    mountGrantDigest: CatalogMountRef::grantDigest($mountId, $scope->tenantId, $catalogTenantId, $staleCatalogSnapshotRef, DisclosureMode::DerivedOnly),
                    privateTenant: false,
                );
                try {
                    $resolver->resolveCatalogConnection($scope->tenantId, $tamperedMount);
                    self::fail('Expected catalog_mount_denied for mismatched mount metadata');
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
                try {
                    $resolver->resolveCatalogConnection($scope->tenantId, $ownPrivateMount);
                    self::fail('Expected catalog_mount_denied for an unregistered private mount');
                } catch (DomainFailure $e) {
                    self::assertSame(Outcome::Denied, $e->outcome);
                    self::assertSame('catalog_mount_denied', $e->errorCode);
                }

                // Revoking the shared mount invalidates previously held CatalogMountRef handles.
                $store->revokeMount($scope, $mountId);
                try {
                    $resolver->resolveCatalogConnection($scope->tenantId, $sharedMount);
                    self::fail('Expected catalog_mount_denied after mount revocation');
                } catch (DomainFailure $e) {
                    self::assertSame(Outcome::Denied, $e->outcome);
                    self::assertSame('catalog_mount_denied', $e->errorCode);
                }
            }, $catalogDsn);
        });
    }

    private function resolveDistinctCatalogDsn(CatalogFixture $primary): string
    {
        $explicit = getenv('TEST_PG_CATALOG_DSN');
        if (is_string($explicit) && $explicit !== '') {
            return $explicit;
        }

        $baseDsn = getenv('TEST_PG_DSN') ?: 'pgsql:host=127.0.0.1;port=55432;dbname=knowkit_test';
        $derived = preg_replace('/dbname=([a-zA-Z0-9_]+)_test\b/', 'dbname=$1_catalog_test', $baseDsn);
        if (!is_string($derived) || $derived === $baseDsn) {
            throw new \RuntimeException('TEST_PG_CATALOG_DSN or disposable *_test primary DSN required for 2-DB isolation test');
        }

        $user = getenv('TEST_PG_USER') ?: 'knowkit_test';
        $password = getenv('TEST_PG_PASSWORD') ?: null;
        try {
            new \PDO($derived, $user, $password);
            return $derived;
        } catch (\PDOException $e) {
            if (preg_match('/dbname=([a-zA-Z0-9_]+_catalog_test)\b/', $derived, $m) === 1
                && (str_contains($e->getMessage(), 'does not exist') || $e->getCode() === '3D000')) {
                $dbName = $m[1];
                $primary->db->pdo->exec('CREATE DATABASE "' . $dbName . '"');
                return $derived;
            }
            throw $e;
        }
    }
}
