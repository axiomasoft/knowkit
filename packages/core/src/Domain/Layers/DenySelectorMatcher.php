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
    public static function isMemberDenied(
        string $sourceId,
        string $sourceVersionId,
        string $documentRevisionId,
        string $chunkSetId,
        array $denyLookup,
    ): bool {
        if ($denyLookup === []) {
            return false;
        }

        return isset($denyLookup[$chunkSetId])
            || isset($denyLookup[$documentRevisionId])
            || isset($denyLookup[$sourceVersionId])
            || isset($denyLookup[$sourceId])
            || isset($denyLookup['source:' . $sourceId])
            || isset($denyLookup['source_version:' . $sourceVersionId])
            || isset($denyLookup['version:' . $sourceVersionId])
            || isset($denyLookup['revision:' . $documentRevisionId])
            || isset($denyLookup['chunk_set:' . $chunkSetId])
            || isset($denyLookup['chunkset:' . $chunkSetId]);
    }

    /** @param array<string, true> $denyLookup */
    public static function isDenied(ChunkRef $ref, array $denyLookup): bool
    {
        if ($denyLookup === []) {
            return false;
        }

        return isset($denyLookup[$ref->chunkId->value])
            || isset($denyLookup['chunk:' . $ref->chunkId->value])
            || self::isMemberDenied(
                $ref->revisionRef->sourceRef->sourceId->value,
                $ref->revisionRef->sourceRef->sourceVersionId->value,
                $ref->revisionRef->documentRevisionId->value,
                $ref->chunkSetId->value,
                $denyLookup,
            );
    }
}
