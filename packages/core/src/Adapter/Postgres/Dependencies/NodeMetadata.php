<?php
declare(strict_types=1);
namespace KnowKit\Adapter\Postgres\Dependencies;

use KnowKit\Adapter\Postgres\Catalog\{Connection, PdoCatalogTransaction};
use KnowKit\Domain\{DomainFailure, Outcome, ResourceRef, TenantId};
use KnowKit\Domain\Contract\{JsonObject, StrictJson};

/** Exact catalog identities, without lifecycle filtering or payload I/O. */
final readonly class NodeMetadata
{
    public function __construct(private Connection $db, private PdoCatalogTransaction $tx)
    { if ($db!==$tx->db) { throw new \InvalidArgumentException('Shared transaction required'); } }

    public static function key(ResourceRef $ref): string
    {
        return $ref->kind . ':' . $ref->id->value;
    }

    /** @return array{source:string,version:?string,identity:JsonObject} */
    public function resolve(ResourceRef $ref): array
    {
        $this->tx->requireTenant($ref->tenantId);
        $t = $ref->tenantId->value;
        $id = $ref->id->value;
        if ($ref->kind === 'source') {
            $r = $this->db->row('SELECT id FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?', [$t, $id]);
            if ($r === null) { self::missing(); }
            return self::hydrateSource($t, $id);
        }
        if ($ref->kind === 'resource') {
            $r = $this->db->row('SELECT id,source_id,digest,state FROM ' . $this->db->table('resource_ledger') . ' WHERE tenant_id=? AND id=?', [$t, $id]);
            if ($r === null) { self::missing(); }
            return self::hydrateResource($t, $r);
        }
        if ($ref->kind === 'directive_artifact') {
            $r = $this->db->row('SELECT id,derived_from,artifact_digest FROM ' . $this->db->table('directive_artifacts') . ' WHERE tenant_id=? AND id=?', [$t, $id]);
            if ($r === null) { self::missing(); }
            return self::hydrateDirectiveArtifact($t, $r);
        }
        if ($ref->kind === 'resolution_manifest') {
            $r = $this->db->row(
                'SELECT rm.id,sv.source_id,dr.source_version_id,rm.manifest_digest FROM ' . $this->db->table('resolution_manifests')
                . ' rm JOIN ' . $this->db->table('document_revisions') . ' dr ON dr.tenant_id=rm.tenant_id AND dr.id=rm.document_revision_id JOIN '
                . $this->db->table('source_versions') . ' sv ON sv.tenant_id=dr.tenant_id AND sv.id=dr.source_version_id WHERE rm.tenant_id=? AND rm.id=?',
                [$t, $id],
            );
            if ($r === null) { self::missing(); }
            return self::hydrateResolutionManifest($t, $r);
        }
        if ($ref->kind === 'chunk') {
            $r = $this->db->row(
                'SELECT c.id,c.chunk_set_id,c.content_digest,dr.id AS revision_id,dr.source_version_id,dr.ir_digest,'
                . 'dr.parser_name,dr.parser_version,dr.profile_digest,sv.source_id,sv.source_digest FROM ' . $this->db->table('chunks')
                . ' c JOIN ' . $this->db->table('chunk_sets') . ' cs ON cs.tenant_id=c.tenant_id AND cs.id=c.chunk_set_id JOIN '
                . $this->db->table('document_revisions') . ' dr ON dr.tenant_id=cs.tenant_id AND dr.id=cs.revision_id JOIN '
                . $this->db->table('source_versions') . ' sv ON sv.tenant_id=dr.tenant_id AND sv.id=dr.source_version_id WHERE c.tenant_id=? AND c.id=?',
                [$t, $id],
            );
            if ($r === null) { self::missing(); }
            return self::hydrateChunk($t, $r);
        }
        if ($ref->kind === 'document_revision') {
            $r = $this->db->row(
                'SELECT dr.id AS revision_id,dr.source_version_id,dr.ir_digest,dr.parser_name,dr.parser_version,dr.profile_digest,'
                . 'sv.source_id,sv.source_digest FROM ' . $this->db->table('document_revisions') . ' dr JOIN '
                . $this->db->table('source_versions') . ' sv ON sv.tenant_id=dr.tenant_id AND sv.id=dr.source_version_id WHERE dr.tenant_id=? AND dr.id=?',
                [$t, $id],
            );
            if ($r === null) { self::missing(); }
            return self::hydrateDocumentRevision($t, $r);
        }
        if ($ref->kind === 'source_version') {
            $r = $this->db->row('SELECT id,source_id,source_digest FROM ' . $this->db->table('source_versions') . ' WHERE tenant_id=? AND id=?', [$t, $id]);
            if ($r === null) { self::missing(); }
            return self::hydrateSourceVersion($t, $r);
        }
        throw new DomainFailure(Outcome::Incompatible, 'unsupported_node_kind');
    }

    /**
     * Batch-resolves node identities with one query per distinct kind.
     *
     * @param list<ResourceRef> $refs
     * @return array<string, array{source:string,version:?string,identity:JsonObject}> Keyed by NodeMetadata::key($ref)
     */
    public function resolveMany(TenantId $tenant, array $refs): array
    {
        $this->tx->requireTenant($tenant);
        if ($refs === []) {
            return [];
        }
        if (count($refs) === 1) {
            if (!$refs[0]->tenantId->equals($tenant)) {
                throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
            }
            return [self::key($refs[0]) => $this->resolve($refs[0])];
        }
        $byKind = [];
        foreach ($refs as $ref) {
            if (!$ref->tenantId->equals($tenant)) {
                throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
            }
            if (!in_array($ref->kind, ['source', 'resource', 'directive_artifact', 'resolution_manifest', 'chunk', 'document_revision', 'source_version'], true)) {
                throw new DomainFailure(Outcome::Incompatible, 'unsupported_node_kind');
            }
            $byKind[$ref->kind][$ref->id->value] = true;
        }
        $t = $tenant->value;
        $raw = [];
        foreach ($byKind as $kind => $idSet) {
            $jsonIds = json_encode(array_keys($idSet), JSON_THROW_ON_ERROR);
            $sql = match ($kind) {
                'source' => 'SELECT id FROM ' . $this->db->table('sources')
                    . ' WHERE tenant_id=? AND id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))',
                'resource' => 'SELECT id,source_id,digest,state FROM ' . $this->db->table('resource_ledger')
                    . ' WHERE tenant_id=? AND id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))',
                'directive_artifact' => 'SELECT id,derived_from,artifact_digest FROM ' . $this->db->table('directive_artifacts')
                    . ' WHERE tenant_id=? AND id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))',
                'resolution_manifest' => 'SELECT rm.id,sv.source_id,dr.source_version_id,rm.manifest_digest FROM '
                    . $this->db->table('resolution_manifests') . ' rm JOIN ' . $this->db->table('document_revisions')
                    . ' dr ON dr.tenant_id=rm.tenant_id AND dr.id=rm.document_revision_id JOIN '
                    . $this->db->table('source_versions') . ' sv ON sv.tenant_id=dr.tenant_id AND sv.id=dr.source_version_id'
                    . ' WHERE rm.tenant_id=? AND rm.id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))',
                'chunk' => 'SELECT c.id,c.chunk_set_id,c.content_digest,dr.id AS revision_id,dr.source_version_id,dr.ir_digest,'
                    . 'dr.parser_name,dr.parser_version,dr.profile_digest,sv.source_id,sv.source_digest FROM '
                    . $this->db->table('chunks') . ' c JOIN ' . $this->db->table('chunk_sets')
                    . ' cs ON cs.tenant_id=c.tenant_id AND cs.id=c.chunk_set_id JOIN ' . $this->db->table('document_revisions')
                    . ' dr ON dr.tenant_id=cs.tenant_id AND dr.id=cs.revision_id JOIN ' . $this->db->table('source_versions')
                    . ' sv ON sv.tenant_id=dr.tenant_id AND sv.id=dr.source_version_id'
                    . ' WHERE c.tenant_id=? AND c.id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))',
                'document_revision' => 'SELECT dr.id AS id,dr.id AS revision_id,dr.source_version_id,dr.ir_digest,dr.parser_name,'
                    . 'dr.parser_version,dr.profile_digest,sv.source_id,sv.source_digest FROM '
                    . $this->db->table('document_revisions') . ' dr JOIN ' . $this->db->table('source_versions')
                    . ' sv ON sv.tenant_id=dr.tenant_id AND sv.id=dr.source_version_id'
                    . ' WHERE dr.tenant_id=? AND dr.id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))',
                'source_version' => 'SELECT id,source_id,source_digest FROM ' . $this->db->table('source_versions')
                    . ' WHERE tenant_id=? AND id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))',
            };
            $stmt = $this->db->execute($sql, [$t, $jsonIds]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $raw[$kind . ':' . (string) $row['id']] = $row;
            }
            $stmt->closeCursor();
        }
        $resolved = [];
        foreach ($refs as $ref) {
            $key = self::key($ref);
            if (isset($resolved[$key])) {
                continue;
            }
            $row = $raw[$key] ?? null;
            if ($row === null) {
                self::missing();
            }
            $resolved[$key] = match ($ref->kind) {
                'source' => self::hydrateSource($t, $ref->id->value),
                'resource' => self::hydrateResource($t, $row),
                'directive_artifact' => self::hydrateDirectiveArtifact($t, $row),
                'resolution_manifest' => self::hydrateResolutionManifest($t, $row),
                'chunk' => self::hydrateChunk($t, $row),
                'document_revision' => self::hydrateDocumentRevision($t, $row),
                'source_version' => self::hydrateSourceVersion($t, $row),
                default => throw new DomainFailure(Outcome::Incompatible, 'unsupported_node_kind'),
            };
        }

        return $resolved;
    }

    /** @return array{source:string,version:?string,identity:JsonObject} */
    private static function hydrateSource(string $tenant, string $id): array
    {
        return ['source' => $id, 'version' => null, 'identity' => new JsonObject(['tenantId' => $tenant, 'sourceId' => $id])];
    }

    /**
     * @param array<string, mixed> $r
     * @return array{source:string,version:?string,identity:JsonObject}
     */
    private static function hydrateResource(string $tenant, array $r): array
    {
        if ($r['state'] !== 'accepted') {
            throw new DomainFailure(Outcome::Incompatible, 'resource_not_accepted');
        }
        return [
            'source' => (string) $r['source_id'],
            'version' => null,
            'identity' => new JsonObject([
                'tenantId' => $tenant,
                'sourceId' => (string) $r['source_id'],
                'resourceId' => (string) $r['id'],
                'contentDigest' => (string) $r['digest'],
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array{source:string,version:?string,identity:JsonObject}
     */
    private static function hydrateDirectiveArtifact(string $tenant, array $r): array
    {
        $derivedFrom = StrictJson::decode((string) $r['derived_from']);
        if (!is_array($derivedFrom) || $derivedFrom === [] || !$derivedFrom[0] instanceof JsonObject) {
            self::missing();
        }
        return [
            'source' => (string) $derivedFrom[0]->get('sourceId'),
            'version' => null,
            'identity' => new JsonObject([
                'tenantId' => $tenant,
                'directiveId' => (string) $r['id'],
                'artifactDigest' => (string) $r['artifact_digest'],
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array{source:string,version:?string,identity:JsonObject}
     */
    private static function hydrateResolutionManifest(string $tenant, array $r): array
    {
        return [
            'source' => (string) $r['source_id'],
            'version' => (string) $r['source_version_id'],
            'identity' => new JsonObject([
                'tenantId' => $tenant,
                'manifestId' => (string) $r['id'],
                'manifestDigest' => (string) $r['manifest_digest'],
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array{source:string,version:?string,identity:JsonObject}
     */
    private static function hydrateSourceVersion(string $tenant, array $r): array
    {
        $version = (string) $r['id'];
        return [
            'source' => (string) $r['source_id'],
            'version' => $version,
            'identity' => new JsonObject([
                'tenantId' => $tenant,
                'sourceId' => (string) $r['source_id'],
                'sourceVersionId' => $version,
                'sourceDigest' => (string) $r['source_digest'],
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array{source:string,version:?string,identity:JsonObject}
     */
    private static function hydrateDocumentRevision(string $tenant, array $r): array
    {
        $version = (string) $r['source_version_id'];
        return [
            'source' => (string) $r['source_id'],
            'version' => $version,
            'identity' => new JsonObject([
                'tenantId' => $tenant,
                'sourceId' => (string) $r['source_id'],
                'sourceVersionId' => $version,
                'sourceDigest' => (string) $r['source_digest'],
                'documentRevisionId' => (string) $r['revision_id'],
                'irDigest' => (string) $r['ir_digest'],
                'parserSignature' => new JsonObject([
                    'name' => (string) $r['parser_name'],
                    'version' => (string) $r['parser_version'],
                    'profileDigest' => (string) $r['profile_digest'],
                ]),
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array{source:string,version:?string,identity:JsonObject}
     */
    private static function hydrateChunk(string $tenant, array $r): array
    {
        $version = (string) $r['source_version_id'];
        return [
            'source' => (string) $r['source_id'],
            'version' => $version,
            'identity' => new JsonObject([
                'tenantId' => $tenant,
                'sourceId' => (string) $r['source_id'],
                'sourceVersionId' => $version,
                'sourceDigest' => (string) $r['source_digest'],
                'documentRevisionId' => (string) $r['revision_id'],
                'irDigest' => (string) $r['ir_digest'],
                'parserSignature' => new JsonObject([
                    'name' => (string) $r['parser_name'],
                    'version' => (string) $r['parser_version'],
                    'profileDigest' => (string) $r['profile_digest'],
                ]),
                'chunkSetId' => (string) $r['chunk_set_id'],
                'chunkId' => (string) $r['id'],
                'chunkDigest' => (string) $r['content_digest'],
            ]),
        ];
    }

    private static function missing(): never { throw new DomainFailure(Outcome::Incompatible, 'required_parent_missing'); }
}
