<?php
declare(strict_types=1);
namespace KnowKit\Adapter\Lexical;

use KnowKit\Adapter\Postgres\Catalog\{Connection, PdoCatalogTransaction};
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\{ContractValidator, HashDomain, Jcs, JsonObject, StrictJson};
use KnowKit\Port\{IdGenerator, LexicalIndex};

/** PostgreSQL FTS simple v1. Immutable resolution/deterministic order adapt AgenTools Service;
 * positive-only matches adapt DeepTutor _MatchedOnlyRetriever (f7aed074), Apache-2.0;
 * license and notices: docs/architecture/third-party/DeepTutor-{LICENSE.txt,THIRD_PARTY_NOTICES.md}.
 * Modified for SQL isolation and mandatory failure semantics. No donor runtime dependency.
 * Provenance: tests/retrieval/lexical/evidence/P2.8-reuse.json.
 */
final readonly class PdoLexicalIndex implements LexicalIndex
{
    public const PROFILE = 'postgres-fts-simple-v1';
    private SealedManifest $manifests;
    private LexicalProfileConfig $config;

    public function __construct(
        private Connection $db,
        private PdoCatalogTransaction $transaction,
        private ContractValidator $validator,
        private CanonicalChunkSets $canonical,
        private IdGenerator $ids,
        ?LexicalProfileConfig $config = null,
    ) {
        if ($transaction->db !== $db) { throw new \InvalidArgumentException('One bound catalog connection required'); }
        $this->manifests = new SealedManifest();
        $this->config = $config ?? new LexicalProfileConfig();
    }

    public function profileConfig(): LexicalProfileConfig
    {
        return $this->config;
    }

    /** Caller owns transaction and tenant update guard; buffers are loaded before entering it.
     * Receipt binds the indexed chunkset manifest, available before generation sealing.
     */
    public function index(D\GenerationId $generationId, D\ChunkSet $chunkSet): D\IndexReceipt
    {
        $source = $chunkSet->revisionRef->sourceRef; $tenant = $source->tenantId;
        $this->transaction->requireTenant($tenant, true);
        $canonical = $this->canonical->get($tenant, $chunkSet->chunkSetId);
        if (!$canonical->chunkSet->equals($chunkSet)) { self::invalid('immutable_conflict'); }
        $g = $this->db->row('SELECT state,profile_id,embedding_space_digest FROM ' . $this->db->table('index_generations') .
            ' WHERE tenant_id=? AND id=? FOR UPDATE', [$tenant->value, $generationId->value]);
        if ($g === null) { self::invalid('generation_missing'); }
        if ($g['state'] !== 'building') { self::invalid('generation_sealed'); }
        if ($g['profile_id'] !== $this->config->profileId || $g['embedding_space_digest'] !== null) { self::invalid('profile_incompatible'); }
        $set = $this->db->row('SELECT cs.manifest_digest,cs.chunker_signature,r.*,v.source_id,v.source_digest FROM ' . $this->db->table('chunk_sets') .
            ' cs JOIN ' . $this->db->table('document_revisions') . ' r ON r.tenant_id=cs.tenant_id AND r.id=cs.revision_id JOIN ' .
            $this->db->table('source_versions') . ' v ON v.tenant_id=r.tenant_id AND v.id=r.source_version_id WHERE cs.tenant_id=? AND cs.id=?',
            [$tenant->value, $chunkSet->chunkSetId->value]);
        $r = $chunkSet->revisionRef;
        if ($set === null || $set['manifest_digest'] !== $canonical->manifestDigest->value
            || Jcs::canonicalize(StrictJson::decode($set['chunker_signature'])) !== Jcs::canonicalize($chunkSet->chunkerSignature->toWire())
            || $set['id'] !== $r->documentRevisionId->value || $set['ir_digest'] !== $r->irDigest->value
            || $set['source_id'] !== $source->sourceId->value || $set['source_version_id'] !== $source->sourceVersionId->value
            || $set['source_digest'] !== $source->sourceDigest->value || $set['parser_name'] !== $r->parserSignature->name
            || $set['parser_version'] !== $r->parserSignature->version || $set['profile_digest'] !== $r->parserSignature->profileDigest->value) { self::invalid(); }
        $rows = $this->db->execute('SELECT c.*,b.digest payload_digest,b.byte_length payload_length,b.state payload_state,b.source_id payload_source FROM ' .
            $this->db->table('chunks') . ' c JOIN ' . $this->db->table('resource_ledger') .
            ' b ON b.tenant_id=c.tenant_id AND b.id=c.canonical_payload_ref WHERE c.tenant_id=? AND c.chunk_set_id=? ORDER BY c.id',
            [$tenant->value, $chunkSet->chunkSetId->value])->fetchAll(\PDO::FETCH_ASSOC);
        $persisted = array_column($rows, null, 'id');
        if (count($persisted) !== count($chunkSet->chunks)) { self::invalid(); }
        foreach ($chunkSet->chunks as $chunk) {
            $row = $persisted[$chunk->ref->chunkId->value] ?? null;
            $spans = array_map(static fn(D\Span $s): JsonObject => $s->locator->toWire()->with('textDigest', $s->textDigest->value), $chunk->spans);
            if ($row === null || $row['content_digest'] !== $chunk->ref->chunkDigest->value || $row['document_id'] !== $chunk->documentId->value
                || (int) $row['byte_length'] !== strlen($chunk->text()) || $row['payload_digest'] !== $chunk->ref->chunkDigest->value
                || (int) $row['payload_length'] !== strlen($chunk->text()) || $row['payload_state'] !== 'accepted'
                || $row['payload_source'] !== $source->sourceId->value
                || Jcs::canonicalize(StrictJson::decode($row['spans_json'])) !== Jcs::canonicalize($spans)) { self::invalid(); }
        }
        $this->writeChunksBatch($tenant->value, $generationId, $chunkSet->chunks);
        $this->db->execute('UPDATE ' . $this->db->table('index_generations') . ' g SET chunk_count=(SELECT count(*) FROM ' .
            $this->db->table('index_memberships') . ' i WHERE i.tenant_id=g.tenant_id AND i.generation_id=g.id) WHERE g.tenant_id=? AND g.id=?',
            [$tenant->value, $generationId->value]);
        return new D\IndexReceipt($tenant, $generationId, $chunkSet->chunkSetId, $canonical->manifestDigest, count($chunkSet->chunks));
    }

    /** @param list<D\Chunk> $chunks */
    private function writeChunksBatch(string $tenantId, D\GenerationId $generation, array $chunks): void
    {
        if ($chunks === []) {
            return;
        }
        $i = $this->db->table('index_memberships');
        $l = $this->db->table('lexical_documents');
        $regconfig = $this->config->regconfig;

        $membershipRows = [];
        $lexicalRows = [];
        foreach ($chunks as $chunk) {
            $ref = $chunk->ref;
            $source = $ref->revisionRef->sourceRef;
            $membershipRows[] = [
                'id' => $this->ids->next()->value,
                'chunk_id' => $ref->chunkId->value,
                'chunk_digest' => $ref->chunkDigest->value,
                'source_version_id' => $source->sourceVersionId->value,
                'revision_id' => $ref->revisionRef->documentRevisionId->value,
                'chunk_set_id' => $ref->chunkSetId->value,
            ];
            $lexicalRows[] = [
                'id' => $this->ids->next()->value,
                'chunk_id' => $ref->chunkId->value,
                'source_id' => $source->sourceId->value,
                'source_version_id' => $source->sourceVersionId->value,
                'chunk_text' => $chunk->text(),
                'tokens' => LiteralQuery::identifiers($chunk->text()),
                'text_digest' => $ref->chunkDigest->value,
            ];
        }

        $insertMembershipSql = "INSERT INTO $i (id,tenant_id,generation_id,chunk_id,chunk_digest,source_version_id,revision_id,chunk_set_id)
            SELECT r.id,?,?,r.chunk_id,r.chunk_digest,r.source_version_id,r.revision_id,r.chunk_set_id
            FROM jsonb_to_recordset(?::jsonb) AS r(id text,chunk_id text,chunk_digest text,source_version_id text,revision_id text,chunk_set_id text)
            ON CONFLICT (tenant_id,generation_id,chunk_id) DO NOTHING RETURNING chunk_id";
        foreach (array_chunk($membershipRows, 256) as $batch) {
            $stmt = $this->db->execute($insertMembershipSql, [$tenantId, $generation->value, json_encode($batch, JSON_THROW_ON_ERROR)]);
            $inserted = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            $stmt->closeCursor();
            if (count($inserted) < count($batch)) {
                $insertedSet = [];
                foreach ($inserted as $chunkId) { $insertedSet[(string) $chunkId] = true; }
                $conflicts = [];
                $conflictIds = [];
                foreach ($batch as $row) {
                    if (!isset($insertedSet[$row['chunk_id']])) {
                        $conflicts[] = $row;
                        $conflictIds[$row['chunk_id']] = true;
                    }
                }
                $existingStmt = $this->db->execute(
                    "SELECT chunk_id,chunk_digest,source_version_id,revision_id,chunk_set_id FROM $i"
                    . ' WHERE tenant_id=? AND generation_id=? AND chunk_id IN (SELECT value::text FROM jsonb_array_elements_text(?::jsonb))',
                    [$tenantId, $generation->value, json_encode(array_keys($conflictIds), JSON_THROW_ON_ERROR)],
                );
                $existing = [];
                foreach ($existingStmt->fetchAll(\PDO::FETCH_ASSOC) as $e) {
                    $existing[(string) $e['chunk_id']] = $e;
                }
                $existingStmt->closeCursor();
                foreach ($conflicts as $row) {
                    $e = $existing[$row['chunk_id']] ?? null;
                    if ($e === null || $e['chunk_digest'] !== $row['chunk_digest'] || $e['source_version_id'] !== $row['source_version_id']
                        || $e['revision_id'] !== $row['revision_id'] || $e['chunk_set_id'] !== $row['chunk_set_id']) {
                        self::invalid('immutable_conflict');
                    }
                }
            }
        }

        $insertLexicalSql = "INSERT INTO $l (id,tenant_id,generation_id,chunk_id,source_id,source_version_id,simple_tsvector,exact_tokens,text_digest)
            SELECT r.id,?,?,r.chunk_id,r.source_id,r.source_version_id,
                to_tsvector('$regconfig',r.chunk_text),
                ARRAY(SELECT value FROM jsonb_array_elements_text(r.tokens)),
                r.text_digest
            FROM jsonb_to_recordset(?::jsonb) AS r(id text,chunk_id text,source_id text,source_version_id text,chunk_text text,tokens jsonb,text_digest text)
            ON CONFLICT (tenant_id,generation_id,chunk_id) DO NOTHING RETURNING chunk_id";
        $verifyLexicalSql = "SELECT count(*) FROM jsonb_to_recordset(?::jsonb) AS r(chunk_id text,source_id text,source_version_id text,chunk_text text,tokens jsonb,text_digest text)
            JOIN $l d ON d.tenant_id=? AND d.generation_id=? AND d.chunk_id=r.chunk_id
                AND d.source_id=r.source_id AND d.source_version_id=r.source_version_id
                AND d.text_digest=r.text_digest
                AND d.simple_tsvector=to_tsvector('$regconfig',r.chunk_text)
                AND d.exact_tokens=ARRAY(SELECT value FROM jsonb_array_elements_text(r.tokens))";
        foreach (array_chunk($lexicalRows, 256) as $batch) {
            $stmt = $this->db->execute($insertLexicalSql, [$tenantId, $generation->value, json_encode($batch, JSON_THROW_ON_ERROR)]);
            $inserted = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            $stmt->closeCursor();
            if (count($inserted) < count($batch)) {
                $insertedSet = [];
                foreach ($inserted as $chunkId) { $insertedSet[(string) $chunkId] = true; }
                $conflicts = [];
                foreach ($batch as $row) {
                    if (!isset($insertedSet[$row['chunk_id']])) {
                        $conflicts[] = [
                            'chunk_id' => $row['chunk_id'],
                            'source_id' => $row['source_id'],
                            'source_version_id' => $row['source_version_id'],
                            'chunk_text' => $row['chunk_text'],
                            'tokens' => $row['tokens'],
                            'text_digest' => $row['text_digest'],
                        ];
                    }
                }
                $verifyStmt = $this->db->execute($verifyLexicalSql, [json_encode($conflicts, JSON_THROW_ON_ERROR), $tenantId, $generation->value]);
                $matched = (int) $verifyStmt->fetchColumn();
                $verifyStmt->closeCursor();
                if ($matched !== count($conflicts)) {
                    self::invalid('immutable_conflict');
                }
            }
        }
    }

    public function search(D\AuthorizedSearchScope $scope, D\Query $query, int $k): D\CandidateList
    {
        if ($k < 1 || $k > 512) { throw new \InvalidArgumentException('Top-k must be 1..512'); }
        if ($this->manifests->isEmpty() && !$this->db->pdo->inTransaction()) {
            $this->warmManifest($scope);
        }
        return $this->transaction->run(function () use ($scope, $query, $k): D\CandidateList {
            $this->transaction->lockTenant($scope->tenantId, D\LockMode::Share);
            $this->transaction->lockKb($scope->kbId, D\LockMode::Share);
            $entry = $this->manifest($scope);
            $allowed = array_map(static fn(D\SourceVersionId $id): string => $id->value, $scope->allowedSourceVersionIds);
            if ($query->sourceVersionIds !== null) {
                $allowed = array_values(array_intersect($allowed, array_map(static fn(D\SourceVersionId $id): string => $id->value, $query->sourceVersionIds)));
            }
            $plan = new LiteralQuery($query->text());
            $needsLiteralCheck = $plan->phrases !== [] || $plan->literals !== [];
            $profileParserJcs = $entry['profileParserJcs'];
            $profileChunkerJcs = $entry['profileChunkerJcs'];
            $bySourceVersion = $entry['membersBySourceVersion'];
            $verified = [];
            $refs = [];
            $seenSv = [];
            foreach ($allowed as $svId) {
                if (isset($seenSv[$svId]) || !isset($bySourceVersion[$svId])) { continue; }
                $seenSv[$svId] = true;
                foreach ($bySourceVersion[$svId] as $member) {
                    $result = $this->canonical->get($scope->tenantId, new D\ChunkSetId($member->get('chunkSetId')));
                    $set = $result->chunkSet; $revision = $set->revisionRef; $source = $revision->sourceRef;
                    if ($member->get('sourceId') !== $source->sourceId->value || $member->get('sourceVersionId') !== $source->sourceVersionId->value
                        || $member->get('sourceDigest') !== $source->sourceDigest->value || $member->get('documentRevisionId') !== $revision->documentRevisionId->value
                        || $member->get('irDigest') !== $revision->irDigest->value || $member->get('chunkSetDigest') !== $result->manifestDigest->value
                        || $member->get('chunkCount') !== count($set->chunks)
                        || $profileParserJcs !== Jcs::canonicalize($revision->parserSignature->toWire())
                        || $profileChunkerJcs !== Jcs::canonicalize($set->chunkerSignature->toWire())) { self::invalid(); }
                    foreach ($set->chunks as $chunk) {
                        $id = $chunk->ref->chunkId->value;
                        if (isset($refs[$id])) { self::invalid(); }
                        $scope->assertCandidate($chunk->ref); $refs[$id] = $chunk->ref;
                        $verified[] = ['source_id' => $source->sourceId->value, 'source_version_id' => $source->sourceVersionId->value,
                            'revision_id' => $revision->documentRevisionId->value, 'chunk_set_id' => $set->chunkSetId->value,
                            'chunk_id' => $id, 'chunk_digest' => $chunk->ref->chunkDigest->value, 'source_digest' => $source->sourceDigest->value,
                            'ir_digest' => $revision->irDigest->value, 'chunk_set_digest' => $result->manifestDigest->value,
                            'literal_match' => $needsLiteralCheck ? $plan->matchesCanonical($chunk->text()) : true];
                    }
                }
            }
            $collections = $query->collectionIds === null ? null : json_encode(array_map(static fn(D\CollectionId $id): string => $id->value, $query->collectionIds), JSON_THROW_ON_ERROR);
            $values = [$scope->tenantId->value, $scope->kbId->value, $scope->snapshotId->value, $scope->generationId->value,
                json_encode($allowed, JSON_THROW_ON_ERROR), $collections, json_encode($plan->identifiers, JSON_THROW_ON_ERROR),
                json_encode($plan->ftsPhrases(), JSON_THROW_ON_ERROR), $plan->lexical, $plan->matchNone, json_encode($verified, JSON_THROW_ON_ERROR), $k];
            $sql = SearchSql::select(
                $this->db,
                $this->config,
                $plan->lexical !== '',
                $plan->identifiers !== [],
                $query->collectionIds !== null,
            );
            $this->db->row("SELECT set_config('plan_cache_mode', 'force_custom_plan', true)");
            $stmt = $this->db->execute($sql, $values);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $candidates = [];
            foreach ($rows as $row) {
                // Defense in depth after the SQL manifest join; never refill an invalid backend response.
                $ref = $refs[$row['chunk_id']] ?? null;
                if ($ref === null || !is_numeric($row['score']) || (float) $row['score'] <= 0) { self::invalid('adapter_contract_violation'); }
                $candidates[] = new D\Candidate($ref, count($candidates) + 1, (float) $row['score']);
            }
            return new D\CandidateList($scope, $candidates);
        });
    }

    /**
     * Best-effort pre-warm of the immutable schema-validation cache before acquiring
     * transaction locks, so cold 16 MiB manifest parsing never inflates lock hold time.
     * All authoritative checks and live digest verification still run inside the transaction.
     */
    private function warmManifest(D\AuthorizedSearchScope $scope): void
    {
        try {
            $from = ' FROM ' . $this->db->table('index_generations') . ' g JOIN ' .
                $this->db->table('snapshot_generations') . ' sg ON sg.tenant_id=g.tenant_id AND sg.kb_id=g.kb_id AND sg.generation_id=g.id AND sg.profile_id=g.profile_id JOIN ' .
                $this->db->table('publication_snapshots') . ' s ON s.tenant_id=sg.tenant_id AND s.kb_id=sg.kb_id AND s.id=sg.snapshot_id
                WHERE g.tenant_id=? AND g.kb_id=? AND g.id=? AND s.id=? AND s.sealed AND g.state IN (\'sealed\',\'active\',\'retired\')';
            $row = $this->db->row(
                "SELECT g.manifest_digest,g.manifest_json,pg_catalog.encode(pg_catalog.sha256(pg_catalog.jsonb_send(g.manifest_json)),'hex') raw_sha256" . $from,
                [$scope->tenantId->value, $scope->kbId->value, $scope->generationId->value, $scope->snapshotId->value],
            );
            if ($row !== null && is_string($row['manifest_json']) && is_string($row['manifest_digest']) && is_string($row['raw_sha256'])) {
                $this->manifests->loadIndexed(
                    bytes: $row['manifest_json'],
                    expectedDigest: $row['manifest_digest'],
                    validator: $this->validator,
                    rawDigest: $row['raw_sha256'],
                );
            }
        } catch (\Throwable) {
            // Authoritative error handling runs inside the transaction under tenant/KB locks.
        }
    }

    /**
     * @return array{
     *     manifest: JsonObject,
     *     membersBySourceVersion: array<string, list<JsonObject>>,
     *     profileParserJcs: string,
     *     profileChunkerJcs: string,
     * }
     */
    private function manifest(D\AuthorizedSearchScope $scope): array
    {
        $from = ' FROM ' . $this->db->table('index_generations') . ' g JOIN ' .
            $this->db->table('snapshot_generations') . ' sg ON sg.tenant_id=g.tenant_id AND sg.kb_id=g.kb_id AND sg.generation_id=g.id AND sg.profile_id=g.profile_id JOIN ' .
            $this->db->table('publication_snapshots') . ' s ON s.tenant_id=sg.tenant_id AND s.kb_id=sg.kb_id AND s.id=sg.snapshot_id
            WHERE g.tenant_id=? AND g.kb_id=? AND g.id=? AND s.id=? AND s.sealed AND g.state IN (\'sealed\',\'active\',\'retired\')';
        $params = [$scope->tenantId->value, $scope->kbId->value, $scope->generationId->value, $scope->snapshotId->value];

        $entry = null;
        if (!$this->manifests->isEmpty()) {
            $meta = $this->db->row(
                "SELECT g.profile_id,g.embedding_space_digest,g.manifest_digest,pg_catalog.encode(pg_catalog.sha256(pg_catalog.jsonb_send(g.manifest_json)),'hex') raw_sha256" . $from,
                $params,
            );
            if ($meta === null) { throw new D\DomainFailure(D\Outcome::Unavailable, 'sealed_generation_unavailable'); }
            if (is_string($meta['manifest_digest']) && is_string($meta['raw_sha256'])) {
                $entry = $this->manifests->getVerified($meta['manifest_digest'], $meta['raw_sha256']);
            }
            $row = $meta;
        }
        if ($entry === null) {
            $row = $this->db->row(
                "SELECT g.profile_id,g.embedding_space_digest,g.manifest_digest,g.manifest_json,pg_catalog.encode(pg_catalog.sha256(pg_catalog.jsonb_send(g.manifest_json)),'hex') raw_sha256" . $from,
                $params,
            );
            if ($row === null) { throw new D\DomainFailure(D\Outcome::Unavailable, 'sealed_generation_unavailable'); }
            try {
                // Use the index-manifest schema's 16 MiB ceiling, not the generic
                // 1 MiB decoder default. Keep full schema/semantic validation.
                $entry = $this->manifests->loadIndexed(
                    bytes: (string) $row['manifest_json'],
                    expectedDigest: (string) $row['manifest_digest'],
                    validator: $this->validator,
                    rawDigest: is_string($row['raw_sha256']) ? $row['raw_sha256'] : null,
                );
            }
            catch (\InvalidArgumentException | D\Contract\ContractViolation $error) { self::invalid(); }
        }
        $manifest = $entry['manifest'];
        if ($row['profile_id'] !== $this->config->profileId || $row['embedding_space_digest'] !== null || $manifest->get('profile')->get('kind') !== 'lexical'
            || $manifest->get('profile')->get('id') !== $this->config->profileId || $manifest->get('embeddingSpaceDigest') !== null) { self::invalid('profile_incompatible'); }
        if ($manifest->get('tenantId') !== $scope->tenantId->value || $manifest->get('kbId') !== $scope->kbId->value
            || $manifest->get('generationId') !== $scope->generationId->value) { self::invalid(); }
        return $entry;
    }
    private static function invalid(string $code = 'manifest_mismatch'): never { throw new D\DomainFailure(D\Outcome::Incompatible, $code); }
    public function __debugInfo(): array { return ['profile' => $this->config->profileId]; }
}
