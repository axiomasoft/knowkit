<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Catalog;

use KnowKit\Adapter\Postgres\Support\{PgTime, SqlRow};
use KnowKit\Domain\{BlobRef, CatalogMetadata, Collection, CollectionId, CoveragePolicy, Decimal, KbId, KnowledgeBase, ProfileId, SnapshotId, Source, SourceDigest, SourceId, SourceLifecycleState, SourceMembership, SourceVersion, SourceVersionId, SourceVersionRef, TenantId, Uint64};

/** Pure row-to-Domain hydrators for PostgreSQL catalog tables. */
final class CatalogRowHydrator
{
    /** @param array<string, mixed> $r */
    public static function kb(array $r): KnowledgeBase
    {
        $c = SqlRow::json($r, 'coverage_policy');
        return new KnowledgeBase(
            new TenantId(SqlRow::str($r, 'tenant_id')),
            new KbId(SqlRow::str($r, 'id')),
            new Decimal(SqlRow::str($r, 'kb_policy_epoch')),
            $r['active_snapshot_id'] === null ? null : new SnapshotId((string) $r['active_snapshot_id']),
            new Decimal(SqlRow::str($r, 'pointer_version')),
            SqlRow::str($r, 'name'),
            new Decimal(SqlRow::str($r, 'revision')),
            SqlRow::str($r, 'policy_ref'),
            new ProfileId(SqlRow::str($r, 'default_profile')),
            new CoveragePolicy((bool) $c->get('allowPartial'), $c->get('requiredFeatures')),
        );
    }

    /** @param array<string, mixed> $r */
    public static function source(array $r): Source
    {
        return new Source(
            new TenantId(SqlRow::str($r, 'tenant_id')),
            new SourceId(SqlRow::str($r, 'id')),
            SourceLifecycleState::from(SqlRow::str($r, 'lifecycle_state')),
            new Decimal(SqlRow::str($r, 'lifecycle_epoch')),
            new Decimal(SqlRow::str($r, 'source_policy_epoch')),
            SqlRow::bool($r, 'retention_hold'),
            SqlRow::str($r, 'owner_ref'),
            SqlRow::str($r, 'origin'),
        );
    }

    /** @param array<string, mixed> $r */
    public static function collection(array $r): Collection
    {
        return new Collection(
            new TenantId(SqlRow::str($r, 'tenant_id')),
            new KbId(SqlRow::str($r, 'kb_id')),
            new CollectionId(SqlRow::str($r, 'id')),
            $r['parent_id'] === null ? null : new CollectionId((string) $r['parent_id']),
            new Decimal(SqlRow::str($r, 'revision')),
            new CatalogMetadata(SqlRow::json($r, 'metadata')),
        );
    }

    /** @param array<string, mixed> $r */
    public static function membership(array $r): SourceMembership
    {
        return new SourceMembership(
            new TenantId(SqlRow::str($r, 'tenant_id')),
            new KbId(SqlRow::str($r, 'kb_id')),
            $r['collection_id'] === null ? null : new CollectionId((string) $r['collection_id']),
            new SourceId(SqlRow::str($r, 'source_id')),
            new Decimal(SqlRow::str($r, 'revision')),
            new CatalogMetadata(SqlRow::json($r, 'metadata')),
        );
    }

    /** @param array<string, mixed> $r */
    public static function sourceVersion(array $r): SourceVersion
    {
        $t = new TenantId(SqlRow::str($r, 'tenant_id'));
        $s = new SourceId(SqlRow::str($r, 'source_id'));
        $digest = new SourceDigest(SqlRow::str($r, 'source_digest'));
        return new SourceVersion(
            new SourceVersionRef($t, $s, new SourceVersionId(SqlRow::str($r, 'id')), $digest),
            new BlobRef($t, $s, $digest, new Uint64(SqlRow::str($r, 'byte_length')), SqlRow::str($r, 'storage_id'), SqlRow::str($r, 'object_version'), SqlRow::str($r, 'owner_kind')),
            SqlRow::str($r, 'media_type'),
            SqlRow::str($r, 'rights_ref'),
            PgTime::instant(SqlRow::str($r, 'created_at')),
        );
    }
}
