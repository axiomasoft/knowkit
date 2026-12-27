<?php

declare(strict_types=1);

namespace KnowKit\Application\Retrieval\Selection;

use KnowKit\Application\Chunking\CanonicalMap;
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\Jcs;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Port\LazySelectionInventoryBuilder;

/** Reuses the canonical span verifier; backend text never enters selection. */
final readonly class CanonicalUnits implements LazySelectionInventoryBuilder
{
    public function __construct(private bool $lazy = false) {}

    /** @param array<string, D\IrDocument> $documents Keyed by exact IR digest. */
    public function build(D\SnapshotRef $snapshot, D\ManifestCandidate $manifest, array $documents): D\SelectionInventory
    {
        if ($this->lazy) {
            return $this->buildLazy($snapshot, $manifest, $documents);
        }
        $units = [];
        foreach ($manifest->sets as $result) {
            $set = $result->chunkSet;
            $document = $documents[$set->revisionRef->irDigest->value]
                ?? throw new D\DomainFailure(D\Outcome::Unavailable, 'canonical_ir_unavailable');
            // ManifestCandidate has already bound every chunk to this sidecar's document.
            // Index its metadata and verify the IR once per set, not once per chunk.
            $metadata = [];
            foreach ($result->manifest()->get('chunks') as $entry) {
                $metadata[$entry->get('chunkId')] = $entry;
            }
            $map = null;
            $cellUnits = null;
            $verifiedContext = [];
            foreach ($set->chunks as $chunk) {
                $map ??= new CanonicalMap($document, $set->revisionRef, $chunk->documentId);
                $meta = $metadata[$chunk->ref->chunkId->value]
                    ?? throw new D\DomainFailure(D\Outcome::Incompatible, 'manifest_mismatch');
                $units[] = $this->materializeUnit($map, $set->revisionRef, $chunk, $meta, $cellUnits, $verifiedContext);
            }
        }

        return new D\SelectionInventory($snapshot, $manifest, $units);
    }

    /** @param array<string, D\IrDocument> $documents Keyed by exact IR digest. */
    public function buildLazy(D\SnapshotRef $snapshot, D\ManifestCandidate $manifest, array $documents): D\SelectionInventory
    {
        /** @var array<string, array{0: int, 1: D\Chunk}> $chunkIndex */
        $chunkIndex = [];
        foreach ($manifest->sets as $setIndex => $result) {
            foreach ($result->chunkSet->chunks as $chunk) {
                $id = $chunk->ref->chunkId->value;
                if (isset($chunkIndex[$id])) {
                    throw new D\DomainFailure(D\Outcome::Incompatible, 'duplicate_identifier');
                }
                $chunkIndex[$id] = [$setIndex, $chunk];
            }
        }
        /** @var array<string, D\SelectionUnit> $resolvedUnits */
        $resolvedUnits = [];
        /** @var array<int, CanonicalMap> $maps */
        $maps = [];
        /** @var array<int, array<string, JsonObject>> $metadataBySet */
        $metadataBySet = [];
        /** @var array<int, array<array-key, list<mixed>>|null> $cellUnitsBySet */
        $cellUnitsBySet = [];
        /** @var array<int, array<string, true>> $verifiedContextBySet */
        $verifiedContextBySet = [];

        $resolver = function (D\ChunkRef $ref) use (
            $manifest,
            $documents,
            $chunkIndex,
            &$resolvedUnits,
            &$maps,
            &$metadataBySet,
            &$cellUnitsBySet,
            &$verifiedContextBySet,
        ): D\SelectionUnit {
            $id = $ref->chunkId->value;
            if (isset($resolvedUnits[$id])) {
                return $resolvedUnits[$id];
            }
            $location = $chunkIndex[$id] ?? throw new D\DomainFailure(D\Outcome::Incompatible, 'candidate_not_in_manifest');
            [$setIndex, $chunk] = $location;
            $result = $manifest->sets[$setIndex];
            $set = $result->chunkSet;
            if (!isset($maps[$setIndex])) {
                $document = $documents[$set->revisionRef->irDigest->value]
                    ?? throw new D\DomainFailure(D\Outcome::Unavailable, 'canonical_ir_unavailable');
                $maps[$setIndex] = new CanonicalMap($document, $set->revisionRef, $chunk->documentId);
            }
            if (!isset($metadataBySet[$setIndex])) {
                $metaMap = [];
                foreach ($result->manifest()->get('chunks') as $entry) {
                    $metaMap[$entry->get('chunkId')] = $entry;
                }
                $metadataBySet[$setIndex] = $metaMap;
            }
            $meta = $metadataBySet[$setIndex][$id]
                ?? throw new D\DomainFailure(D\Outcome::Incompatible, 'manifest_mismatch');
            if (!array_key_exists($setIndex, $cellUnitsBySet)) {
                $cellUnitsBySet[$setIndex] = null;
            }
            if (!isset($verifiedContextBySet[$setIndex])) {
                $verifiedContextBySet[$setIndex] = [];
            }

            return $resolvedUnits[$id] = $this->materializeUnit(
                $maps[$setIndex],
                $set->revisionRef,
                $chunk,
                $meta,
                $cellUnitsBySet[$setIndex],
                $verifiedContextBySet[$setIndex],
            );
        };

        return D\SelectionInventory::lazy($snapshot, $manifest, $resolver);
    }

    /**
     * @param array<array-key, list<mixed>>|null $cellUnits
     * @param array<string, true> $verifiedContext
     */
    private function materializeUnit(
        CanonicalMap $map,
        D\DocumentRevisionRef $revisionRef,
        D\Chunk $chunk,
        JsonObject $meta,
        ?array &$cellUnits,
        array &$verifiedContext,
    ): D\SelectionUnit {
        $map->assembler->assertChunk($chunk, $meta->get('joiner'));
        $parts = $this->context($map, $meta->get('context'), $cellUnits, $verifiedContext);
        $parts[] = $chunk->text();

        return new D\SelectionUnit(
            $chunk,
            implode("\n", $parts),
            $meta->get('table') !== null || $meta->get('kind') === 'table_representation',
            $this->assets($map, $meta->get('blockIds'), $revisionRef),
        );
    }

    /**
     * @param list<JsonObject> $context
     * @param array<array-key, list<mixed>>|null $cellUnits
     * @param array<string, true> $verifiedContext
     * @return list<string>
     */
    private function context(CanonicalMap $map, array $context, ?array &$cellUnits, array &$verifiedContext): array
    {
        $parts = [];
        foreach ($context as $entry) {
            $text = $entry->get('text');
            if ($entry->get('role') === 'table_unit') {
                $cellUnits ??= $this->cellUnits($map);
                $this->assertTableUnit($cellUnits, $entry);
            } else {
                $cacheKey = self::contextCacheKey($entry, $text);
                if (!isset($verifiedContext[$cacheKey])) {
                    if ($map->assembler->assemble($map->spans($entry->get('spans')), $entry->get('joiner')) !== $text) {
                        throw new D\DomainFailure(D\Outcome::Incompatible, 'source_text_mismatch');
                    }
                    $verifiedContext[$cacheKey] = true;
                }
            }
            $parts[] = $text;
        }

        return $parts;
    }

    private static function contextCacheKey(JsonObject $entry, string $text): string
    {
        $spans = $entry->get('spans');
        $joiner = $entry->get('joiner');
        if (is_array($spans) && count($spans) === 1 && $spans[0] instanceof JsonObject && $spans[0]->get('bbox') === null) {
            $s = $spans[0];
            $kind = (string) $s->get('kind');
            $unitKey = $kind === 'page' ? (string) $s->get('pageId') : (string) $s->get('segmentId');

            return $kind . "\0" . $unitKey . "\0" . (string) $s->get('blockId') . "\0"
                . (string) $s->get('byteStart') . ':' . (string) $s->get('byteEnd') . "\0"
                . (string) $s->get('textDigest') . "\0"
                . ($s->has('physicalNo') ? (string) $s->get('physicalNo') : '') . "\0"
                . ($s->has('printedLabel') ? (string) ($s->get('printedLabel') ?? '') : '') . "\0"
                . ($joiner ?? '') . "\0" . $text;
        }

        return Jcs::canonicalize($spans) . "\0" . ($joiner ?? '') . "\0" . $text;
    }

    /** @param array<array-key, list<mixed>> $cells */
    private function assertTableUnit(array $cells, JsonObject $entry): void
    {
        foreach ($cells[self::cellKey($entry->get('cellId'))] ?? [] as $unit) {
            if ($unit === $entry->get('text')) {
                return;
            }
        }
        throw new D\DomainFailure(D\Outcome::Incompatible, 'source_text_mismatch');
    }

    /** @return array<array-key, list<mixed>> */
    private function cellUnits(CanonicalMap $map): array
    {
        $cells = [];
        foreach ($map->blocks as $block) {
            foreach ($block->get('table')?->get('cells') ?? [] as $cell) {
                $cells[self::cellKey($cell->get('cellId'))][] = $cell->get('unit');
            }
        }

        return $cells;
    }

    /** PHP array keys coerce "1" and 1; cell identity stays strict. */
    private static function cellKey(mixed $id): string
    {
        return gettype($id) . "\0" . (is_scalar($id) ? (string) $id : '');
    }

    /**
     * @param list<string> $blockIds
     * @return list<string>
     */
    private function assets(CanonicalMap $map, array $blockIds, D\DocumentRevisionRef $revision): array
    {
        $assets = [];
        foreach ($blockIds as $id) {
            $block = $map->blocks[$id] ?? throw new D\DomainFailure(D\Outcome::Incompatible, 'source_text_mismatch');
            foreach ($block->get('assetRefs') ?? [] as $asset) {
                $assets[] = $revision->irDigest->value . ':' . $asset;
            }
        }

        return array_values(array_unique($assets));
    }
}
