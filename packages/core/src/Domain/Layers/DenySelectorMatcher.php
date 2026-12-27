<?php
declare(strict_types=1);

namespace KnowKit\Domain\Layers;

use KnowKit\Domain\{ChunkRef, LocalId};

/** Shared selector matching for layered retrieval and graph expansion. */
final class DenySelectorMatcher
{
    /**
     * @param list<LocalId> $selectors
     * @return array<string, true>
     */
    public static function buildLookup(array $selectors): array
    {
        $lookup = [];
        foreach ($selectors as $selector) {
            $lookup[$selector->value] = true;
        }

        return $lookup;
    }

    /** @param array<string, true> $denyLookup */
    public static function isDenied(ChunkRef $ref, array $denyLookup): bool
    {
        if ($denyLookup === []) {
            return false;
        }

        return isset($denyLookup[$ref->chunkId->value])
            || isset($denyLookup[$ref->chunkSetId->value])
            || isset($denyLookup[$ref->revisionRef->documentRevisionId->value])
            || isset($denyLookup[$ref->revisionRef->sourceRef->sourceVersionId->value])
            || isset($denyLookup[$ref->revisionRef->sourceRef->sourceId->value])
            || isset($denyLookup['chunk:' . $ref->chunkId->value])
            || isset($denyLookup['source:' . $ref->revisionRef->sourceRef->sourceId->value])
            || isset($denyLookup['source_version:' . $ref->revisionRef->sourceRef->sourceVersionId->value])
            || isset($denyLookup['version:' . $ref->revisionRef->sourceRef->sourceVersionId->value])
            || isset($denyLookup['revision:' . $ref->revisionRef->documentRevisionId->value])
            || isset($denyLookup['chunk_set:' . $ref->chunkSetId->value])
            || isset($denyLookup['chunkset:' . $ref->chunkSetId->value]);
    }
}
