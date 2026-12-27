<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Catalog;

use KnowKit\Adapter\Postgres\Support\PdoRowInserter;
use KnowKit\Domain\{BlobRef, ChunkSet, Collection, Decimal, DocumentRevisionRef, DomainEvent, DomainFailure, Fingerprint, Generation, KnowledgeBase, Membership, Operation, Outcome, ProfileId, PublicationSnapshot, Source, SourceLifecycleState, SourceVersion, Tenant, TenantId, Ulid};
use KnowKit\Domain\Contract\{HashDomain, Jcs, JsonObject};
use KnowKit\Port\{CatalogSeedRepository, Clock, IdGenerator, Outbox};

/** Internal low-level immutable seed/identity writer backing PdoCatalogRepository. */
final readonly class PdoCatalogSeedWriter implements CatalogSeedRepository
{
    private PdoRowInserter $inserter;

    /**
     * @param \Closure(TenantId,string,Ulid,Decimal,string,JsonObject):DomainEvent $createEvent local, offline event assembly only
     */
    public function __construct(
        private Connection $db,
        private PdoCatalogTransaction $transaction,
        private PdoCatalogQueries $queries,
        private Clock $clock,
        private IdGenerator $ids,
        private \Closure $createEvent,
        private Outbox $outbox,
    ) {
        $this->inserter = new PdoRowInserter($db);
    }

    public function insertTenant(TenantId $tenantId, Tenant $tenant): void
    {
        $this->scope($tenantId, $tenant->tenantId);
        $this->transaction->requireTenant($tenantId, true);
        $this->inserter->insertOnce(
            'tenants',
            ['id' => $tenantId->value, 'name' => $tenantId->value, 'serving_state' => $tenant->servingState],
            ['id' => $tenantId->value],
        );
    }

    public function insertKb(TenantId $tenantId, KnowledgeBase $kb): void
    {
        $this->scope($tenantId, $kb->tenantId);
        $this->transaction->requireTenant($tenantId, true);
        $this->inserter->insertOnce(
            'knowledge_bases',
            [
                'tenant_id' => $tenantId->value,
                'id' => $kb->kbId->value,
                'name' => $kb->name,
                'revision' => $kb->revision->value,
                'policy_ref' => $kb->policyRef,
                'active_snapshot_id' => $kb->activeSnapshotId?->value,
                'pointer_version' => $kb->pointerVersion->value,
                'kb_policy_epoch' => $kb->policyEpoch->value,
                'coverage_policy' => Jcs::canonicalize(new JsonObject([
                    'allowPartial' => $kb->coveragePolicy->allowPartial,
                    'requiredFeatures' => $kb->coveragePolicy->requiredFeatures,
                ])),
                'default_profile' => $kb->defaultRetrievalProfile->value,
            ],
            ['tenant_id' => $tenantId->value, 'id' => $kb->kbId->value],
            ['coverage_policy'],
        );
    }

    public function insertCollection(TenantId $tenantId, Collection $collection): void
    {
        $this->scope($tenantId, $collection->tenantId);
        $this->transaction->requireTenant($tenantId, true);
        $ancestors = [];
        if ($collection->parentId !== null) {
            $stmt = $this->db->execute(
                'WITH RECURSIVE anc AS ('
                . ' SELECT c.*, 1 AS depth, ARRAY[c.id::text] AS path'
                . ' FROM ' . $this->db->table('collections') . ' c'
                . ' WHERE c.tenant_id=? AND c.kb_id=? AND c.id=?'
                . ' UNION ALL'
                . ' SELECT p.*, a.depth + 1, a.path || p.id::text'
                . ' FROM ' . $this->db->table('collections') . ' p'
                . ' JOIN anc a ON p.tenant_id=? AND p.kb_id=? AND p.id=a.parent_id'
                . ' WHERE NOT (p.id::text = ANY(a.path)) AND a.depth < 1024'
                . ') SELECT * FROM anc ORDER BY depth',
                [$tenantId->value, $collection->kbId->value, $collection->parentId->value, $tenantId->value, $collection->kbId->value],
            );
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if ($rows === []) {
                self::fail('collection_parent_missing');
            }
            $seen = [];
            foreach ($rows as $row) {
                $model = CatalogRowHydrator::collection($row);
                $seen[$model->collectionId->value] = true;
                $ancestors[] = $model;
            }
            $last = end($ancestors);
            if ($last->parentId !== null) {
                if (isset($seen[$last->parentId->value])) {
                    self::fail('collection_cycle');
                }
                if ($this->queries->getCollection($tenantId, $collection->kbId, $last->parentId) === null) {
                    self::fail('collection_parent_missing');
                }
                self::fail('limit_exceeded');
            }
        }
        $collection->assertAncestry($ancestors);
        $this->inserter->insertOnce(
            'collections',
            [
                'tenant_id' => $tenantId->value,
                'id' => $collection->collectionId->value,
                'kb_id' => $collection->kbId->value,
                'parent_id' => $collection->parentId?->value,
                'name' => $collection->collectionId->value,
                'revision' => $collection->revision->value,
                'metadata' => Jcs::canonicalize($collection->metadata->toWire()),
            ],
            ['tenant_id' => $tenantId->value, 'id' => $collection->collectionId->value],
            ['metadata'],
        );
    }

    public function insertSource(TenantId $tenantId, Source $source): void
    {
        $this->scope($tenantId, $source->tenantId);
        $this->transaction->requireTenant($tenantId, true);
        if ($source->lifecycleState !== SourceLifecycleState::Active) {
            self::fail('registration_requires_active');
        }
        $inserted = $this->inserter->insertOnce(
            'sources',
            [
                'tenant_id' => $tenantId->value,
                'id' => $source->sourceId->value,
                'owner_ref' => $source->ownerRef,
                'origin' => $source->origin,
                'lifecycle_state' => $source->lifecycleState->value,
                'lifecycle_epoch' => $source->lifecycleEpoch->value,
                'source_policy_epoch' => $source->sourcePolicyEpoch->value,
                'retention_hold' => $source->retentionHold,
            ],
            ['tenant_id' => $tenantId->value, 'id' => $source->sourceId->value],
        );
        if ($inserted) {
            $this->outbox->append(($this->createEvent)(
                $tenantId,
                'source',
                $source->sourceId,
                new Decimal('0'),
                'source.registered',
                new JsonObject([
                    'sourceId' => $source->sourceId->value,
                    'lifecycleState' => $source->lifecycleState->value,
                    'lifecycleEpoch' => $source->lifecycleEpoch->value,
                    'sourcePolicyEpoch' => $source->sourcePolicyEpoch->value,
                    'retentionHold' => $source->retentionHold,
                ]),
            ));
        }
    }

    public function insertMembership(TenantId $tenantId, Membership $membership): void
    {
        $this->scope($tenantId, $membership->tenantId);
        $this->transaction->requireTenant($tenantId, true);
        $identity = [
            'tenant_id' => $tenantId->value,
            'source_id' => $membership->sourceId->value,
            'kb_id' => $membership->kbId->value,
            'collection_id' => $membership->collectionId?->value,
        ];
        $existing = $this->db->row(
            'SELECT id FROM ' . $this->db->table('source_memberships') . ' WHERE tenant_id=? AND source_id=? AND kb_id=? AND collection_id IS NOT DISTINCT FROM ?',
            array_values($identity),
        );
        $this->inserter->insertOnce(
            'source_memberships',
            [
                'id' => $existing['id'] ?? $this->ids->next()->value,
                ...$identity,
                'revision' => $membership->revision->value,
                'metadata' => Jcs::canonicalize($membership->metadata->toWire()),
            ],
            $identity,
            ['metadata'],
        );
    }

    public function insertSourceVersion(TenantId $tenantId, SourceVersion $version, ?Fingerprint $requestFingerprint = null): void
    {
        $this->scope($tenantId, $version->ref->tenantId);
        $this->transaction->requireTenant($tenantId, true);
        $w = $version->ref->toWire();
        $requestFingerprint ??= new Fingerprint(HashDomain::IdempotencyRequest->digest(new JsonObject([
            'operation' => Operation::SourceVersionAdd->value,
            'businessFields' => $w->with('mime', $version->mime)->with('rightsRef', $version->rightsRef),
            'expectedRevision' => null,
            'expectedEpoch' => null,
        ])));
        $values = [
            'tenant_id' => $tenantId->value,
            'id' => $version->ref->sourceVersionId->value,
            'source_id' => $version->ref->sourceId->value,
            'blob_resource_id' => $this->blobResource($version->blob),
            'source_digest' => $version->ref->sourceDigest->value,
            'byte_length' => $version->blob->byteLength->value,
            'media_type' => $version->mime,
            'rights_ref' => $version->rightsRef,
            'idempotency_fingerprint' => $requestFingerprint->value,
            'created_at' => $version->createdAt->value,
        ];
        // Compare instants canonically before the generic insert comparison (PostgreSQL renders UTC differently).
        $old = $this->queries->getSourceVersion($tenantId, $version->ref->sourceVersionId);
        if ($old !== null) {
            if (
                Jcs::canonicalize($old->ref->toWire()) !== Jcs::canonicalize($w)
                || !$old->blob->equals($version->blob)
                || $old->mime !== $version->mime
                || $old->rightsRef !== $version->rightsRef
                || $old->createdAt->compare($version->createdAt) !== 0
            ) {
                self::fail();
            }
            return;
        }
        $this->inserter->insertOnce('source_versions', $values, ['tenant_id' => $tenantId->value, 'id' => $version->ref->sourceVersionId->value], [], ['created_at']);
        $this->db->execute(
            'INSERT INTO ' . $this->db->table('source_version_state') . '(tenant_id,id,usability) VALUES (?,?,\'usable\')',
            [$tenantId->value, $version->ref->sourceVersionId->value],
        );
        $this->outbox->append(($this->createEvent)(
            $tenantId,
            'source_version',
            $version->ref->sourceVersionId,
            new Decimal('0'),
            'source_version.accepted',
            $w->without('tenantId'),
        ));
    }

    /** Ingestion supplies validated metadata; an exact ref alone cannot invent IR resources/coverage. */
    public function insertDocumentRevision(TenantId $tenantId, DocumentRevisionRef $revision, ?RevisionMetadata $metadata = null): void
    {
        $this->scope($tenantId, $revision->sourceRef->tenantId);
        $this->transaction->requireTenant($tenantId, true);
        if ($metadata === null) {
            self::fail('revision_metadata_required');
        }
        $source = $this->queries->getSourceVersion($tenantId, $revision->sourceRef->sourceVersionId);
        if ($source === null || Jcs::canonicalize($source->ref->toWire()) !== Jcs::canonicalize($revision->sourceRef->toWire())) {
            self::fail();
        }
        $resource = $this->db->row(
            'SELECT id FROM ' . $this->db->table('resource_ledger') . ' WHERE tenant_id=? AND source_id=? AND id=? AND digest=? AND state=\'accepted\'',
            [$tenantId->value, $revision->sourceRef->sourceId->value, $metadata->irResourceId->value, $revision->irDigest->value],
        );
        if ($resource === null) {
            self::fail('ir_resource_required');
        }
        $inserted = $this->inserter->insertOnce(
            'document_revisions',
            [
                'tenant_id' => $tenantId->value,
                'id' => $revision->documentRevisionId->value,
                'source_version_id' => $revision->sourceRef->sourceVersionId->value,
                'parser_name' => $revision->parserSignature->name,
                'parser_version' => $revision->parserSignature->version,
                'profile_digest' => $revision->parserSignature->profileDigest->value,
                'ir_schema' => $metadata->irSchema,
                'ir_digest' => $revision->irDigest->value,
                'ir_resource_id' => $metadata->irResourceId->value,
                'coverage_state' => $metadata->coverage->toWire()->get('state'),
                'coverage_json' => Jcs::canonicalize($metadata->coverage->toWire()),
                'created_at' => $metadata->createdAt->value,
            ],
            ['tenant_id' => $tenantId->value, 'id' => $revision->documentRevisionId->value],
            ['coverage_json'],
            ['created_at'],
        );
        if ($inserted) {
            $this->outbox->append(($this->createEvent)(
                $tenantId,
                'document_revision',
                $revision->documentRevisionId,
                new Decimal('0'),
                'document_revision.accepted',
                $revision->toWire()->without('tenantId'),
            ));
        }
    }

    public function insertChunkSet(TenantId $tenantId, ChunkSet $chunkSet, ?ChunkSetMetadata $metadata = null): void
    {
        $this->scope($tenantId, $chunkSet->revisionRef->sourceRef->tenantId);
        $this->transaction->requireTenant($tenantId, true);
        if ($metadata === null || count($metadata->chunks) !== count($chunkSet->chunks)) {
            self::fail('chunk_metadata_required');
        }
        $revision = $chunkSet->revisionRef;
        $found = $this->db->row(
            'SELECT r.id FROM ' . $this->db->table('document_revisions') . ' r JOIN ' . $this->db->table('source_versions') .
            ' v ON v.tenant_id=r.tenant_id AND v.id=r.source_version_id WHERE r.tenant_id=? AND r.id=? AND r.ir_digest=? AND r.parser_name=? AND r.parser_version=?
            AND r.profile_digest=? AND v.id=? AND v.source_id=? AND v.source_digest=?',
            [
                $tenantId->value,
                $revision->documentRevisionId->value,
                $revision->irDigest->value,
                $revision->parserSignature->name,
                $revision->parserSignature->version,
                $revision->parserSignature->profileDigest->value,
                $revision->sourceRef->sourceVersionId->value,
                $revision->sourceRef->sourceId->value,
                $revision->sourceRef->sourceDigest->value,
            ],
        );
        if ($found === null) {
            self::fail();
        }
        $this->inserter->insertOnce(
            'chunk_sets',
            [
                'tenant_id' => $tenantId->value,
                'id' => $chunkSet->chunkSetId->value,
                'revision_id' => $chunkSet->revisionRef->documentRevisionId->value,
                'chunker_signature' => Jcs::canonicalize($chunkSet->chunkerSignature->toWire()),
                'manifest_digest' => $metadata->manifestDigest->value,
            ],
            ['tenant_id' => $tenantId->value, 'id' => $chunkSet->chunkSetId->value],
            ['chunker_signature'],
        );
        $resourceIds = [];
        foreach ($chunkSet->chunks as $chunk) {
            $details = $metadata->chunks[$chunk->ref->chunkId->value] ?? null;
            if (!$details instanceof ChunkMetadata) {
                self::fail('chunk_metadata_required');
            }
            $resourceIds[$details->canonicalResourceId->value] = $details->canonicalResourceId->value;
        }
        $resourceMap = [];
        if ($resourceIds !== []) {
            $stmt = $this->db->execute(
                'SELECT id, digest, byte_length FROM ' . $this->db->table('resource_ledger')
                . " WHERE tenant_id=? AND source_id=? AND state='accepted'"
                . ' AND id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))',
                [$tenantId->value, $chunkSet->revisionRef->sourceRef->sourceId->value, json_encode(array_values($resourceIds), JSON_THROW_ON_ERROR)],
            );
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $resourceMap[(string) $row['id']] = [(string) $row['digest'], (string) $row['byte_length']];
            }
            $stmt->closeCursor();
        }
        $records = [];
        foreach ($chunkSet->chunks as $chunk) {
            /** @var ChunkMetadata $details */
            $details = $metadata->chunks[$chunk->ref->chunkId->value];
            $byteLength = strlen($chunk->text());
            $want = [$chunk->ref->chunkDigest->value, (string) $byteLength];
            if (($resourceMap[$details->canonicalResourceId->value] ?? null) !== $want) {
                self::fail('chunk_resource_required');
            }
            $records[] = [
                'id' => $chunk->ref->chunkId->value,
                'content_digest' => $chunk->ref->chunkDigest->value,
                'document_id' => $chunk->documentId->value,
                'spans_json' => Jcs::canonicalize(array_map(
                    static fn($s) => $s->locator->toWire()->with('textDigest', $s->textDigest->value),
                    $chunk->spans,
                )),
                'provenance_json' => Jcs::canonicalize($details->provenance),
                'byte_length' => $byteLength,
                'structure_path' => Jcs::canonicalize($details->structurePath),
                'canonical_payload_ref' => $details->canonicalResourceId->value,
            ];
        }
        if ($records === []) {
            return;
        }
        $insertSql = 'INSERT INTO ' . $this->db->table('chunks')
            . ' (tenant_id,id,chunk_set_id,content_digest,document_id,spans_json,provenance_json,byte_length,structure_path,canonical_payload_ref)'
            . ' SELECT ?,r.id,?,r.content_digest,r.document_id,r.spans_json::jsonb,r.provenance_json::jsonb,r.byte_length,r.structure_path::jsonb,r.canonical_payload_ref'
            . ' FROM jsonb_to_recordset(?::jsonb) AS r('
            . 'id text,content_digest text,document_id text,spans_json text,provenance_json text,byte_length bigint,structure_path text,canonical_payload_ref text)'
            . ' ON CONFLICT DO NOTHING RETURNING id';
        foreach (array_chunk($records, 512) as $batch) {
            $stmt = $this->db->execute($insertSql, [$tenantId->value, $chunkSet->chunkSetId->value, json_encode($batch, JSON_THROW_ON_ERROR)]);
            $inserted = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            $stmt->closeCursor();
            if (count($inserted) < count($batch)) {
                $insertedSet = [];
                foreach ($inserted as $id) {
                    $insertedSet[(string) $id] = true;
                }
                $seenIds = [];
                $conflicts = [];
                $conflictIds = [];
                foreach ($batch as $item) {
                    $id = $item['id'];
                    $dup = isset($seenIds[$id]);
                    $seenIds[$id] = true;
                    if (!isset($insertedSet[$id]) || $dup) {
                        $conflicts[] = $item;
                        $conflictIds[$id] = true;
                    }
                }
                $existingStmt = $this->db->execute(
                    'SELECT id,chunk_set_id,content_digest,document_id,spans_json,provenance_json,byte_length,structure_path,canonical_payload_ref'
                    . ' FROM ' . $this->db->table('chunks')
                    . ' WHERE tenant_id=? AND id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))',
                    [$tenantId->value, json_encode(array_keys($conflictIds), JSON_THROW_ON_ERROR)],
                );
                $existing = [];
                foreach ($existingStmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $existing[(string) $row['id']] = $row;
                }
                $existingStmt->closeCursor();
                foreach ($conflicts as $item) {
                    $row = $existing[$item['id']] ?? null;
                    if ($row === null
                        || (string) $row['chunk_set_id'] !== $chunkSet->chunkSetId->value
                        || (string) $row['content_digest'] !== $item['content_digest']
                        || (string) $row['document_id'] !== $item['document_id']
                        || (string) $row['byte_length'] !== (string) $item['byte_length']
                        || (string) $row['canonical_payload_ref'] !== $item['canonical_payload_ref']
                        || Jcs::canonicalize(\KnowKit\Domain\Contract\StrictJson::decode((string) $row['spans_json'], 4_194_304)) !== $item['spans_json']
                        || Jcs::canonicalize(\KnowKit\Domain\Contract\StrictJson::decode((string) $row['provenance_json'], 4_194_304)) !== $item['provenance_json']
                        || Jcs::canonicalize(\KnowKit\Domain\Contract\StrictJson::decode((string) $row['structure_path'], 4_194_304)) !== $item['structure_path']) {
                        self::fail();
                    }
                }
            }
        }
    }

    public function insertGeneration(TenantId $tenantId, Generation $generation, ?ProfileId $buildingProfile = null): void
    {
        $this->scope($tenantId, $generation->tenantId);
        $this->transaction->requireTenant($tenantId, true);
        if ($generation->state !== 'building') {
            self::fail('generation_requires_seal_workflow');
        }
        $m = $generation->manifest?->toWire();
        $profile = $m?->get('profile')?->get('id') ?? $buildingProfile?->value;
        if ($profile === null) {
            self::fail('generation_profile_required');
        }
        $this->inserter->insertOnce(
            'index_generations',
            [
                'tenant_id' => $tenantId->value,
                'id' => $generation->generationId->value,
                'kb_id' => $generation->kbId->value,
                'profile_id' => $profile,
                'state' => $generation->state,
                'manifest_digest' => $m === null ? null : HashDomain::IndexManifest->digest($m),
                'manifest_json' => $generation->manifest?->canonical(),
                'embedding_space_digest' => $m?->get('embeddingSpaceDigest'),
                'chunk_count' => (string) ($m?->get('counts')?->get('chunks') ?? 0),
            ],
            ['tenant_id' => $tenantId->value, 'id' => $generation->generationId->value],
            ['manifest_json'],
        );
    }

    public function insertSnapshot(TenantId $tenantId, PublicationSnapshot $snapshot): void
    {
        $this->scope($tenantId, $snapshot->ref->tenantId);
        $this->transaction->requireTenant($tenantId, true);
        $old = $this->db->row(
            'SELECT * FROM ' . $this->db->table('publication_snapshots') . ' WHERE tenant_id=? AND id=?',
            [$tenantId->value, $snapshot->ref->snapshotId->value],
        );
        if ($old !== null) {
            $stored = $this->db->execute(
                'SELECT generation_id FROM ' . $this->db->table('snapshot_generations') . ' WHERE tenant_id=? AND snapshot_id=? ORDER BY generation_id',
                [$tenantId->value, $snapshot->ref->snapshotId->value],
            )->fetchAll(\PDO::FETCH_COLUMN);
            $given = array_map(static fn($g): string => $g->value, $snapshot->generationIds);
            sort($given, SORT_STRING);
            if (
                $old['kb_id'] !== $snapshot->ref->kbId->value
                || !hash_equals((string) $old['manifest_digest'], $snapshot->ref->manifestDigest->value)
                || $stored !== $given
            ) {
                self::fail();
            }
            return;
        }
        // Exact membership manifests are assembled by publication; this primitive creates an unsealed staging snapshot.
        $this->inserter->insertOnce(
            'publication_snapshots',
            [
                'tenant_id' => $tenantId->value,
                'id' => $snapshot->ref->snapshotId->value,
                'kb_id' => $snapshot->ref->kbId->value,
                'manifest_digest' => $snapshot->ref->manifestDigest->value,
                'created_at' => $this->clock->now()->value,
            ],
            ['tenant_id' => $tenantId->value, 'id' => $snapshot->ref->snapshotId->value],
            [],
            ['created_at'],
        );
        foreach ($snapshot->generationIds as $id) {
            $g = $this->db->row(
                'SELECT id,profile_id FROM ' . $this->db->table('index_generations') . ' WHERE tenant_id=? AND kb_id=? AND id=? AND state IN (\'sealed\',\'active\',\'retired\')',
                [$tenantId->value, $snapshot->ref->kbId->value, $id->value],
            );
            if ($g === null) {
                self::fail('generation_unsealed');
            }
            $this->inserter->insertOnce(
                'snapshot_generations',
                [
                    'tenant_id' => $tenantId->value,
                    'snapshot_id' => $snapshot->ref->snapshotId->value,
                    'kb_id' => $snapshot->ref->kbId->value,
                    'generation_id' => $id->value,
                    'profile_id' => $g['profile_id'],
                ],
                [
                    'tenant_id' => $tenantId->value,
                    'snapshot_id' => $snapshot->ref->snapshotId->value,
                    'generation_id' => $id->value,
                ],
            );
        }
    }

    private function blobResource(BlobRef $blob): string
    {
        $rows = $this->db->execute(
            'SELECT id FROM ' . $this->db->table('resource_ledger') . ' WHERE tenant_id=? AND source_id=? AND digest=? AND byte_length=?
            AND storage_id=? AND object_version=? AND owner_kind=? AND state=\'accepted\' ORDER BY id LIMIT 2',
            [
                $blob->tenantId->value,
                $blob->sourceId->value,
                $blob->digest->value,
                $blob->byteLength->value,
                $blob->storageId,
                $blob->objectVersion,
                $blob->ownerKind,
            ],
        )->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            self::fail('blob_reservation_required');
        }
        return (string) $rows[0]['id'];
    }

    private function scope(TenantId $expected, TenantId $actual): void
    {
        if (!$expected->equals($actual)) {
            self::fail('scope_mismatch', Outcome::Denied);
        }
    }

    private static function fail(string $code = 'immutable_conflict', Outcome $outcome = Outcome::Incompatible): never
    {
        throw new DomainFailure($outcome, $code);
    }
}
