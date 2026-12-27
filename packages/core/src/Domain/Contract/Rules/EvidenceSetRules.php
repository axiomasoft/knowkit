<?php
declare(strict_types=1);

namespace KnowKit\Domain\Contract\Rules;

use KnowKit\Domain\Contract\{HashDomain, JsonObject};

/**
 * Semantic validation rules for EvidenceSet 1.0 documents.
 *
 * @internal
 */
final class EvidenceSetRules
{
    /** @return list<array{code: string, path: string}> */
    public static function check(JsonObject $doc): array
    {
        $errors = [];
        $total = 0;
        $revisions = $versions = [];
        foreach ($doc->get('fragments') as $index => $fragment) {
            $prefix = '/fragments/' . $index;
            $text = $fragment->get('text');
            $total += strlen($text);
            if (hash('sha256', $text) !== $fragment->get('fragmentDigest')) {
                $errors[] = ['code' => 'digest_mismatch', 'path' => $prefix . '/fragmentDigest'];
            }
            $citation = $fragment->get('citation');
            if ($citation->get('contentDigest') !== $fragment->get('fragmentDigest')) {
                $errors[] = ['code' => 'digest_mismatch', 'path' => $prefix . '/citation/contentDigest'];
            }
            if ($citation->get('tenantId') !== $doc->get('tenantId')) {
                $errors[] = ['code' => 'binding_mismatch', 'path' => $prefix . '/citation/tenantId'];
            }
            $version = $citation->get('tenantId') . '/' . $citation->get('sourceVersionId');
            $revision = $version . '/' . $citation->get('documentRevisionId');
            if (($versions[$version] ?? $citation->get('sourceDigest')) !== $citation->get('sourceDigest')) {
                $errors[] = ['code' => 'binding_mismatch', 'path' => $prefix . '/citation/sourceDigest'];
            }
            if (($revisions[$revision] ?? $citation->get('irDigest')) !== $citation->get('irDigest')) {
                $errors[] = ['code' => 'binding_mismatch', 'path' => $prefix . '/citation/irDigest'];
            }
            $versions[$version] ??= $citation->get('sourceDigest');
            $revisions[$revision] ??= $citation->get('irDigest');
            if ((count($citation->get('spans')) > 1) !== ($fragment->get('joiner') !== null)) {
                $errors[] = ['code' => 'binding_mismatch', 'path' => $prefix . '/joiner'];
            }
        }
        if ($doc->get('snapshotRef')->get('tenantId') !== $doc->get('tenantId')) {
            $errors[] = ['code' => 'binding_mismatch', 'path' => '/snapshotRef/tenantId'];
        }
        if ($total !== $doc->get('totalBytes')) {
            $errors[] = ['code' => 'count_mismatch', 'path' => '/totalBytes'];
        }
        if (HashDomain::EvidenceSet->digest($doc->without('evidenceSetDigest')) !== $doc->get('evidenceSetDigest')) {
            $errors[] = ['code' => 'digest_mismatch', 'path' => '/evidenceSetDigest'];
        }
        return $errors;
    }
}
