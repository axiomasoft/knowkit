<?php

declare(strict_types=1);

namespace KnowKit\Application\Retrieval;

use KnowKit\Domain\Chunk;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\Ulid;

/**
 * Shared wire-object builder for disclosure and pruned-subspan citations/fragments.
 *
 * @internal
 */
final readonly class CitationWireBuilder
{
    /**
     * @param list<JsonObject> $spans
     * @param list<mixed>|null $supportingRefs
     */
    public static function citation(
        Ulid $citationId,
        Chunk $chunk,
        string $contentDigest,
        string $origin,
        array $spans,
        ?array $supportingRefs = null,
    ): JsonObject {
        $ref = $chunk->ref;
        $source = $ref->revisionRef->sourceRef;
        $citation = new JsonObject([
            'citationId' => $citationId->value,
            'tenantId' => $source->tenantId->value,
            'sourceId' => $source->sourceId->value,
            'sourceVersionId' => $source->sourceVersionId->value,
            'sourceDigest' => $source->sourceDigest->value,
            'documentRevisionId' => $ref->revisionRef->documentRevisionId->value,
            'documentId' => $chunk->documentId->value,
            'irDigest' => $ref->revisionRef->irDigest->value,
            'contentDigest' => $contentDigest,
            'origin' => $origin,
            'spans' => $spans,
        ]);
        if ($supportingRefs !== null && $supportingRefs !== []) {
            $citation = $citation->with('supportingRefs', $supportingRefs);
        }

        return $citation;
    }

    /**
     * @param list<JsonObject> $spans
     * @param list<mixed>|null $supportingRefs
     */
    public static function fragment(
        Ulid $citationId,
        Chunk $chunk,
        string $text,
        ?string $joiner,
        string $contentDigest,
        string $origin,
        array $spans,
        string $provenanceKind,
        ?array $supportingRefs = null,
    ): JsonObject {
        return new JsonObject([
            'citation' => self::citation($citationId, $chunk, $contentDigest, $origin, $spans, $supportingRefs),
            'text' => $text,
            'joiner' => $joiner,
            'fragmentDigest' => $contentDigest,
            'provenanceKind' => $provenanceKind,
        ]);
    }
}
