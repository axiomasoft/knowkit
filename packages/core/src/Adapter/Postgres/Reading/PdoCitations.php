<?php

declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Reading;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\ContractValidator;
use KnowKit\Domain\Contract\Jcs;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\Contract\StrictJson;
use KnowKit\Domain\Reading\CitationRecord;

/** Uses the pre-existing immutable resolver table; no new schema or latest pointer. */
final readonly class PdoCitations
{
    private const INSERT_BATCH_SQL = <<<'SQL'
        INSERT INTO %s (tenant_id,id,usage_id,host_scope_hash,source_id,source_version_id,revision_id,document_id,
            chunk_set_id,chunk_id,content_digest,source_digest,ir_digest,locator_json,digests_json,payload_state)
        SELECT r.tenant_id,r.id,?,?,r.source_id,r.source_version_id,r.revision_id,r.document_id,
            r.chunk_set_id,r.chunk_id,r.content_digest,r.source_digest,r.ir_digest,
            r.locator_json::jsonb,r.digests_json::jsonb,'present'
        FROM jsonb_to_recordset(?::jsonb) AS r(
            tenant_id text, id text, source_id text, source_version_id text, revision_id text, document_id text,
            chunk_set_id text, chunk_id text, content_digest text, source_digest text, ir_digest text,
            locator_json text, digests_json text
        )
        SQL;

    private const LOOKUP_SQL = <<<'SQL'
        SELECT c.*,u.selection_id,u.kb_id,r.parser_name,r.parser_version,r.profile_digest
        FROM %s c JOIN %s u ON u.tenant_id=c.tenant_id AND u.id=c.usage_id
        JOIN %s r ON r.tenant_id=c.tenant_id AND r.id=c.revision_id
        WHERE c.tenant_id=? AND c.id=?
        SQL;

    public function __construct(
        private Connection $db,
    ) {}

    public function save(D\PreparedDisclosure $prepared): void
    {
        if (!$this->db->pdo->inTransaction()) {
            throw new \LogicException('Citation insertion belongs to Usage transaction');
        }
        $fragments = $prepared->evidence->toWire()->get('fragments');
        if ($fragments === []) {
            return;
        }
        $refs = $prepared->usage->toWire()->get('fragmentRefs');
        $records = [];
        foreach ($fragments as $index => $fragment) {
            $citation = $fragment->get('citation');
            $chunk = $refs[$index]->get('chunkRef');
            $records[] = [
                'tenant_id' => $citation->get('tenantId'),
                'id' => $citation->get('citationId'),
                'source_id' => $citation->get('sourceId'),
                'source_version_id' => $citation->get('sourceVersionId'),
                'revision_id' => $citation->get('documentRevisionId'),
                'document_id' => $citation->get('documentId'),
                'chunk_set_id' => $chunk->get('chunkSetId'),
                'chunk_id' => $chunk->get('chunkId'),
                'content_digest' => $chunk->get('chunkDigest'),
                'source_digest' => $citation->get('sourceDigest'),
                'ir_digest' => $citation->get('irDigest'),
                'locator_json' => Jcs::canonicalize($citation->get('spans')),
                'digests_json' => Jcs::canonicalize(new JsonObject(['citation' => $citation, 'joiner' => $fragment->get('joiner')])),
            ];
        }
        $this->db->execute(sprintf(self::INSERT_BATCH_SQL, $this->db->table('citations')), [
            $prepared->usage->id()->value,
            $prepared->usage->hostScopeHash()->value,
            json_encode($records, JSON_THROW_ON_ERROR),
        ]);
    }

    public function get(D\Scope $scope, D\Ulid $id, ContractValidator $validator): CitationRecord
    {
        $sql = sprintf(self::LOOKUP_SQL, $this->db->table('citations'), $this->db->table('evidence_usages'),
            $this->db->table('document_revisions'));
        $row = $this->db->row($sql, [$scope->tenantId->value, $id->value]);
        if ($row === null) {
            throw new D\DomainFailure(D\Outcome::Unknown, 'citation_unknown');
        }
        $stored = StrictJson::decode($row['digests_json']);
        $citation = new D\CitationRef($stored->get('citation'), $validator);
        $source = new D\SourceVersionRef($scope->tenantId, new D\SourceId($row['source_id']),
            new D\SourceVersionId($row['source_version_id']), new D\SourceDigest($row['source_digest']));
        $revision = new D\DocumentRevisionRef($source, new D\DocumentRevisionId($row['revision_id']),
            new D\IrDigest($row['ir_digest']), new D\ParserSignature($row['parser_name'], $row['parser_version'], new D\Fingerprint($row['profile_digest'])));
        $chunk = new D\ChunkRef($revision, new D\ChunkSetId($row['chunk_set_id']), new D\ChunkId($row['chunk_id']), new D\Sha256($row['content_digest']));
        $record = new CitationRecord($citation, $chunk, new D\SelectionId($row['selection_id']), new D\KbId($row['kb_id']),
            new D\Sha256($row['host_scope_hash']), $stored->get('joiner'), $row['payload_state'] === 'present');
        if (!$citation->id()->equals($id) || $citation->documentId()->value !== $row['document_id']
            || Jcs::canonicalize($citation->toWire()->get('spans')) !== Jcs::canonicalize(StrictJson::decode($row['locator_json']))) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'immutable_conflict');
        }
        $record->requireScope($scope);

        return $record;
    }
}
