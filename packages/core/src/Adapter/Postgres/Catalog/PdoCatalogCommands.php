<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Catalog;

use KnowKit\Adapter\Postgres\Deletion\Inventory;
use KnowKit\Adapter\Postgres\Support\{PdoIdempotencyReceipts, PdoPolicyBindingReader};
use KnowKit\Domain\{AddMembership, BlobRef, Collection, CreateCollection, CreateKB, Decimal, DomainFailure, Fingerprint, KnowledgeBase, MutationContext, Operation, Outcome, RegisterSource, ResourceRef, Scope, Source, SourceDigest, SourceId, SourceLifecycleState, SourceMembership, SourceVersion, SourceVersionId, SourceVersionRef, Uint64, UtcInstant};
use KnowKit\Domain\Contract\{HashDomain, Jcs, JsonObject};
use KnowKit\Port\{CatalogCommandRepository, Clock, IdGenerator, KnowledgeBaseRemovalRepository, SourceCommandRepository};

/** Internal authorized, idempotent command writer backing PdoCatalogRepository. */
final readonly class PdoCatalogCommands implements CatalogCommandRepository, SourceCommandRepository, KnowledgeBaseRemovalRepository
{
    private PdoIdempotencyReceipts $receipts;
    private PdoPolicyBindingReader $policyBindings;

    /**
     * @param \Closure(Scope,ResourceRef,Operation,JsonObject):void $checkReceipt local, preloaded receipt validation only
     */
    public function __construct(
        private Connection $db,
        private PdoCatalogTransaction $transaction,
        private PdoCatalogQueries $queries,
        private PdoCatalogSeedWriter $seeds,
        private \Closure $checkReceipt,
        private Clock $clock,
        private IdGenerator $ids,
    ) {
        $this->receipts = new PdoIdempotencyReceipts($db);
        $this->policyBindings = new PdoPolicyBindingReader($db);
    }

    public function createKnowledgeBase(Scope $access, CreateKB $command, MutationContext $context): KnowledgeBase
    {
        $digest = $command->requestDigest($access, $context);
        [, $existing] = $this->authorize($access, new ResourceRef($access->tenantId, 'knowledge_base', $command->kbId), Operation::CatalogCreate);
        $replay = $this->replay($access, $context, Operation::CatalogCreate, $digest);
        if ($replay !== null) {
            return CatalogRowHydrator::kb($replay);
        }
        $context->assertExpected(new Decimal('0'), new Decimal('0'));
        if ($existing !== null) {
            self::fail('identity_exists');
        }
        $kb = new KnowledgeBase(
            $access->tenantId,
            $command->kbId,
            new Decimal('0'),
            null,
            new Decimal('0'),
            $command->name,
            new Decimal('0'),
            $command->policyRef,
            $command->defaultRetrievalProfile,
            $command->coveragePolicy,
        );
        $this->seeds->insertKb($access->tenantId, $kb);
        $row = $this->db->row(
            'SELECT * FROM ' . $this->db->table('knowledge_bases') . ' WHERE tenant_id=? AND id=?',
            [$access->tenantId->value, $command->kbId->value],
        );
        if ($row === null) {
            self::fail('resource_missing');
        }
        $this->accept($access, $context, Operation::CatalogCreate, $digest, $row);
        return $kb;
    }

    public function createCollection(Scope $access, CreateCollection $command, MutationContext $context): Collection
    {
        $digest = $command->requestDigest($access, $context);
        [, $kb] = $this->authorize($access, new ResourceRef($access->tenantId, 'knowledge_base', $access->kbId), Operation::CollectionCreate);
        if ($command->parentId !== null) {
            $this->authorize($access, new ResourceRef($access->tenantId, 'collection', $command->parentId), Operation::CollectionCreate);
        }
        $replay = $this->replay($access, $context, Operation::CollectionCreate, $digest);
        if ($replay !== null) {
            return CatalogRowHydrator::collection($replay);
        }
        if ($kb === null) {
            self::fail('resource_missing');
        }
        $context->assertExpected($kb->revision, $kb->policyEpoch);
        if ($this->queries->getCollection($access->tenantId, $access->kbId, $command->collectionId) !== null) {
            self::fail('identity_exists');
        }
        $collection = new Collection($access->tenantId, $access->kbId, $command->collectionId, $command->parentId, new Decimal('0'), $command->metadata);
        $this->seeds->insertCollection($access->tenantId, $collection);
        $this->bump($access, $kb);
        $row = $this->db->row(
            'SELECT * FROM ' . $this->db->table('collections') . ' WHERE tenant_id=? AND id=?',
            [$access->tenantId->value, $command->collectionId->value],
        );
        if ($row === null) {
            self::fail('resource_missing');
        }
        $this->accept($access, $context, Operation::CollectionCreate, $digest, $row);
        return $collection;
    }

    public function addMembership(Scope $access, AddMembership $command, MutationContext $context): SourceMembership
    {
        $digest = $command->requestDigest($access, $context);
        $source = $this->queries->getSource($access->tenantId, $command->sourceId);
        if ($source === null) {
            self::fail('resource_missing');
        }
        $this->authorize($access, new ResourceRef($access->tenantId, 'knowledge_base', $access->kbId), Operation::MembershipMutate);
        if ($command->collectionId !== null) {
            $this->authorize($access, new ResourceRef($access->tenantId, 'collection', $command->collectionId), Operation::MembershipMutate);
            if ($this->queries->getCollection($access->tenantId, $access->kbId, $command->collectionId) === null) {
                self::fail('collection_parent_missing');
            }
        }
        [, $kb] = $this->authorize(
            $access,
            new ResourceRef($access->tenantId, 'source', $command->sourceId),
            Operation::MembershipMutate,
            [self::sourceEpochWire($source)],
        );
        $this->assertSourceActiveAndUntombstoned($access, $source);
        $replay = $this->replay($access, $context, Operation::MembershipMutate, $digest);
        if ($replay !== null) {
            return CatalogRowHydrator::membership($replay);
        }
        if ($kb === null) {
            self::fail('resource_missing');
        }
        $context->assertExpected($kb->revision, $kb->policyEpoch);
        $membership = new SourceMembership($access->tenantId, $access->kbId, $command->collectionId, $command->sourceId, new Decimal('0'), $command->metadata);
        $this->seeds->insertMembership($access->tenantId, $membership);
        $this->bump($access, $kb);
        $row = $this->db->row(
            'SELECT * FROM ' . $this->db->table('source_memberships') . ' WHERE tenant_id=? AND source_id=? AND kb_id=? AND collection_id IS NOT DISTINCT FROM ?',
            [$access->tenantId->value, $command->sourceId->value, $access->kbId->value, $command->collectionId?->value],
        );
        if ($row === null) {
            self::fail('resource_missing');
        }
        $this->accept($access, $context, Operation::MembershipMutate, $digest, $row);
        return $membership;
    }

    /** @return list<string> */
    public function removeKnowledgeBase(Scope $scope, MutationContext $context): array
    {
        $operation = Operation::LifecycleDelete;
        $digest = $context->requestDigest($operation, new JsonObject([
            'tenantId' => $scope->tenantId->value,
            'kbId' => $scope->kbId->value,
            'kind' => 'knowledge_base',
        ]));
        [, $kb] = $this->authorize($scope, new ResourceRef($scope->tenantId, 'knowledge_base', $scope->kbId), $operation);
        $replay = $this->replay($scope, $context, $operation, $digest);
        if ($replay !== null) {
            /** @var list<string> */
            return $replay['tasks'];
        }
        if ($kb === null) {
            self::fail('resource_missing');
        }
        $context->assertExpected($kb->revision, $kb->policyEpoch);
        $rows = $this->db->execute(
            'SELECT DISTINCT source_id FROM ' . $this->db->table('source_memberships') . ' WHERE tenant_id=? AND kb_id=? ORDER BY source_id',
            [$scope->tenantId->value, $scope->kbId->value],
        )->fetchAll(\PDO::FETCH_COLUMN);
        $tasks = [];
        foreach ($rows as $id) {
            $sourceId = new SourceId((string) $id);
            $source = $this->queries->getSource($scope->tenantId, $sourceId);
            if ($source === null) {
                self::fail('resource_missing');
            }
            $this->authorize(
                $scope,
                new ResourceRef($scope->tenantId, 'source', $sourceId),
                $operation,
                [self::sourceEpochWire($source)],
            );
            $other = $this->db->row(
                'SELECT id FROM ' . $this->db->table('source_memberships') . ' WHERE tenant_id=? AND source_id=? AND kb_id<>? LIMIT 1',
                [$scope->tenantId->value, $sourceId->value, $scope->kbId->value],
            );
            if ($other !== null) {
                continue; // Source bytes may still serve another KB.
            }
            $required = Inventory::required($this->db, $scope->tenantId, $sourceId);
            if ($required === []) {
                continue; // Externally owned objects are detached, never deleted implicitly.
            }
            $task = $this->ids->next()->value;
            $inventory = HashDomain::ResourceInventory->digest($required);
            $this->db->execute(
                'INSERT INTO ' . $this->db->table('deletion_tasks') . '(tenant_id,id,source_id,status,required_resources_json,inventory_epoch,inventory_digest,hold_reason) VALUES (?,?,?,\'pending\',?::jsonb,?,?,?)',
                [
                    $scope->tenantId->value,
                    $task,
                    $sourceId->value,
                    Jcs::canonicalize($required),
                    '0',
                    $inventory,
                    $source->retentionHold ? 'legal_hold' : null,
                ],
            );
            $tasks[] = $task;
        }
        $this->db->execute(
            'DELETE FROM ' . $this->db->table('source_memberships') . ' WHERE tenant_id=? AND kb_id=?',
            [$scope->tenantId->value, $scope->kbId->value],
        );
        DomainFailure::requireWrite(
            $this->db->execute(
                'UPDATE ' . $this->db->table('knowledge_bases') . ' SET removed_at=?,revision=revision+1,kb_policy_epoch=kb_policy_epoch+1,active_snapshot_id=NULL,pointer_version=pointer_version+1 WHERE tenant_id=? AND id=? AND revision=? AND removed_at IS NULL',
                [$this->clock->now()->value, $scope->tenantId->value, $scope->kbId->value, $kb->revision->value],
            )->rowCount() === 1,
        );
        $this->accept($scope, $context, $operation, $digest, ['tasks' => $tasks]);
        return $tasks;
    }

    public function registerSourceMetadata(Scope $scope, RegisterSource $command, MutationContext $context): Source
    {
        $op = Operation::SourceRegister;
        $resource = new ResourceRef($scope->tenantId, 'source', $command->sourceId);
        $current = $this->queries->getSource($scope->tenantId, $command->sourceId);
        $sources = $current === null ? [] : [self::sourceEpochWire($current)];
        $this->authorize($scope, $resource, $op, $sources);
        $digest = $context->requestDigest($op, new JsonObject([
            'tenantId' => $scope->tenantId->value,
            'sourceId' => $command->sourceId->value,
            'ownerRef' => $command->ownerRef,
            'origin' => $command->origin,
        ]));
        $replay = $this->replay($scope, $context, $op, $digest);
        if ($replay !== null) {
            return CatalogRowHydrator::source($replay);
        }
        $context->assertExpected(new Decimal('0'), new Decimal('0'));
        if ($current !== null) {
            self::fail('identity_exists');
        }
        $source = new Source($scope->tenantId, $command->sourceId, SourceLifecycleState::Active, new Decimal('0'), new Decimal('0'), false, $command->ownerRef, $command->origin);
        $this->seeds->insertSource($scope->tenantId, $source);
        $row = $this->db->row(
            'SELECT * FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?',
            [$scope->tenantId->value, $command->sourceId->value],
        );
        if ($row === null) {
            self::fail('resource_missing');
        }
        $this->accept($scope, $context, $op, $digest, $row);
        return $source;
    }

    public function acceptSourceVersion(Scope $scope, SourceVersion $version, MutationContext $context): SourceVersion
    {
        $scope->assertTenant($version->ref->tenantId);
        $source = $this->queries->getSource($scope->tenantId, $version->ref->sourceId);
        if ($source === null) {
            self::fail('resource_missing');
        }
        $op = Operation::SourceVersionAdd;
        $this->authorize(
            $scope,
            new ResourceRef($scope->tenantId, 'source', $source->sourceId),
            $op,
            [self::sourceEpochWire($source)],
        );
        $this->assertSourceActiveAndUntombstoned($scope, $source);
        $digest = $context->requestDigest(
            $op,
            $version->ref->toWire()
                ->with('mime', $version->mime)
                ->with('rightsRef', $version->rightsRef)
                ->with('blob', new JsonObject([
                    'storageId' => $version->blob->storageId,
                    'objectVersion' => $version->blob->objectVersion,
                    'ownerKind' => $version->blob->ownerKind,
                    'byteLength' => $version->blob->byteLength->value,
                ])),
        );
        $replay = $this->replay($scope, $context, $op, $digest);
        if ($replay !== null) {
            $ref = new SourceVersionRef(
                $scope->tenantId,
                new SourceId((string) $replay['sourceId']),
                new SourceVersionId((string) $replay['sourceVersionId']),
                new SourceDigest((string) $replay['sourceDigest']),
            );
            return new SourceVersion(
                $ref,
                new BlobRef(
                    $scope->tenantId,
                    $ref->sourceId,
                    $ref->sourceDigest,
                    new Uint64((string) $replay['byteLength']),
                    (string) $replay['storageId'],
                    (string) $replay['objectVersion'],
                    (string) $replay['ownerKind'],
                ),
                (string) $replay['mime'],
                (string) $replay['rightsRef'],
                new UtcInstant((string) $replay['createdAt']),
            );
        }
        $r = $this->db->row(
            'SELECT revision FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?',
            [$scope->tenantId->value, $source->sourceId->value],
        );
        if ($r === null) {
            self::fail('resource_missing');
        }
        $context->assertExpected(new Decimal((string) $r['revision']), $source->lifecycleEpoch);
        $this->seeds->insertSourceVersion($scope->tenantId, $version, $digest);
        DomainFailure::requireWrite(
            $this->db->execute(
                'UPDATE ' . $this->db->table('sources') . ' SET revision=revision+1 WHERE tenant_id=? AND id=? AND revision=? AND lifecycle_epoch=?',
                [$scope->tenantId->value, $source->sourceId->value, $r['revision'], $source->lifecycleEpoch->value],
            )->rowCount() === 1,
        );
        $response = [
            'sourceId' => $version->ref->sourceId->value,
            'sourceVersionId' => $version->ref->sourceVersionId->value,
            'sourceDigest' => $version->ref->sourceDigest->value,
            'byteLength' => $version->blob->byteLength->value,
            'storageId' => $version->blob->storageId,
            'objectVersion' => $version->blob->objectVersion,
            'ownerKind' => $version->blob->ownerKind,
            'mime' => $version->mime,
            'rightsRef' => $version->rightsRef,
            'createdAt' => $version->createdAt->value,
        ];
        $this->accept($scope, $context, $op, $digest, $response);
        return $version;
    }

    /**
     * @param list<JsonObject> $sources
     * @return array{0: array<string, mixed>, 1: ?KnowledgeBase}
     */
    private function authorize(Scope $access, ResourceRef $resource, Operation $operation, array $sources = []): array
    {
        $this->transaction->requireTenant($access->tenantId, true);
        $tenant = $this->policyBindings->requireReadyTenant($access->tenantId);
        $kbData = $this->policyBindings->kbAllowingMissing(
            $access->tenantId,
            $access->kbId,
            $operation === Operation::LifecycleDelete,
        );
        $kb = $kbData['row'] === null ? null : CatalogRowHydrator::kb($kbData['row']);
        $binding = PdoPolicyBindingReader::binding((string) $tenant['tenant_policy_epoch'], $kbData['kbEpoch'], $sources);
        ($this->checkReceipt)($access, $resource, $operation, $binding);
        return [$tenant, $kb];
    }

    /** @return array<string, mixed>|null */
    private function replay(Scope $scope, MutationContext $context, Operation $operation, Fingerprint $digest): ?array
    {
        return $this->receipts->replayArray($scope->tenantId, $context->idempotencyKey()->value, $operation->value, $digest->value);
    }

    /** @param array<string, mixed> $response */
    private function accept(Scope $scope, MutationContext $context, Operation $operation, Fingerprint $digest, array $response): void
    {
        $this->receipts->accept(
            $scope->tenantId,
            $this->ids->next()->value,
            $context->idempotencyKey()->value,
            $operation->value,
            $digest->value,
            json_encode($response, JSON_THROW_ON_ERROR),
            $this->clock->now(),
        );
    }

    private function bump(Scope $access, KnowledgeBase $kb): void
    {
        DomainFailure::requireWrite(
            $this->db->execute(
                'UPDATE ' . $this->db->table('knowledge_bases') . ' SET revision=revision+1,kb_policy_epoch=kb_policy_epoch+1 WHERE tenant_id=? AND id=? AND revision=?',
                [$access->tenantId->value, $kb->kbId->value, $kb->revision->value],
            )->rowCount() === 1,
        );
    }

    private function assertSourceActiveAndUntombstoned(Scope $scope, Source $source): void
    {
        if (
            $source->lifecycleState !== SourceLifecycleState::Active
            || $this->db->row(
                'SELECT id FROM ' . $this->db->table('tombstones') . ' WHERE tenant_id=? AND source_id=?',
                [$scope->tenantId->value, $source->sourceId->value],
            ) !== null
        ) {
            self::fail('source_revoked', Outcome::Denied);
        }
    }

    private static function sourceEpochWire(Source $source): JsonObject
    {
        return new JsonObject([
            'sourceId' => $source->sourceId->value,
            'sourcePolicyEpoch' => $source->sourcePolicyEpoch->value,
            'lifecycleEpoch' => $source->lifecycleEpoch->value,
        ]);
    }

    private static function fail(string $code = 'immutable_conflict', Outcome $outcome = Outcome::Incompatible): never
    {
        throw new DomainFailure($outcome, $code);
    }
}
