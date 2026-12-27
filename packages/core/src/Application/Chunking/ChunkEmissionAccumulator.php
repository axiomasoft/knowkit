<?php
declare(strict_types=1);

namespace KnowKit\Application\Chunking;

use KnowKit\Domain\{Chunk, ChunkId, ChunkRef, ChunkSetId, DocumentId, DocumentRevisionRef, Sha256, Span, Ulid};
use KnowKit\Domain\Contract\{HashDomain, Jcs, JsonObject};

/**
 * Accumulates emitted structural chunks, manifest entries, and bounded read followups.
 *
 * @internal
 * @phpstan-import-type UnitShape from StructuralChunker
 */
final class ChunkEmissionAccumulator
{
    /** @var list<Chunk> */
    private array $chunks = [];
    /** @var list<JsonObject> */
    private array $entries = [];
    /** @var list<JsonObject> */
    private array $followups = [];

    public function __construct(
        private readonly DocumentRevisionRef $revision,
        private readonly DocumentId $documentId,
        private readonly CanonicalMap $map,
        private readonly ChunkSetId $setId,
    ) {
    }

    /** Content-addressed 128 bits, encoded in canonical ULID alphabet; no clock/randomness. */
    public static function contentId(JsonObject $payload): string
    {
        return Ulid::fromHashDomain(HashDomain::ChunkSetManifest, $payload)->value;
    }

    /** @param non-empty-list<UnitShape> $units */
    public function emit(array $units, ?string $verifiedText = null): void
    {
        /** @var list<Span> $spans */
        $spans = [];
        foreach ($units as $unit) {
            foreach ($unit['spans'] as $span) {
                $spans[] = $span;
            }
        }
        $text = $verifiedText ?? $this->map->text($spans);
        $first = $units[0];
        $block = $first['block'];
        $path = $this->map->path($block);
        $unitCount = count($units);
        for ($i = 1; $i < $unitCount; $i++) {
            $other = $this->map->path($units[$i]['block']);
            while ($path !== [] && array_slice($other, 0, count($path)) !== $path) {
                array_pop($path);
            }
        }
        $metadata = new JsonObject([
            'origin' => $block->get('origin'),
            'kind' => $block->get('kind') === 'table' ? 'table_representation' : $block->get('provenance')->get('kind'),
            'supportingRefs' => $block->get('provenance')->get('supportingRefs'),
            'joiner' => count($spans) > 1 ? "\n" : null,
            'structurePath' => $path,
            'blockIds' => array_values(array_unique(array_map(static fn(array $u): string => $u['block']->get('blockId'), $units))),
            'context' => $first['context'],
            'table' => $first['table'] ?? null,
        ]);
        $digest = new Sha256(hash('sha256', $text));
        $entry = $metadata
            ->with('spans', $this->map->wire($spans))
            ->with('chunkDigest', $digest->value)
            ->with('byteLength', strlen($text))
            ->with('ordinal', count($this->chunks));
        $chunkId = new ChunkId(self::contentId(new JsonObject([
            'identityKind' => 'chunk',
            'chunkSetId' => $this->setId->value,
            'entry' => $entry,
        ])));
        $chunk = new Chunk(new ChunkRef($this->revision, $this->setId, $chunkId, $digest), $this->documentId, $spans, $text);
        if ($verifiedText === null) {
            $this->map->assembler->assertChunk($chunk, $metadata->get('joiner'));
        }
        $this->chunks[] = $chunk;
        $this->entries[] = $entry->with('chunkId', $chunkId->value);
    }

    /** @param UnitShape $unit */
    public function followup(array $unit, string $reason): void
    {
        $path = $this->map->path($unit['block']);
        $requirement = new JsonObject([
            'kind' => 'read_requirement',
            'reason' => $reason,
            'isQuote' => false,
            'revisionRef' => $this->revision->toWire(),
            'documentId' => $this->documentId->value,
            'blockId' => $unit['block']->get('blockId'),
            'structurePath' => count($path) <= 64 ? $path : null,
            'origin' => $unit['block']->get('origin'),
            'provenance' => $unit['block']->get('provenance'),
            'spans' => count($unit['spans']) <= 64 ? $this->map->wire($unit['spans']) : null,
            'rowRange' => $unit['table']['rowRange'] ?? null,
        ]);
        if (strlen(Jcs::canonicalize($requirement)) > 4096) {
            $requirement = $requirement->with('spans', null)->with('structurePath', null)->with('provenance', null);
        }
        // Null details mean resolve the whole exact IR block/row selector, not a truncated span list.
        $this->followups[] = $requirement;
    }

    /** @return list<Chunk> */
    public function chunks(): array
    {
        return $this->chunks;
    }

    /** @return list<JsonObject> */
    public function entries(): array
    {
        return $this->entries;
    }

    /** @return list<JsonObject> */
    public function followups(): array
    {
        return $this->followups;
    }
}
