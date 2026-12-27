<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Lifecycle;

use KnowKit\Adapter\Postgres\Catalog\{Connection, PdoCatalogTransaction};
use KnowKit\Adapter\Postgres\Deletion\Inventory;
use KnowKit\Adapter\Postgres\Dependencies\PdoDependencyStore;
use KnowKit\Adapter\Postgres\PdoOutbox;
use KnowKit\Adapter\Postgres\Support\{PdoIdempotencyReceipts, PdoPolicyBindingReader};
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\{ContractValidator, HashDomain, Jcs, JsonObject, SemanticRules};
use KnowKit\Port\{Clock, DependencyStore, IdGenerator, LifecycleCommandStore, Outbox};

/** Adapted from AgenTools PostgresGraph/DeletionWorker at 2054acda51eb69eca1579c78900858c5ff3de01e
 * DeepTutor recovery was evaluated, not imported (see P3.2-reuse.json).
 * Private local reuse: licenses/local-reuse-authorization.md. Caller owns ordered SQL transaction.
 */
final readonly class PdoLifecycleStore implements LifecycleCommandStore
{
    private DependencyStore $dependencies;
    private Outbox $outbox;
    private PdoIdempotencyReceipts $receipts;
    private PdoPolicyBindingReader $policyBindings;
    private LifecycleJobFencer $fencer;
    private ReplacementSnapshotSwitcher $switcher;

    /** @param \Closure(D\TenantId,string,D\Ulid,D\Decimal,string,JsonObject):D\DomainEvent $createEvent
     *  @param null|\Closure(D\Scope,D\ResourceRef,D\Operation,JsonObject):void $checkReceipt */
    public function __construct(
        private Connection $db,
        private PdoCatalogTransaction $tx,
        private D\TenantId $tenant,
        private Clock $clock,
        private IdGenerator $ids,
        private ContractValidator $validator,
        private \Closure $createEvent,
        ?DependencyStore $dependencies = null,
        ?Outbox $outbox = null,
        private ?\Closure $checkReceipt = null,
    ) {
        if ($db !== $tx->db) {
            throw new \InvalidArgumentException('Shared transaction required');
        }
        $this->dependencies = $dependencies ?? new PdoDependencyStore($db, $tx, $tenant, $ids);
        $this->outbox = $outbox ?? new PdoOutbox($db, $tx);
        $this->receipts = new PdoIdempotencyReceipts($db);
        $this->policyBindings = new PdoPolicyBindingReader($db);
        $this->fencer = new LifecycleJobFencer($db, $tenant);
        $this->switcher = new ReplacementSnapshotSwitcher($db, $tx, $tenant, $this->dependencies, $this->outbox, $createEvent);
    }

    public function lockWork(D\Scope $scope, D\SourceId $sourceId): void
    {
        $this->guard($scope->tenantId, true);
        $generations = $this->db->execute(
            'SELECT DISTINCT generation_id FROM ' . $this->db->table('jobs')
            . ' WHERE tenant_id=? AND source_id=? AND generation_id IS NOT NULL ORDER BY generation_id',
            [$this->tenant->value, $sourceId->value],
        )->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($generations as $id) {
            $this->tx->lockGeneration(new D\GenerationId($id), D\LockMode::Update);
        }
        $jobs = $this->db->execute(
            'SELECT id FROM ' . $this->db->table('jobs') . ' WHERE tenant_id=? AND source_id=? ORDER BY id',
            [$this->tenant->value, $sourceId->value],
        )->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($jobs as $id) {
            $this->tx->lockJob(new D\JobId($id), D\LockMode::Update);
        }
    }

    public function getSourceState(D\Scope $scope, D\SourceId $sourceId): ?D\Source
    {
        $this->guard($scope->tenantId, false);
        $r = $this->db->row('SELECT * FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?', [$this->tenant->value, $sourceId->value]);
        return $r === null ? null : new D\Source(
            new D\TenantId($r['tenant_id']),
            new D\SourceId($r['id']),
            D\SourceLifecycleState::from($r['lifecycle_state']),
            new D\Decimal((string) $r['lifecycle_epoch']),
            new D\Decimal((string) $r['source_policy_epoch']),
            (bool) $r['retention_hold'],
            $r['owner_ref'],
            $r['origin'],
        );
    }

    public function getVersionState(D\Scope $scope, D\SourceVersionId $sourceVersionId): ?D\SourceVersionState
    {
        $this->guard($scope->tenantId, false);
        $r = $this->db->row(
            'SELECT st.tenant_id,st.id,COALESCE(m.usability,st.usability) usability,COALESCE(m.event_id,st.event_id) event_id,'
            . ' CASE WHEN m.version_id IS NULL THEN st.corrected_by_version_id ELSE m.corrected_by_version_id END corrected_by_version_id FROM '
            . $this->db->table('source_version_state') . ' st JOIN '
            . $this->db->table('source_versions') . ' v ON v.tenant_id=st.tenant_id AND v.id=st.id LEFT JOIN '
            . $this->db->table('recovery_version_marks') . ' m ON m.tenant_id=v.tenant_id AND m.source_id=v.source_id AND m.version_id=v.id WHERE st.tenant_id=? AND st.id=?',
            [$this->tenant->value, $sourceVersionId->value],
        );
        if ($r === null) {
            return null;
        }
        $eventId = $r['event_id'];
        if ($eventId === null) {
            $accepted = $this->db->row(
                'SELECT id FROM ' . $this->db->table('outbox')
                . " WHERE tenant_id=? AND event_json->>'type'='source_version.accepted' AND event_json->>'aggregateId'=? ORDER BY id LIMIT 1",
                [$this->tenant->value, $sourceVersionId->value],
            );
            $eventId = $accepted['id'] ?? $r['id'];
        }
        return new D\SourceVersionState(
            new D\TenantId($r['tenant_id']),
            new D\SourceVersionId($r['id']),
            D\Usability::from($r['usability']),
            $r['corrected_by_version_id'] === null ? null : new D\SourceVersionId($r['corrected_by_version_id']),
            new D\EventId($eventId),
        );
    }

    public function getTombstone(D\Scope $scope, D\SourceId $sourceId): ?D\Tombstone
    {
        $this->guard($scope->tenantId, false);
        $r = $this->db->row('SELECT * FROM ' . $this->db->table('tombstones') . ' WHERE tenant_id=? AND source_id=?', [$this->tenant->value, $sourceId->value]);
        return $r === null ? null : new D\Tombstone(
            new D\TenantId($r['tenant_id']),
            new D\SourceId($r['source_id']),
            $r['reason'],
            new D\EventId($r['event_id']),
            new D\Decimal((string) $r['lifecycle_epoch']),
        );
    }

    public function correctVersion(D\Scope $scope, D\Correction $correction): bool
    {
        $this->guard($scope->tenantId, true);
        if (!$correction->oldVersion->tenantId->equals($this->tenant)) {
            self::fail('scope_mismatch', D\Outcome::Denied);
        }
        $old = $this->db->row(
            'SELECT v.*, st.usability, st.corrected_by_version_id FROM ' . $this->db->table('source_versions') . ' v JOIN '
            . $this->db->table('source_version_state') . ' st ON st.tenant_id=v.tenant_id AND st.id=v.id WHERE v.tenant_id=? AND v.id=?',
            [$this->tenant->value, $correction->oldVersion->sourceVersionId->value],
        );
        if ($old === null) {
            self::fail('resource_missing');
        }
        if ($old['source_id'] !== $correction->oldVersion->sourceId->value || $old['source_digest'] !== $correction->oldVersion->sourceDigest->value) {
            self::fail('immutable_conflict');
        }
        $sourceId = $correction->oldVersion->sourceId;
        $source = $this->db->row('SELECT * FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?', [$this->tenant->value, $sourceId->value]);
        $tombstone = $this->db->row('SELECT id FROM ' . $this->db->table('tombstones') . ' WHERE tenant_id=? AND source_id=?', [$this->tenant->value, $sourceId->value]);
        if (
            $source === null
            || $tombstone !== null
            || $source['lifecycle_state'] !== 'active'
            || (string) $source['lifecycle_epoch'] !== $correction->expectedLifecycleEpoch->value
            || $old['usability'] !== 'usable'
        ) {
            return false;
        }
        if ($correction->replacement !== null) {
            $this->switcher->assertReplacementReady($correction->oldVersion, $correction->replacement);
        }
        $nextEpoch = $correction->expectedLifecycleEpoch->next();
        $updated = $this->db->execute(
            'UPDATE ' . $this->db->table('sources')
            . " SET lifecycle_epoch=?, revision=revision+1 WHERE tenant_id=? AND id=? AND lifecycle_epoch=? AND lifecycle_state='active'",
            [$nextEpoch->value, $this->tenant->value, $sourceId->value, $correction->expectedLifecycleEpoch->value],
        )->rowCount() === 1;
        if (!$updated) {
            return false;
        }
        $event = $this->event(
            'source_version',
            $correction->oldVersion->sourceVersionId,
            $nextEpoch,
            'source_version.corrected',
            new JsonObject([
                'sourceVersionId' => $correction->oldVersion->sourceVersionId->value,
                'usability' => 'corrected',
                'correctedByVersionId' => $correction->replacement?->sourceVersionId->value,
            ]),
        );
        $this->dependencies->invalidate(new D\LifecycleEvent($event));
        $eventId = $event->toWire()->get('eventId');
        $this->db->execute(
            'UPDATE ' . $this->db->table('source_version_state')
            . " SET usability='corrected', corrected_by_version_id=?, event_id=? WHERE tenant_id=? AND id=?",
            [$correction->replacement?->sourceVersionId->value, $eventId, $this->tenant->value, $correction->oldVersion->sourceVersionId->value],
        );
        $this->fencer->fenceForVersion($sourceId, $correction->oldVersion->sourceVersionId);
        $memberships = $this->db->execute(
            'SELECT DISTINCT kb_id FROM ' . $this->db->table('source_memberships')
            . ' WHERE tenant_id=? AND source_id=? ORDER BY kb_id',
            [$this->tenant->value, $sourceId->value],
        )->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($memberships as $kbId) {
            $this->switcher->switchAffected(new D\KbId($kbId), $correction->oldVersion->sourceVersionId, $correction->replacement?->sourceVersionId);
        }
        return true;
    }

    public function revokeIdentity(D\Scope $scope, D\Revocation $revocation): bool
    {
        $this->guard($scope->tenantId, true);
        $sourceId = $revocation->sourceId;
        $source = $this->db->row('SELECT * FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?', [$this->tenant->value, $sourceId->value]);
        $tombstone = $this->db->row('SELECT * FROM ' . $this->db->table('tombstones') . ' WHERE tenant_id=? AND source_id=?', [$this->tenant->value, $sourceId->value]);
        if ($source === null) {
            if ($tombstone !== null || $revocation->expectedLifecycleEpoch->value !== '0') {
                return false;
            }
            $nextEpoch = new D\Decimal('1');
            $event = $this->event('source', $sourceId, $nextEpoch, 'source.revoked', new JsonObject([
                'sourceId' => $sourceId->value,
                'reason' => $revocation->reason,
                'lifecycleEpoch' => $nextEpoch->value,
                'appliesTo' => 'future_versions',
            ]));
            $this->dependencies->invalidate(new D\LifecycleEvent($event));
            return true;
        }
        if (
            (string) $source['lifecycle_epoch'] !== $revocation->expectedLifecycleEpoch->value
            || $source['lifecycle_state'] !== 'active'
            || $tombstone !== null
        ) {
            return false;
        }
        $nextEpoch = $revocation->expectedLifecycleEpoch->next();
        $nextPolicy = $revocation->reason === 'consent_revoked'
            ? (new D\Decimal((string) $source['source_policy_epoch']))->next()
            : new D\Decimal((string) $source['source_policy_epoch']);
        $updated = $this->db->execute(
            'UPDATE ' . $this->db->table('sources')
            . " SET lifecycle_state='revoked', lifecycle_epoch=?, source_policy_epoch=?, revision=revision+1 WHERE tenant_id=? AND id=? AND lifecycle_epoch=? AND lifecycle_state='active'",
            [$nextEpoch->value, $nextPolicy->value, $this->tenant->value, $sourceId->value, $revocation->expectedLifecycleEpoch->value],
        )->rowCount() === 1;
        if (!$updated) {
            return false;
        }
        $event = $this->event('source', $sourceId, $nextEpoch, 'source.revoked', new JsonObject([
            'sourceId' => $sourceId->value,
            'reason' => $revocation->reason,
            'lifecycleEpoch' => $nextEpoch->value,
            'appliesTo' => 'future_versions',
        ]));
        $this->dependencies->invalidate(new D\LifecycleEvent($event));
        $eventId = $event->toWire()->get('eventId');
        $this->db->execute(
            'UPDATE ' . $this->db->table('source_version_state')
            . " SET usability='revoked', event_id=? WHERE tenant_id=? AND usability='usable' AND id IN (SELECT id FROM " . $this->db->table('source_versions') . ' WHERE tenant_id=? AND source_id=?)',
            [$eventId, $this->tenant->value, $this->tenant->value, $sourceId->value],
        );
        $this->fencer->fenceForSource($sourceId);
        return true;
    }

    public function setRetentionHold(D\Scope $scope, D\LegalHold $hold): bool
    {
        $this->guard($scope->tenantId, true);
        $sourceId = $hold->sourceId;
        $source = $this->db->row('SELECT * FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?', [$this->tenant->value, $sourceId->value]);
        if ($source === null) {
            self::fail('resource_missing');
        }
        if ((string) $source['lifecycle_epoch'] !== $hold->expectedLifecycleEpoch->value) {
            return false;
        }
        if ($hold->enabled && $this->isDeletionAlreadyExecutedOrInFlight($sourceId)) {
            self::fail('HOLD_TOO_LATE');
        }
        $nextEpoch = $hold->expectedLifecycleEpoch->next();
        $updated = $this->db->execute(
            'UPDATE ' . $this->db->table('sources')
            . ' SET retention_hold=?, lifecycle_epoch=?, revision=revision+1 WHERE tenant_id=? AND id=? AND lifecycle_epoch=?',
            [$hold->enabled, $nextEpoch->value, $this->tenant->value, $sourceId->value, $hold->expectedLifecycleEpoch->value],
        )->rowCount() === 1;
        if (!$updated) {
            return false;
        }
        $this->db->execute(
            'UPDATE ' . $this->db->table('resource_ledger')
            . " SET retention_hold=? WHERE tenant_id=? AND source_id=? AND owner_kind='owned' AND state NOT IN ('deleting','deleted')",
            [$hold->enabled, $this->tenant->value, $sourceId->value],
        );
        $this->db->execute(
            'UPDATE ' . $this->db->table('deletion_tasks')
            . " SET hold_reason=? WHERE tenant_id=? AND source_id=? AND status IN ('pending','unknown','unsupported')",
            [$hold->enabled ? 'legal_hold' : null, $this->tenant->value, $sourceId->value],
        );
        $event = $this->event('source', $sourceId, $nextEpoch, 'retention_hold.changed', new JsonObject([
            'sourceId' => $sourceId->value,
            'retentionHold' => $hold->enabled,
        ]));
        $this->outbox->append($event);
        $w = $event->toWire();
        $this->db->execute(
            'INSERT INTO ' . $this->db->table('lifecycle_events')
            . ' (tenant_id,id,source_id,source_version_id,type,lifecycle_epoch,payload_digest) VALUES (?,?,?,NULL,?,?,?) ON CONFLICT (tenant_id,id) DO NOTHING',
            [$this->tenant->value, $w->get('eventId'), $sourceId->value, 'retention_hold.changed', $nextEpoch->value, $w->get('payloadDigest')],
        );
        return true;
    }

    public function purgeSource(D\Scope $scope, D\PurgeRequest $request): ?D\DeletionTaskId
    {
        $this->guard($scope->tenantId, true);
        $sourceId = $request->sourceId;
        $source = $this->db->row('SELECT * FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?', [$this->tenant->value, $sourceId->value]);
        if ($source === null) {
            self::fail('resource_missing');
        }
        if ((string) $source['lifecycle_epoch'] !== $request->expectedLifecycleEpoch->value) {
            return null;
        }
        $nextEpoch = $request->expectedLifecycleEpoch->next();
        $updated = $this->db->execute(
            'UPDATE ' . $this->db->table('sources')
            . " SET lifecycle_state='deletion_requested', lifecycle_epoch=?, revision=revision+1 WHERE tenant_id=? AND id=? AND lifecycle_epoch=?",
            [$nextEpoch->value, $this->tenant->value, $sourceId->value, $request->expectedLifecycleEpoch->value],
        )->rowCount() === 1;
        if (!$updated) {
            return null;
        }
        $event = $this->event('source', $sourceId, $nextEpoch, 'source.deletion_requested', new JsonObject([
            'sourceId' => $sourceId->value,
            'lifecycleState' => 'deletion_requested',
            'lifecycleEpoch' => $nextEpoch->value,
        ]));
        $this->dependencies->invalidate(new D\LifecycleEvent($event));
        $eventId = $event->toWire()->get('eventId');
        $this->db->execute(
            'UPDATE ' . $this->db->table('source_version_state')
            . " SET usability='revoked', event_id=? WHERE tenant_id=? AND usability='usable' AND id IN (SELECT id FROM " . $this->db->table('source_versions') . ' WHERE tenant_id=? AND source_id=?)',
            [$eventId, $this->tenant->value, $this->tenant->value, $sourceId->value],
        );
        $this->fencer->fenceForSource($sourceId);
        $required = Inventory::required($this->db, $this->tenant, $sourceId);
        $taskId = new D\DeletionTaskId($this->ids->next()->value);
        $inventoryDigest = HashDomain::ResourceInventory->digest($required);
        $holdReason = $source['retention_hold'] ? 'legal_hold' : null;
        $status = $required === [] ? 'pending' : SemanticRules::deletionStatus(array_map(static fn(JsonObject $r) => $r->get('state'), $required));
        $taskWire = new JsonObject([
            'taskId' => $taskId->value,
            'tenantId' => $this->tenant->value,
            'sourceId' => $sourceId->value,
            'status' => $status,
            'requiredResources' => $required,
            'inventoryVersion' => $nextEpoch->value,
            'inventoryDigest' => $inventoryDigest,
            'holdReason' => $holdReason,
        ]);
        // An empty owned inventory is still pending, never proof of physical erasure.
        if ($required !== []) {
            $this->validator->decodeValid(Jcs::canonicalize($taskWire), 'urn:knowkit:schema:deletion-task:1.0');
        }
        $this->db->execute(
            'INSERT INTO ' . $this->db->table('deletion_tasks')
            . ' (tenant_id,id,source_id,status,required_resources_json,inventory_epoch,inventory_digest,hold_reason) VALUES (?,?,?,?,?::jsonb,?,?,?)',
            [$this->tenant->value, $taskId->value, $sourceId->value, $status, Jcs::canonicalize($required), $nextEpoch->value, $inventoryDigest, $holdReason],
        );
        // The existing inventory_resources trigger binds every frozen member to this task/source.
        return $taskId;
    }

    /**
     * @param \Closure():JsonObject $mutate
     */
    public function executeIdempotent(
        D\Scope $scope,
        D\SourceId $sourceId,
        D\Operation $operation,
        D\IdempotencyKey $key,
        JsonObject $businessFields,
        ?D\Decimal $expectedEpoch,
        \Closure $mutate,
    ): JsonObject {
        $this->guard($scope->tenantId, true);
        $this->authorize($scope, new D\ResourceRef($scope->tenantId, 'source', $sourceId), $operation);
        $fingerprint = new D\Fingerprint(HashDomain::IdempotencyRequest->digest(new JsonObject([
            'operation' => $operation->value,
            'businessFields' => $businessFields,
            'expectedRevision' => null,
            'expectedEpoch' => $expectedEpoch?->value,
        ])));
        $replay = $this->receipts->replayObject($this->tenant, $key->value, $operation->value, $fingerprint->value);
        if ($replay !== null) {
            return $replay;
        }
        $response = $mutate();
        $this->receipts->accept(
            $this->tenant,
            $this->ids->next()->value,
            $key->value,
            $operation->value,
            $fingerprint->value,
            Jcs::canonicalize($response),
            $this->clock->now(),
        );
        return $response;
    }

    public function activateSnapshot(
        D\Scope $scope,
        D\SourceVersionRef $version,
        D\SnapshotId $snapshot,
        D\Decimal $expectedLifecycleEpoch,
        D\Decimal $expectedPointerVersion,
    ): void {
        $this->guard($scope->tenantId, true);
        $scope->assertTenant($version->tenantId);
        $source = $this->getSourceState($scope, $version->sourceId);
        if ($source === null || $source->lifecycleEpoch->value !== $expectedLifecycleEpoch->value) {
            self::fail('POLICY_CHANGED', D\Outcome::Denied);
        }
        $row = $this->db->row(
            'SELECT source_id, source_digest FROM ' . $this->db->table('source_versions') . ' WHERE tenant_id=? AND id=?',
            [$this->tenant->value, $version->sourceVersionId->value],
        );
        if ($row === null || $row['source_id'] !== $version->sourceId->value || $row['source_digest'] !== $version->sourceDigest->value) {
            self::fail('immutable_conflict');
        }
        $this->switcher->activateVerified($scope, $version, $snapshot, $expectedPointerVersion);
    }

    private function authorize(D\Scope $scope, D\ResourceRef $resource, D\Operation $operation): void
    {
        $tenant = $this->policyBindings->requireReadyTenant($this->tenant);
        $kbData = $this->policyBindings->kbAllowingMissing($this->tenant, $scope->kbId, $operation === D\Operation::LifecycleDelete);
        if ($this->checkReceipt === null) {
            self::fail('policy_unknown', D\Outcome::Unknown);
        }
        $sources = [];
        if ($resource->kind === 'source') {
            $sourceEpoch = $this->policyBindings->findSourceEpoch($this->tenant, new D\SourceId($resource->id->value));
            if ($sourceEpoch !== null) {
                $sources[] = $sourceEpoch;
            }
        }
        $binding = PdoPolicyBindingReader::binding((string) $tenant['tenant_policy_epoch'], $kbData['kbEpoch'], $sources);
        ($this->checkReceipt)($scope, $resource, $operation, $binding);
    }

    private function isDeletionAlreadyExecutedOrInFlight(D\SourceId $sourceId): bool
    {
        if ($this->db->row(
            'SELECT id FROM ' . $this->db->table('resource_ledger')
            . " WHERE tenant_id=? AND source_id=? AND owner_kind='owned' AND state IN ('deleting','deleted') LIMIT 1",
            [$this->tenant->value, $sourceId->value],
        ) !== null) {
            return true;
        }
        if ($this->db->row(
            'SELECT a.id FROM ' . $this->db->table('deletion_attempts') . ' a JOIN '
            . $this->db->table('resource_ledger') . ' r ON r.tenant_id=a.tenant_id AND r.id=a.resource_id'
            . " WHERE a.tenant_id=? AND r.source_id=? AND (a.in_flight OR a.result IN ('deleted','absent','unknown')) LIMIT 1",
            [$this->tenant->value, $sourceId->value],
        ) !== null) {
            return true;
        }
        return $this->db->row(
            'SELECT id FROM ' . $this->db->table('deletion_tasks')
            . " WHERE tenant_id=? AND source_id=? AND status IN ('done','partial') LIMIT 1",
            [$this->tenant->value, $sourceId->value],
        ) !== null;
    }

    private function event(string $aggregateType, D\Ulid $aggregateId, D\Decimal $aggregateVersion, string $type, JsonObject $payload): D\DomainEvent
    {
        return ($this->createEvent)($this->tenant, $aggregateType, $aggregateId, $aggregateVersion, $type, $payload);
    }

    private function guard(D\TenantId $tenant, bool $write): void
    {
        if (!$tenant->equals($this->tenant)) {
            self::fail('scope_mismatch', D\Outcome::Denied);
        }
        $this->tx->requireTenant($tenant, $write);
    }

    private static function fail(string $code, D\Outcome $outcome = D\Outcome::Incompatible): never
    {
        throw new D\DomainFailure($outcome, $code);
    }
}
