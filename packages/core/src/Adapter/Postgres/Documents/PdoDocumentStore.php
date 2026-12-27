<?php
declare(strict_types=1);
namespace KnowKit\Adapter\Postgres\Documents;

use KnowKit\Adapter\Postgres\Catalog\{Connection, PdoCatalogTransaction};
use KnowKit\Adapter\Postgres\Support\PgTime;
use KnowKit\Domain\{Decimal, DocumentId, DocumentRevisionRef, DomainFailure, IrDocument, LocalId, Outcome, Parents, ResourceId, ResourceRef, TenantId, Ulid, UtcInstant};
use KnowKit\Domain\Contract\{Jcs, JsonObject, StrictJson};
use KnowKit\Port\Outbox;

/**
 * Immutable revision bundle. One schema-bound IR maps to one explicit logical document.
 * Caller owns the guarded short SQL transaction and must let failures roll it back.
 * Asset source_locators_json retains a singleton array of the original IR AssetRef;
 * local asset ID, original digest, page and bbox remain bound to the canonical IR.
 * Origin/parent/resource/ULID allocation is explicit adapter metadata, never guessed.
 * getRefs returns internal metadata only; disclosure still owns fresh access checks.
 */
final readonly class PdoDocumentStore
{
    private PdoRevisionLineage $lineage;

    /** @param \Closure(TenantId,string,Ulid,Decimal,string,JsonObject):\KnowKit\Domain\DomainEvent $createEvent Local event assembly only. */
    public function __construct(private Connection $db, private PdoCatalogTransaction $tx, private Outbox $outbox, private \Closure $createEvent)
    {
        if ($db !== $tx->db) { throw new \InvalidArgumentException('Shared transaction required'); }
        $this->lineage = new PdoRevisionLineage($db, $tx);
    }

    /** Preload/verify bytes before this call; this primitive neither grants publication nor performs blob I/O. */
    public function save(TenantId $tenant, DocumentRevisionRef $revision, IrDocument $document, DocumentStorage $storage, Parents $parents): StoredDocument
    {
        $this->tx->requireTenant($tenant, true);
        if (!$revision->sourceRef->tenantId->equals($tenant) || !$parents->tenantId->equals($tenant)) { self::fail('scope_mismatch', Outcome::Denied); }
        if (strlen($document->canonical()) > 67108864) { self::fail('document_too_large'); }
        $ir = $document->toWire();
        if ($ir->get('tenantId') !== $tenant->value) { self::fail('scope_mismatch', Outcome::Denied); }
        if ($ir->get('sourceVersionId') !== $revision->sourceRef->sourceVersionId->value
            || Jcs::canonicalize($ir->get('parserSignature')) !== Jcs::canonicalize($revision->parserSignature->toWire())
            || hash('sha256', $document->canonical()) !== $revision->irDigest->value) { self::fail('immutable_conflict'); }
        foreach (['pages' => 'pageId', 'segments' => 'segmentId', 'blocks' => 'blockId', 'assets' => 'assetId'] as $collection => $key) {
            $ids = array_map(static fn(JsonObject $v): string => $v->get($key), $ir->get($collection));
            $actual = array_map('strval', array_keys($storage->$collection));
            sort($ids, SORT_STRING); sort($actual, SORT_STRING);
            if ($ids !== $actual) { self::fail('storage_inventory_mismatch'); }
        }
        $this->lineage->register($revision, $parents);
        $requiredResources = [[$storage->irResourceId->value, $revision->irDigest->value, (string) strlen($document->canonical())]];
        foreach (['pages', 'segments'] as $collection) {
            $key = $collection === 'pages' ? 'pageId' : 'segmentId';
            foreach ($ir->get($collection) as $unit) {
                $requiredResources[] = [
                    $storage->$collection[$unit->get($key)]->textResourceId->value,
                    $unit->get('textDigest'),
                    (string) strlen($unit->get('text')),
                ];
            }
        }
        foreach ($ir->get('assets') as $asset) {
            $requiredResources[] = [
                $storage->assets[$asset->get('assetId')]->resourceId->value,
                $asset->get('digest'),
                $asset->get('byteLength'),
            ];
        }
        $this->assertResources($tenant, $revision, $requiredResources);
        $coverage = $ir->get('coverage');
        $inserted = $this->insert('document_revisions', [
            'tenant_id' => $tenant->value, 'id' => $revision->documentRevisionId->value, 'source_version_id' => $revision->sourceRef->sourceVersionId->value,
            'parser_name' => $revision->parserSignature->name, 'parser_version' => $revision->parserSignature->version,
            'profile_digest' => $revision->parserSignature->profileDigest->value, 'ir_schema' => $ir->get('schemaVersion'), 'ir_digest' => $revision->irDigest->value,
            'ir_resource_id' => $storage->irResourceId->value, 'coverage_state' => $coverage->get('state'), 'coverage_json' => Jcs::canonicalize($coverage),
            'created_at' => $storage->createdAt->value]);
        $oldDocuments = $this->db->execute('SELECT id FROM ' . $this->db->table('documents') . ' WHERE tenant_id=? AND revision_id=?',
            [$tenant->value, $revision->documentRevisionId->value])->fetchAll(\PDO::FETCH_COLUMN);
        if ($oldDocuments !== [] && $oldDocuments !== [$storage->documentId->value]) { self::fail('immutable_conflict'); }
        $this->insert('documents', ['tenant_id' => $tenant->value, 'id' => $storage->documentId->value,
            'revision_id' => $revision->documentRevisionId->value, 'logical_path' => $storage->logicalPath]);
        $pageRows = [];
        foreach ($ir->get('pages') as $page) {
            $unit = $storage->pages[$page->get('pageId')];
            $pageRows[] = [
                'id' => $unit->id->value,
                'local_page_id' => $page->get('pageId'),
                'physical_no' => $page->get('physicalNo'),
                'printed_label' => $page->get('printedLabel'),
                'text_resource_id' => $unit->textResourceId->value,
                'text_digest' => $page->get('textDigest'),
                'status' => $page->get('status'),
            ];
        }
        $this->insertPagesBatch($tenant->value, $storage->documentId->value, $pageRows);

        $segmentRows = [];
        foreach ($ir->get('segments') as $order => $segment) {
            $unit = $storage->segments[$segment->get('segmentId')];
            $segmentRows[] = [
                'id' => $unit->id->value,
                'local_segment_id' => $segment->get('segmentId'),
                'text_resource_id' => $unit->textResourceId->value,
                'text_digest' => $segment->get('textDigest'),
                'status' => $segment->get('status'),
                'logical_order' => $order,
            ];
        }
        $this->insertSegmentsBatch($tenant->value, $storage->documentId->value, $segmentRows);

        // SQL parent FKs are immediate. Insert parents by BFS depth level without rewriting reading_order.
        $blocks = $children = [];
        $level = [];
        foreach ($ir->get('blocks') as $block) {
            $id = $block->get('blockId');
            $blocks[$id] = $block;
            if ($block->get('parentId') === null) {
                $level[] = $id;
            } else {
                $children[$block->get('parentId')][] = $id;
            }
        }
        $visited = 0;
        while ($level !== []) {
            $levelRows = [];
            $nextLevel = [];
            foreach ($level as $id) {
                $visited++;
                $block = $blocks[$id];
                $parent = $block->get('parentId');
                $levelRows[] = [
                    'id' => $storage->blocks[$id]->value,
                    'local_block_id' => $id,
                    'parent_block_id' => $parent === null ? null : $storage->blocks[$parent]->value,
                    'kind' => $block->get('kind'),
                    'origin' => $block->get('origin'),
                    'provenance_json' => Jcs::canonicalize($block->get('provenance')),
                    'reading_order' => $block->get('order'),
                    'spans_json' => Jcs::canonicalize($block->get('spans')),
                    'structure_json' => Jcs::canonicalize($block->without('spans')->without('provenance')),
                ];
                foreach ($children[$id] ?? [] as $child) {
                    $nextLevel[] = $child;
                }
            }
            $this->insertBlocksBatch($tenant->value, $revision->documentRevisionId->value, $storage->documentId->value, $levelRows);
            $level = $nextLevel;
        }
        if ($visited !== count($blocks)) { self::fail('reference_cycle'); }

        $assetRows = [];
        foreach ($ir->get('assets') as $asset) {
            $meta = $storage->assets[$asset->get('assetId')];
            $parent = $meta->parentBlockId?->value;
            if ($parent !== null && (!isset($blocks[$parent]) || !in_array($asset->get('assetId'), $blocks[$parent]->get('assetRefs') ?? [], true))) {
                self::fail('asset_parent_mismatch');
            }
            $assetRows[] = [
                'id' => $meta->id->value,
                'resource_id' => $meta->resourceId->value,
                'media_type' => $asset->get('mediaType'),
                'source_locators_json' => Jcs::canonicalize([$asset]),
                'origin' => $meta->origin,
                'parent_block_id' => $parent === null ? null : $storage->blocks[$parent]->value,
            ];
        }
        $this->insertAssetsBatch($tenant->value, $revision->documentRevisionId->value, $assetRows);

        if ($inserted) {
            $this->outbox->append(($this->createEvent)($tenant, 'document_revision', $revision->documentRevisionId, new Decimal('0'),
                'document_revision.accepted', $revision->toWire()->without('tenantId')));
        }
        return new StoredDocument($revision, $storage, $parents);
    }

    public function getRefs(TenantId $tenant, DocumentRevisionRef $revision): ?StoredDocument
    {
        $this->tx->requireTenant($tenant);
        if (!$revision->sourceRef->tenantId->equals($tenant)) { self::fail('scope_mismatch', Outcome::Denied); }
        $row = $this->db->row('SELECT * FROM ' . $this->db->table('document_revisions') . ' WHERE tenant_id=? AND id=?',
            [$tenant->value, $revision->documentRevisionId->value]);
        if ($row === null) { return null; }
        if (Jcs::canonicalize($this->lineage->revisionWire($tenant, $revision->documentRevisionId->value)) !== Jcs::canonicalize($revision->toWire())) { self::fail('immutable_conflict'); }
        $this->lineage->assertUsable($tenant, new Parents($tenant, [new ResourceRef($tenant, 'document_revision', $revision->documentRevisionId)]));
        $docs = $this->db->execute('SELECT * FROM ' . $this->db->table('documents') . ' WHERE tenant_id=? AND revision_id=?',
            [$tenant->value, $revision->documentRevisionId->value])->fetchAll(\PDO::FETCH_ASSOC);
        if (count($docs) !== 1) { self::fail('document_inventory_mismatch'); }
        $doc = $docs[0]; $pages = $segments = $blocks = $assets = $localBlocks = [];
        foreach (['pages' => 'local_page_id', 'segments' => 'local_segment_id'] as $table => $key) {
            foreach ($this->db->execute('SELECT * FROM ' . $this->db->table($table) . ' WHERE tenant_id=? AND document_id=?',
                [$tenant->value, $doc['id']])->fetchAll(\PDO::FETCH_ASSOC) as $unit) {
                ${$table}[$unit[$key]] = new UnitStorage(new Ulid($unit['id']), new ResourceId($unit['text_resource_id']));
            }
        }
        foreach ($this->db->execute('SELECT id,local_block_id FROM ' . $this->db->table('blocks') . ' WHERE tenant_id=? AND revision_id=? AND document_id=?',
            [$tenant->value, $revision->documentRevisionId->value, $doc['id']])->fetchAll(\PDO::FETCH_ASSOC) as $block) {
            $blocks[$block['local_block_id']] = new Ulid($block['id']); $localBlocks[$block['id']] = $block['local_block_id'];
        }
        foreach ($this->db->execute('SELECT * FROM ' . $this->db->table('assets') . ' WHERE tenant_id=? AND revision_id=?',
            [$tenant->value, $revision->documentRevisionId->value])->fetchAll(\PDO::FETCH_ASSOC) as $asset) {
            $locators = StrictJson::decode($asset['source_locators_json']);
            if (!is_array($locators) || count($locators) !== 1 || !$locators[0] instanceof JsonObject || !is_string($locators[0]->get('assetId'))) {
                self::fail('asset_inventory_mismatch');
            }
            $parent = $asset['parent_block_id'];
            if ($parent !== null && !isset($localBlocks[$parent])) { self::fail('asset_parent_mismatch'); }
            $id = $locators[0]->get('assetId');
            if (isset($assets[$id])) { self::fail('asset_inventory_mismatch'); }
            $assets[$id] = new AssetStorage(new Ulid($asset['id']), new ResourceId($asset['resource_id']), $asset['origin'],
                $parent === null ? null : new LocalId($localBlocks[$parent]));
        }
        return new StoredDocument($revision, new DocumentStorage(new DocumentId($doc['id']), $doc['logical_path'], new ResourceId($row['ir_resource_id']),
            PgTime::instant((string) $row['created_at']), $pages, $segments, $blocks, $assets), $this->lineage->parents($tenant, $revision->documentRevisionId->value));
    }

    /** @param list<array{0: string, 1: string, 2: string}> $expected */
    private function assertResources(TenantId $tenant, DocumentRevisionRef $revision, array $expected): void
    {
        if ($expected === []) {
            return;
        }
        $byId = [];
        foreach ($expected as [$id, $digest, $length]) {
            if (isset($byId[$id]) && $byId[$id] !== [$digest, $length]) {
                self::fail('canonical_resource_required');
            }
            $byId[$id] = [$digest, $length];
        }
        $ids = array_keys($byId);
        $stmt = $this->db->execute(
            'SELECT id, digest, byte_length FROM ' . $this->db->table('resource_ledger')
            . " WHERE tenant_id=? AND source_id=? AND state='accepted'"
            . ' AND id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))',
            [$tenant->value, $revision->sourceRef->sourceId->value, json_encode($ids, JSON_THROW_ON_ERROR)],
        );
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $found = [];
        foreach ($rows as $row) {
            $found[(string) $row['id']] = [(string) $row['digest'], (string) $row['byte_length']];
        }
        foreach ($byId as $id => $want) {
            if (($found[$id] ?? null) !== $want) {
                self::fail('canonical_resource_required');
            }
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function insertPagesBatch(string $tenantId, string $documentId, array $rows): void
    {
        if ($rows === []) { return; }
        $sql = 'INSERT INTO ' . $this->db->table('pages')
            . ' (tenant_id,id,document_id,local_page_id,physical_no,printed_label,text_resource_id,text_digest,status,width_millionths,height_millionths)'
            . ' SELECT ?,r.id,?,r.local_page_id,r.physical_no,r.printed_label,r.text_resource_id,r.text_digest,r.status,NULL,NULL'
            . ' FROM jsonb_to_recordset(?::jsonb) AS r('
            . 'id text,local_page_id text,physical_no bigint,printed_label text,text_resource_id text,text_digest text,status text)'
            . ' ON CONFLICT DO NOTHING RETURNING id';
        foreach (array_chunk($rows, 512) as $batch) {
            $stmt = $this->db->execute($sql, [$tenantId, $documentId, json_encode($batch, JSON_THROW_ON_ERROR)]);
            $inserted = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            $stmt->closeCursor();
            if (count($inserted) < count($batch)) {
                $this->verifyConflicts('pages', $tenantId, $batch, $inserted, [
                    'document_id' => $documentId, 'width_millionths' => null, 'height_millionths' => null,
                ]);
            }
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function insertSegmentsBatch(string $tenantId, string $documentId, array $rows): void
    {
        if ($rows === []) { return; }
        $sql = 'INSERT INTO ' . $this->db->table('segments')
            . ' (tenant_id,id,document_id,local_segment_id,text_resource_id,text_digest,status,logical_order)'
            . ' SELECT ?,r.id,?,r.local_segment_id,r.text_resource_id,r.text_digest,r.status,r.logical_order'
            . ' FROM jsonb_to_recordset(?::jsonb) AS r('
            . 'id text,local_segment_id text,text_resource_id text,text_digest text,status text,logical_order integer)'
            . ' ON CONFLICT DO NOTHING RETURNING id';
        foreach (array_chunk($rows, 512) as $batch) {
            $stmt = $this->db->execute($sql, [$tenantId, $documentId, json_encode($batch, JSON_THROW_ON_ERROR)]);
            $inserted = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            $stmt->closeCursor();
            if (count($inserted) < count($batch)) {
                $this->verifyConflicts('segments', $tenantId, $batch, $inserted, ['document_id' => $documentId]);
            }
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function insertBlocksBatch(string $tenantId, string $revisionId, string $documentId, array $rows): void
    {
        if ($rows === []) { return; }
        $sql = 'INSERT INTO ' . $this->db->table('blocks')
            . ' (tenant_id,id,revision_id,document_id,local_block_id,parent_block_id,kind,origin,provenance_json,reading_order,spans_json,structure_json)'
            . ' SELECT ?,r.id,?,?,r.local_block_id,r.parent_block_id,r.kind,r.origin,r.provenance_json::jsonb,r.reading_order,r.spans_json::jsonb,r.structure_json::jsonb'
            . ' FROM jsonb_to_recordset(?::jsonb) AS r('
            . 'id text,local_block_id text,parent_block_id text,kind text,origin text,provenance_json text,reading_order bigint,spans_json text,structure_json text)'
            . ' ON CONFLICT DO NOTHING RETURNING id';
        foreach (array_chunk($rows, 512) as $batch) {
            $stmt = $this->db->execute($sql, [$tenantId, $revisionId, $documentId, json_encode($batch, JSON_THROW_ON_ERROR)]);
            $inserted = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            $stmt->closeCursor();
            if (count($inserted) < count($batch)) {
                $this->verifyConflicts('blocks', $tenantId, $batch, $inserted, [
                    'revision_id' => $revisionId, 'document_id' => $documentId,
                ]);
            }
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function insertAssetsBatch(string $tenantId, string $revisionId, array $rows): void
    {
        if ($rows === []) { return; }
        $sql = 'INSERT INTO ' . $this->db->table('assets')
            . ' (tenant_id,id,revision_id,resource_id,media_type,source_locators_json,origin,parent_block_id)'
            . ' SELECT ?,r.id,?,r.resource_id,r.media_type,r.source_locators_json::jsonb,r.origin,r.parent_block_id'
            . ' FROM jsonb_to_recordset(?::jsonb) AS r('
            . 'id text,resource_id text,media_type text,source_locators_json text,origin text,parent_block_id text)'
            . ' ON CONFLICT DO NOTHING RETURNING id';
        foreach (array_chunk($rows, 512) as $batch) {
            $stmt = $this->db->execute($sql, [$tenantId, $revisionId, json_encode($batch, JSON_THROW_ON_ERROR)]);
            $inserted = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            $stmt->closeCursor();
            if (count($inserted) < count($batch)) {
                $this->verifyConflicts('assets', $tenantId, $batch, $inserted, ['revision_id' => $revisionId]);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $batch
     * @param array<int|string, mixed> $insertedIds
     * @param array<string, mixed> $fixedColumns
     */
    private function verifyConflicts(string $table, string $tenantId, array $batch, array $insertedIds, array $fixedColumns): void
    {
        $insertedSet = [];
        foreach ($insertedIds as $id) {
            $insertedSet[(string) $id] = true;
        }
        $seenBatchIds = [];
        $conflictRows = [];
        $conflictIds = [];
        foreach ($batch as $item) {
            $id = (string) $item['id'];
            $duplicateInBatch = isset($seenBatchIds[$id]);
            $seenBatchIds[$id] = true;
            if (!isset($insertedSet[$id]) || $duplicateInBatch) {
                $conflictRows[] = $item;
                $conflictIds[$id] = true;
            }
        }
        if ($conflictRows === []) {
            return;
        }
        $stmt = $this->db->execute(
            'SELECT * FROM ' . $this->db->table($table)
            . ' WHERE tenant_id=? AND id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))',
            [$tenantId, json_encode(array_keys($conflictIds), JSON_THROW_ON_ERROR)],
        );
        $existing = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $existing[(string) $row['id']] = $row;
        }
        $stmt->closeCursor();
        foreach ($conflictRows as $item) {
            $id = (string) $item['id'];
            $row = $existing[$id] ?? null;
            if ($row === null) { self::fail('immutable_conflict'); }
            $expected = ['tenant_id' => $tenantId] + $fixedColumns + $item;
            $this->assertRowMatches($row, $expected);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $values
     */
    private function assertRowMatches(array $row, array $values): void
    {
        foreach ($values as $key => $value) {
            if (str_ends_with($key, '_json')) {
                if (Jcs::canonicalize(StrictJson::decode($row[$key], 67108864)) !== $value) { self::fail('immutable_conflict'); }
            } elseif ($key === 'created_at') {
                if (!PgTime::equals((string) $row[$key], (string) $value)) { self::fail('immutable_conflict'); }
            } elseif ($value === null ? $row[$key] !== null : (string) $row[$key] !== (string) $value) { self::fail('immutable_conflict'); }
        }
    }

    /** @param array<string, mixed> $values */
    private function insert(string $table, array $values): bool
    {
        $columns = array_keys($values);
        $inserted = $this->db->execute('INSERT INTO ' . $this->db->table($table) . '(' . implode(',', $columns) . ') VALUES (' .
            implode(',', array_fill(0, count($columns), '?')) . ') ON CONFLICT DO NOTHING', array_values($values))->rowCount() === 1;
        if ($inserted) { return true; }
        $row = $this->db->row('SELECT * FROM ' . $this->db->table($table) . ' WHERE tenant_id=? AND id=?', [$values['tenant_id'], $values['id']]);
        if ($row === null) { self::fail('immutable_conflict'); }
        $this->assertRowMatches($row, $values);
        return false;
    }

    private static function fail(string $code, Outcome $outcome = Outcome::Incompatible): never { throw new DomainFailure($outcome, $code); }
}
