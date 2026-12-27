<?php
declare(strict_types=1);
namespace KnowKit\Adapter\Lexical;

use KnowKit\Adapter\Postgres\Catalog\Connection;

/** The materialized permitted relation contains exact manifest + snapshot + rights membership.
 * Neither rank nor LIMIT exists inside it. Values, including JSON inventories and LIMIT, are bound.
 */
final class SearchSql
{
    public static function select(
        Connection $db,
        ?LexicalProfileConfig $config = null,
        ?bool $hasLexical = null,
        ?bool $hasIdentifiers = null,
        ?bool $hasCollections = null,
    ): string {
        $profile = $config ?? new LexicalProfileConfig();
        $profileId = $profile->profileId;
        $regconfig = $profile->regconfig;
        $rankFn = $profile->rankFunction;
        $rankArgs = $profile->rankNormalization > 0
            ? "p.simple_tsvector,p.lexical_tsq,{$profile->rankNormalization}"
            : 'p.simple_tsvector,p.lexical_tsq';
        $rankExpr = "{$rankFn}({$rankArgs})";

        $identifierFilter = match ($hasIdentifiers) {
            true => '   AND l.exact_tokens @> a.identifier_tokens',
            false => '',
            null => '   AND (NOT a.has_identifiers OR l.exact_tokens @> a.identifier_tokens)',
        };
        $lexicalFilter = match ($hasLexical) {
            true => '   AND l.simple_tsvector @@ a.lexical_tsq',
            false => '',
            null => '   AND (a.lexical_tsq IS NULL OR l.simple_tsvector @@ a.lexical_tsq)',
        };
        $scoreExpr = $hasLexical === false
            ? '1.0'
            : ($hasLexical === true ? $rankExpr : "CASE WHEN p.lexical_tsq IS NULL THEN 1.0 ELSE $rankExpr END");
        $exactMatchExpr = match ($hasIdentifiers) {
            true => '1',
            false => '0',
            null => 'CASE WHEN p.has_identifiers THEN 1 ELSE 0 END',
        };

        $t = $db->table('tenants'); $k = $db->table('knowledge_bases');
        $src = $db->table('sources'); $svs = $db->table('source_version_state');
        $ts = $db->table('tombstones');
        $l = $db->table('lexical_documents'); $i = $db->table('index_memberships');
        $s = $db->table('snapshot_memberships'); $c = $db->table('chunks');
        $m = $db->table('source_memberships');
        $cs = $db->table('chunk_sets'); $r = $db->table('document_revisions'); $sv = $db->table('source_versions');
        $collectionsClause = match ($hasCollections) {
            false => "   AND EXISTS (SELECT 1 FROM $m m WHERE m.tenant_id=s.tenant_id AND m.source_id=s.source_id AND m.kb_id=s.kb_id)",
            true => "   AND EXISTS (SELECT 1 FROM $m m WHERE m.tenant_id=s.tenant_id AND m.source_id=s.source_id AND m.kb_id=s.kb_id AND m.collection_id IN (SELECT value::char(26) COLLATE \"C\" FROM jsonb_array_elements_text(a.collections)))",
            null => "   AND EXISTS (SELECT 1 FROM $m m WHERE m.tenant_id=s.tenant_id AND m.source_id=s.source_id AND m.kb_id=s.kb_id AND (a.collections IS NULL OR m.collection_id IN (SELECT value::char(26) COLLATE \"C\" FROM jsonb_array_elements_text(a.collections))))",
        };
        return <<<SQL
WITH raw_args AS NOT MATERIALIZED (
 SELECT CAST(? AS char(26)) COLLATE "C" tenant, CAST(? AS char(26)) COLLATE "C" kb, CAST(? AS char(26)) COLLATE "C" snapshot,
        CAST(? AS char(26)) COLLATE "C" generation, CAST(? AS jsonb) allowed, CAST(? AS jsonb) collections,
        CAST(? AS jsonb) identifiers, CAST(? AS jsonb) phrases, CAST(? AS text) lexical,
        CAST(? AS boolean) match_none
), args AS NOT MATERIALIZED (
 SELECT r.*,
        ARRAY(SELECT value FROM jsonb_array_elements_text(r.identifiers)) AS identifier_tokens,
        jsonb_array_length(r.identifiers) > 0 AS has_identifiers,
        CASE WHEN r.lexical='' THEN NULL::tsquery ELSE websearch_to_tsquery('$regconfig',r.lexical) END AS lexical_tsq
 FROM raw_args r
), verified AS MATERIALIZED (
 SELECT * FROM jsonb_to_recordset(CAST(? AS jsonb)) AS v(
 source_id text, source_version_id text, revision_id text, chunk_set_id text,
 chunk_id text, chunk_digest text, source_digest text, ir_digest text, chunk_set_digest text, literal_match boolean)
), authorized_snapshots AS MATERIALIZED (
 SELECT s.tenant_id, s.generation_id, s.source_id, s.source_version_id, s.revision_id, s.chunk_set_id
 FROM args a
 JOIN $t t ON t.id=a.tenant AND t.serving_state='ready'
 JOIN $k k ON k.tenant_id=t.id AND k.id=a.kb AND k.removed_at IS NULL
 JOIN $s s ON s.tenant_id=a.tenant AND s.kb_id=a.kb AND s.snapshot_id=a.snapshot AND s.generation_id=a.generation
 JOIN $src src ON src.tenant_id=s.tenant_id AND src.id=s.source_id AND src.lifecycle_state='active'
 JOIN $svs svs ON svs.tenant_id=s.tenant_id AND svs.id=s.source_version_id AND svs.usability='usable'
 WHERE NOT a.match_none
   AND s.profile_id='$profileId'
   AND s.source_version_id IN (SELECT value::char(26) COLLATE "C" FROM jsonb_array_elements_text(a.allowed))
   AND NOT EXISTS (SELECT 1 FROM $ts ts WHERE ts.tenant_id=s.tenant_id AND ts.source_id=s.source_id)
$collectionsClause
), authorized_sets AS MATERIALIZED (
 SELECT s.tenant_id, s.generation_id, s.source_id, s.source_version_id, s.revision_id, s.chunk_set_id,
        sv.source_digest, r.ir_digest, cs.manifest_digest
 FROM authorized_snapshots s
 JOIN $sv sv ON sv.tenant_id=s.tenant_id AND sv.id=s.source_version_id AND sv.source_id=s.source_id
 JOIN $r r ON r.tenant_id=s.tenant_id AND r.id=s.revision_id AND r.source_version_id=s.source_version_id
 JOIN $cs cs ON cs.tenant_id=s.tenant_id AND cs.id=s.chunk_set_id AND cs.revision_id=s.revision_id
), permitted AS MATERIALIZED (
 SELECT l.chunk_id, l.simple_tsvector, a.lexical_tsq, a.has_identifiers
 FROM args a
 CROSS JOIN authorized_sets s
 JOIN $i i ON i.tenant_id=s.tenant_id AND i.generation_id=s.generation_id
   AND i.source_version_id=s.source_version_id AND i.revision_id=s.revision_id AND i.chunk_set_id=s.chunk_set_id
 JOIN verified v ON v.source_id=s.source_id::text AND v.source_version_id=i.source_version_id::text
   AND v.revision_id=i.revision_id::text AND v.chunk_set_id=i.chunk_set_id::text
   AND v.chunk_id=i.chunk_id::text AND v.chunk_digest=i.chunk_digest::text
   AND v.source_digest=s.source_digest::text AND v.ir_digest=s.ir_digest::text AND v.chunk_set_digest=s.manifest_digest::text
 JOIN $c c ON c.tenant_id=i.tenant_id AND c.id=i.chunk_id AND c.chunk_set_id=i.chunk_set_id AND c.content_digest=i.chunk_digest
 JOIN $l l ON l.tenant_id=i.tenant_id AND l.generation_id=i.generation_id AND l.chunk_id=i.chunk_id
   AND l.source_id=s.source_id AND l.source_version_id=i.source_version_id AND l.text_digest=i.chunk_digest
 WHERE v.literal_match
$identifierFilter
$lexicalFilter
   AND NOT EXISTS (SELECT 1 FROM jsonb_array_elements_text(a.phrases) AS phrase(value)
     WHERE NOT (l.simple_tsvector @@ phraseto_tsquery('$regconfig',phrase.value)))
), scored AS (
 SELECT p.chunk_id, $exactMatchExpr AS exact_match, $scoreExpr AS score
 FROM permitted p
)
SELECT chunk_id, score FROM scored WHERE score>0 ORDER BY exact_match DESC, score DESC, chunk_id COLLATE "C" LIMIT CAST(? AS integer)
SQL;
    }
}
