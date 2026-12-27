<?php

declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Usages;

use Closure;
use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Adapter\Postgres\Catalog\PdoCatalogTransaction;
use KnowKit\Adapter\Postgres\Dependencies\NodeMetadata;
use KnowKit\Adapter\Postgres\Dependencies\PdoDependencyStore;
use KnowKit\Adapter\Postgres\Reading\PdoCitations;
use KnowKit\Adapter\Postgres\Support\{PdoPolicyBindingReader, PgTime};
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\Jcs;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Port\DisclosureStore;

/** Local COMMIT serializes with lifecycle/policy changes. External handoff remains host-owned. */
final readonly class PdoUsages implements DisclosureStore
{
    private const INSERT_SQL = <<<'SQL'
        INSERT INTO %s (tenant_id,id,disclosure_attempt_id,kb_id,actor_id,purpose,run_ref,selection_id,
            host_scope_hash,policy_binding_digest,prepared_at,evidence_digest)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT (tenant_id,disclosure_attempt_id) DO NOTHING
        SQL;

    private const ANCESTORS_MANY_SQL = <<<'SQL'
        WITH RECURSIVE ancestors(root_id, id) AS (
            SELECT n.id::text COLLATE "C", n.id::text COLLATE "C"
            FROM %s n
            WHERE n.tenant_id=? AND n.id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))
            UNION
            SELECT a.root_id, e.parent_id::text
            FROM %s e
            JOIN ancestors a ON e.child_id=a.id
            WHERE e.tenant_id=?
        ), ranked AS (
            SELECT a.root_id, n.source_id, n.source_version_id,
                   row_number() OVER (PARTITION BY a.root_id ORDER BY n.id) AS rn
            FROM %s n
            JOIN ancestors a ON a.id=n.id
            WHERE n.tenant_id=?
        )
        SELECT root_id, source_id, source_version_id FROM ranked WHERE rn <= 1025
        SQL;

    private const COLLECTIONS_MANY_SQL = <<<'SQL'
        WITH ranked AS (
            SELECT m.source_id, m.collection_id, c.ancestor_id,
                   row_number() OVER (PARTITION BY m.source_id ORDER BY m.collection_id, c.ancestor_id) AS rn
            FROM %s m
            LEFT JOIN %s c ON c.tenant_id=m.tenant_id AND c.kb_id=m.kb_id AND c.descendant_id=m.collection_id
            WHERE m.tenant_id=? AND m.kb_id=?
              AND m.source_id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))
        )
        SELECT source_id, collection_id, ancestor_id FROM ranked WHERE rn <= 1025
        SQL;

    private const ASSERT_MEMBERS_SQL = <<<'SQL'
        SELECT DISTINCT q.idx
        FROM jsonb_to_recordset(?::jsonb) AS q(
            idx integer, chunk_id text, source_id text, source_version_id text, revision_id text, chunk_set_id text
        )
        JOIN %s sm ON sm.tenant_id=? AND sm.kb_id=? AND sm.snapshot_id=? AND sm.generation_id=?
          AND sm.source_id=q.source_id AND sm.source_version_id=q.source_version_id
          AND sm.revision_id=q.revision_id AND sm.chunk_set_id=q.chunk_set_id
        JOIN %s r ON r.tenant_id=sm.tenant_id AND r.id=sm.revision_id
        JOIN %s b ON b.tenant_id=r.tenant_id AND b.id=r.ir_resource_id AND b.state='accepted'
        JOIN %s c ON c.tenant_id=sm.tenant_id AND c.chunk_set_id=sm.chunk_set_id AND c.id=q.chunk_id
        JOIN %s cb ON cb.tenant_id=c.tenant_id AND cb.id=c.canonical_payload_ref AND cb.state='accepted'
        SQL;

    private PdoPolicyBindingReader $policyBindings;

    public function __construct(
        private Connection $db,
        private PdoCatalogTransaction $tx,
        private PdoDependencyStore $dependencies,
    ) {
        if ($tx->db !== $db) {
            throw new \InvalidArgumentException('Shared transaction required');
        }
        $this->policyBindings = new PdoPolicyBindingReader($db);
    }

    public function replay(D\Scope $scope, D\DisclosureRequest $request): ?D\DisclosureReplay
    {
        $row = $this->db->row('SELECT * FROM ' . $this->db->table('evidence_usages')
            . ' WHERE tenant_id=? AND disclosure_attempt_id=?', [$scope->tenantId->value, $request->attemptId()->value]);
        if ($row === null) {
            return null;
        }
        foreach (['kb_id' => $scope->kbId->value, 'actor_id' => $scope->actorId->value,
            'purpose' => $scope->purpose, 'host_scope_hash' => $scope->hostScopeHash->value,
            'selection_id' => $request->selectionId()->value, 'run_ref' => $request->runRef()] as $key => $expected) {
            if ($row[$key] !== $expected) {
                throw new D\DomainFailure(D\Outcome::Denied, 'scope_mismatch');
            }
        }

        return new D\DisclosureReplay(new D\UsageId($row['id']), $request->attemptId(),
            PgTime::instant((string) $row['prepared_at']), new D\Sha256($row['evidence_digest']));
    }

    public function plan(D\Scope $scope, D\SelectionRecord $record, D\DisclosureRequest $request): D\DisclosurePlan
    {
        $record->context->scope->assertTenant($scope->tenantId);
        if (Jcs::canonicalize($record->context->scope->toWire()) !== Jcs::canonicalize($scope->toWire())) {
            throw new D\DomainFailure(D\Outcome::Denied, 'scope_mismatch');
        }
        $sources = $resources = [];
        foreach ($record->selection->policyBinding()->get('sources') as $source) {
            $id = new D\SourceId($source->get('sourceId'));
            $sources[$id->value] = $id;
        }
        $seenSources = [];
        $distinctSources = [];
        $chunkIds = [];
        $seenChunks = [];
        foreach ($request->refs($record) as $ref) {
            $source = $ref->revisionRef->sourceRef;
            $scope->assertTenant($source->tenantId);
            $sources[$source->sourceId->value] = $source->sourceId;
            $this->resource($resources, $scope, 'source_version', $source->sourceVersionId);
            if (!isset($seenChunks[$ref->chunkId->value])) {
                $chunkIds[] = $ref->chunkId->value;
                $seenChunks[$ref->chunkId->value] = true;
            }
            if (!isset($seenSources[$source->sourceId->value])) {
                $distinctSources[] = $source->sourceId->value;
                $seenSources[$source->sourceId->value] = true;
            }
        }
        $this->ancestorsMany($scope, $chunkIds, $sources, $resources);
        $this->collectionsMany($scope, $distinctSources, $resources);
        ksort($sources, SORT_STRING);
        $binding = $this->binding($scope, array_values($sources));
        if (Jcs::canonicalize($binding) !== Jcs::canonicalize($record->selection->policyBinding())) {
            throw new D\DomainFailure(D\Outcome::Denied, 'POLICY_CHANGED');
        }
        foreach ($sources as $source) {
            $this->resource($resources, $scope, 'source', $source);
        }
        $this->resource($resources, $scope, 'knowledge_base', $scope->kbId);
        ksort($resources, SORT_STRING);

        return new D\DisclosurePlan(array_values($sources), array_values($resources), $binding);
    }

    /**
     * @param Closure(D\DisclosurePlan, D\UtcInstant): D\PreparedDisclosure $assemble
     */
    public function commit(
        D\Scope $scope,
        D\SelectionRecord $record,
        D\DisclosureRequest $request,
        D\DisclosurePlan $plan,
        Closure $assemble,
    ): D\DisclosureOutcome {
        $result = $this->tx->run(function () use ($scope, $record, $request, $plan, $assemble): D\EvidenceSet|D\DisclosureReplay {
            $this->tx->lockTenant($scope->tenantId, D\LockMode::Share);
            $this->tx->lockKb($scope->kbId, D\LockMode::Share);
            $this->tx->lockSources($plan->sources, D\LockMode::Share);
            $this->tx->lockGeneration($record->selection->generationId(), D\LockMode::Share);
            $replay = $this->replay($scope, $request);
            if ($replay !== null) {
                return $replay;
            }
            $current = $this->plan($scope, $record, $request);
            $plan->requireSame($current);
            $refs = $request->refs($record);
            $this->assertExact($scope, $record, $refs);
            $this->requireUsable($scope, $refs);
            $verifiedChunkIds = array_values(array_unique(array_map(
                static fn (D\ChunkRef $ref): string => $ref->chunkId->value,
                $refs,
            )));

            return $this->persist($scope, $record, $request, $current, $assemble, $verifiedChunkIds);
        });

        /** @var D\Result<D\EvidenceSet|D\DisclosureReplay|D\Navigation\UnitDisclosure> $outcome */
        $outcome = D\Result::success($result);

        return new D\DisclosureOutcome($outcome);
    }

    /**
     * @param Closure(D\DisclosurePlan, D\UtcInstant): D\PreparedDisclosure $assemble
     * @param list<string> $verifiedChunkIds
     */
    private function persist(
        D\Scope $scope,
        D\SelectionRecord $record,
        D\DisclosureRequest $request,
        D\DisclosurePlan $current,
        Closure $assemble,
        array $verifiedChunkIds,
    ): D\EvidenceSet|D\DisclosureReplay {
        $now = PgTime::dbNow($this->db);
        $prepared = $assemble($current, $now);
        $prepared->requireRequest($record, $request, $now);
        $deadline = $prepared->deadline ?? throw new D\DomainFailure(D\Outcome::Incompatible, 'decision_receipt_required');
        if (!$this->insert($scope, $prepared)) {
            return $this->replay($scope, $request) ?? throw new D\DomainFailure(D\Outcome::Unknown, 'commit_unknown');
        }
        $this->dependencies->recordUsageWithVerifiedAncestors($prepared->usage, $verifiedChunkIds);
        (new PdoCitations($this->db))->save($prepared);
        $this->appendEvent($prepared->event);
        $finalNow = PgTime::dbNow($this->db);
        if ($record->selection->expiresAt()->compare($finalNow) <= 0) {
            throw new D\DomainFailure(D\Outcome::Denied, 'selection_expired');
        }
        $deadline->requireFresh($finalNow);

        return $prepared->evidence;
    }

    private function appendEvent(D\DomainEvent $event): void
    {
        $wire = $event->toWire();
        $this->tx->requireTenant(new D\TenantId($wire->get('tenantId')));
        $this->db->execute('INSERT INTO ' . $this->db->table('outbox')
            . ' (tenant_id,id,event_json,payload_digest,aggregate_version) VALUES (?,?,?::jsonb,?,?)',
            [$wire->get('tenantId'), $wire->get('eventId'), $event->canonical(), $wire->get('payloadDigest'), '1']);
    }

    /** Historical reads use current policy epochs and exact refs, independently of Selection expiry. */
    public function readingPlan(D\Scope $scope, D\ChunkRef $ref): D\DisclosurePlan
    {
        return $this->resourcePlan($scope, $ref->revisionRef->sourceRef,
            new D\ResourceRef($scope->tenantId, 'chunk', $ref->chunkId));
    }

    public function revisionPlan(D\Scope $scope, D\DocumentRevisionRef $revision): D\DisclosurePlan
    {
        return $this->resourcePlan($scope, $revision->sourceRef,
            new D\ResourceRef($scope->tenantId, 'document_revision', $revision->documentRevisionId));
    }

    private function resourcePlan(D\Scope $scope, D\ExactSourceRef $source, D\ResourceRef $root): D\DisclosurePlan
    {
        $scope->assertTenant($source->tenantId);
        $sources = [$source->sourceId->value => $source->sourceId];
        $resources = [];
        $this->resource($resources, $scope, 'source_version', $source->sourceVersionId);
        $this->ancestorsMany($scope, [$root->id->value], $sources, $resources);
        $this->collectionsMany($scope, [$source->sourceId->value], $resources);
        ksort($sources, SORT_STRING);
        foreach ($sources as $id) {
            $this->resource($resources, $scope, 'source', $id);
        }
        ksort($resources, SORT_STRING);

        return new D\DisclosurePlan(array_values($sources), array_values($resources), $this->binding($scope, array_values($sources)));
    }

    /** SQL-only checks under the same tenant/KB/source guards used by Usage commit. */
    public function requireReadable(D\Scope $scope, D\ChunkRef $ref): void
    {
        $metadata = new NodeMetadata($this->db, $this->tx);
        $actual = $metadata->resolve(new D\ResourceRef($scope->tenantId, 'chunk', $ref->chunkId));
        if (Jcs::canonicalize($actual['identity']) !== Jcs::canonicalize($ref->toWire())) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'immutable_conflict');
        }
        $this->requireUsable($scope, [$ref]);
    }

    public function requireRevisionReadable(D\Scope $scope, D\DocumentRevisionRef $revision): void
    {
        $scope->assertTenant($revision->sourceRef->tenantId);
        $ref = new D\ResourceRef($scope->tenantId, 'document_revision', $revision->documentRevisionId);
        $metadata = new NodeMetadata($this->db, $this->tx);
        if (Jcs::canonicalize($metadata->resolve($ref)['identity']) !== Jcs::canonicalize($revision->toWire())) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'immutable_conflict');
        }
        $report = $this->dependencies->checkAncestors(new D\NodeRefs($scope->tenantId, [$ref]));
        if ($report->decision !== D\Decision::Allow) {
            throw new D\DomainFailure($report->decision === D\Decision::Deny ? D\Outcome::Denied : D\Outcome::Unknown,
                $report->decision === D\Decision::Deny ? 'ancestor_unusable' : 'ancestor_unknown');
        }
    }

    private function insert(D\Scope $scope, D\PreparedDisclosure $prepared): bool
    {
        $usage = $prepared->usage;
        $scope->assertTenant($usage->tenantId());
        if (!$usage->actorId()->equals($scope->actorId) || $usage->purpose() !== $scope->purpose
            || !$usage->hostScopeHash()->equals($scope->hostScopeHash)) {
            throw new D\DomainFailure(D\Outcome::Denied, 'scope_mismatch');
        }

        return $this->db->execute(sprintf(self::INSERT_SQL, $this->db->table('evidence_usages')), [
            $scope->tenantId->value, $usage->id()->value, $usage->attemptId()->value,
            $scope->kbId->value, $scope->actorId->value, $scope->purpose, $usage->runRef(),
            $usage->selectionId()->value, $scope->hostScopeHash->value, $usage->policyBindingDigest()->value,
            $usage->checkedAt()->value, $prepared->evidence->digest()->value,
        ])->rowCount() === 1;
    }

    /**
     * @param list<string> $rootIds
     * @param array<string, D\SourceId> $sources
     * @param array<string, D\ResourceRef> $resources
     */
    private function ancestorsMany(D\Scope $scope, array $rootIds, array &$sources, array &$resources): void
    {
        if ($rootIds === []) {
            return;
        }
        $sql = sprintf(self::ANCESTORS_MANY_SQL, $this->db->table('dependency_nodes'),
            $this->db->table('dependency_edges'), $this->db->table('dependency_nodes'));
        $stmt = $this->db->execute($sql, [
            $scope->tenantId->value,
            json_encode($rootIds, JSON_THROW_ON_ERROR),
            $scope->tenantId->value,
            $scope->tenantId->value,
        ]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $counts = [];
        foreach ($rows as $row) {
            $rootId = (string) $row['root_id'];
            $counts[$rootId] = ($counts[$rootId] ?? 0) + 1;
            if ($counts[$rootId] > 1024) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'limit_exceeded');
            }
            $id = new D\SourceId($row['source_id']);
            $sources[$id->value] = $id;
            if ($row['source_version_id'] !== null) {
                $this->resource($resources, $scope, 'source_version', new D\SourceVersionId($row['source_version_id']));
            }
        }
    }

    /**
     * @param list<string> $sourceIds
     * @param array<string, D\ResourceRef> $resources
     */
    private function collectionsMany(D\Scope $scope, array $sourceIds, array &$resources): void
    {
        if ($sourceIds === []) {
            return;
        }
        $sql = sprintf(self::COLLECTIONS_MANY_SQL, $this->db->table('source_memberships'), $this->db->table('collection_closure'));
        $stmt = $this->db->execute($sql, [
            $scope->tenantId->value,
            $scope->kbId->value,
            json_encode($sourceIds, JSON_THROW_ON_ERROR),
        ]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $bySource = [];
        foreach ($rows as $row) {
            $bySource[(string) $row['source_id']][] = $row;
        }
        foreach ($sourceIds as $sourceId) {
            $sourceRows = $bySource[$sourceId] ?? [];
            if ($sourceRows === []) {
                throw new D\DomainFailure(D\Outcome::Denied, 'source_not_in_scope');
            }
            if (count($sourceRows) > 1024) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'limit_exceeded');
            }
            foreach ($sourceRows as $row) {
                if ($row['collection_id'] !== null) {
                    $this->resource($resources, $scope, 'collection', new D\CollectionId((string) $row['collection_id']));
                }
                if ($row['ancestor_id'] !== null) {
                    $this->resource($resources, $scope, 'collection', new D\CollectionId((string) $row['ancestor_id']));
                }
            }
        }
    }

    /** @param list<D\SourceId> $sources */
    private function binding(D\Scope $scope, array $sources): JsonObject
    {
        $tenant = $this->policyBindings->requireReadyTenant($scope->tenantId, 'scope_unusable', D\Outcome::Denied);
        $kb = $this->policyBindings->requireActiveKb($scope->tenantId, $scope->kbId, 'scope_unusable', D\Outcome::Denied);
        $epochs = $this->policyBindings->sourceEpochs(
            $scope->tenantId,
            $sources,
            null,
            true,
            'source_unknown',
            D\Outcome::Unknown,
        );

        return PdoPolicyBindingReader::binding((string) $tenant['tenant_policy_epoch'], (string) $kb['kb_policy_epoch'], $epochs);
    }

    /** @param list<D\ChunkRef> $refs */
    private function assertExact(D\Scope $scope, D\SelectionRecord $record, array $refs): void
    {
        $row = $this->db->row('SELECT s.manifest_digest,g.state FROM ' . $this->db->table('publication_snapshots')
            . ' s JOIN ' . $this->db->table('snapshot_generations') . ' sg ON sg.tenant_id=s.tenant_id AND sg.kb_id=s.kb_id AND sg.snapshot_id=s.id'
            . ' JOIN ' . $this->db->table('index_generations') . ' g ON g.tenant_id=sg.tenant_id AND g.kb_id=sg.kb_id AND g.id=sg.generation_id'
            . ' WHERE s.tenant_id=? AND s.kb_id=? AND s.id=? AND sg.generation_id=? AND s.sealed',
            [$scope->tenantId->value, $scope->kbId->value, $record->snapshot->snapshotId->value, $record->selection->generationId()->value]);
        if ($row === null || $row['manifest_digest'] !== $record->snapshot->manifestDigest->value
            || !in_array($row['state'], ['sealed', 'active', 'retired'], true)) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'snapshot_mismatch');
        }
        if ($refs === []) {
            return;
        }
        $metadata = new NodeMetadata($this->db, $this->tx);
        $nodeRefs = [];
        foreach ($refs as $ref) {
            $nodeRefs[] = new D\ResourceRef($scope->tenantId, 'chunk', $ref->chunkId);
        }
        $resolved = $metadata->resolveMany($scope->tenantId, $nodeRefs);
        $tuples = [];
        $seenTuples = [];
        foreach ($refs as $idx => $ref) {
            $actual = $resolved[NodeMetadata::key($nodeRefs[$idx])];
            if (Jcs::canonicalize($actual['identity']) !== Jcs::canonicalize($ref->toWire())) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'immutable_conflict');
            }
            $tupleKey = implode("\0", [
                $ref->chunkId->value,
                $ref->revisionRef->sourceRef->sourceId->value,
                $ref->revisionRef->sourceRef->sourceVersionId->value,
                $ref->revisionRef->documentRevisionId->value,
                $ref->chunkSetId->value,
            ]);
            if (!isset($seenTuples[$tupleKey])) {
                $seenTuples[$tupleKey] = true;
                $tuples[] = [
                    'idx' => count($tuples),
                    'chunk_id' => $ref->chunkId->value,
                    'source_id' => $ref->revisionRef->sourceRef->sourceId->value,
                    'source_version_id' => $ref->revisionRef->sourceRef->sourceVersionId->value,
                    'revision_id' => $ref->revisionRef->documentRevisionId->value,
                    'chunk_set_id' => $ref->chunkSetId->value,
                ];
            }
        }
        $sql = sprintf(
            self::ASSERT_MEMBERS_SQL,
            $this->db->table('snapshot_memberships'),
            $this->db->table('document_revisions'),
            $this->db->table('resource_ledger'),
            $this->db->table('chunks'),
            $this->db->table('resource_ledger'),
        );
        $stmt = $this->db->execute($sql, [
            json_encode($tuples, JSON_THROW_ON_ERROR),
            $scope->tenantId->value,
            $scope->kbId->value,
            $record->snapshot->snapshotId->value,
            $record->selection->generationId()->value,
        ]);
        $matched = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $stmt->closeCursor();
        if (count($matched) !== count($tuples)) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'snapshot_membership_mismatch');
        }
    }

    /** @param list<D\ChunkRef> $refs */
    private function requireUsable(D\Scope $scope, array $refs): void
    {
        $nodes = array_map(static fn (D\ChunkRef $ref): D\ResourceRef => new D\ResourceRef($scope->tenantId, 'chunk', $ref->chunkId), $refs);
        $report = $this->dependencies->checkAncestors(new D\NodeRefs($scope->tenantId, $nodes));
        if ($report->decision !== D\Decision::Allow) {
            throw new D\DomainFailure($report->decision === D\Decision::Deny ? D\Outcome::Denied : D\Outcome::Unknown,
                $report->decision === D\Decision::Deny ? 'ancestor_unusable' : 'ancestor_unknown');
        }
    }

    /** @param array<string,D\ResourceRef> $resources */
    private function resource(array &$resources, D\Scope $scope, string $kind, D\Ulid $id): void
    {
        $resources[$kind . ':' . $id->value] = new D\ResourceRef($scope->tenantId, $kind, $id);
    }
}
