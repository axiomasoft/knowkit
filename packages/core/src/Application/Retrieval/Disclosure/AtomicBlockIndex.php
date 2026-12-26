<?php
declare(strict_types=1);

namespace KnowKit\Application\Retrieval\Disclosure;

use KnowKit\Domain as D;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\Pruning\AtomicByteRange;

/**
 * Pre-indexed lookup of atomic IR blocks (formula/code/table or metadata.atomic=true)
 * keyed by (kind, unitId) so chunk range projection is O(spans * matchingUnitAtoms)
 * instead of O(chunks * allDocumentBlocks * spans).
 */
final readonly class AtomicBlockIndex
{
    /** @var array<string, list<array{kind: string, byteStart: int, byteEnd: int}>> */
    private array $byUnit;

    /** @param array<string, list<array{kind: string, byteStart: int, byteEnd: int}>> $byUnit */
    private function __construct(array $byUnit)
    {
        $this->byUnit = $byUnit;
    }

    public static function fromDocument(D\IrDocument $document): self
    {
        $byUnit = [];
        foreach ($document->toWire()->get('blocks') as $block) {
            if (!$block instanceof JsonObject) {
                continue;
            }
            $kind = (string) $block->get('kind');
            $isAtomic = in_array($kind, ['formula', 'code', 'table'], true);
            if (!$isAtomic && $block->has('metadata')) {
                $meta = $block->get('metadata');
                if ($meta instanceof JsonObject && $meta->has('atomic') && $meta->get('atomic') === true) {
                    $isAtomic = true;
                    $kind = 'atomic';
                }
            }
            if (!$isAtomic) {
                continue;
            }
            foreach ($block->get('spans') as $bSpan) {
                if (!$bSpan instanceof JsonObject) {
                    continue;
                }
                $spanKind = $bSpan->get('kind');
                $unitKeyName = $spanKind === 'page' ? 'pageId' : 'segmentId';
                $unitId = $bSpan->get($unitKeyName);
                if (!is_string($spanKind) || !is_string($unitId)) {
                    continue;
                }
                $byUnit[$spanKind . ':' . $unitId][] = [
                    'kind' => $kind,
                    'byteStart' => (int) $bSpan->get('byteStart'),
                    'byteEnd' => (int) $bSpan->get('byteEnd'),
                ];
            }
        }

        return new self($byUnit);
    }

    /** @return list<AtomicByteRange> */
    public function rangesForChunk(D\Chunk $chunk, ?string $chunkJoiner): array
    {
        if ($this->byUnit === []) {
            return [];
        }

        $ranges = [];
        $offset = 0;
        $joinerLen = $chunkJoiner === null ? 0 : strlen($chunkJoiner);
        $lastIndex = count($chunk->spans) - 1;
        if ($chunkJoiner === null && $lastIndex > 0) {
            $inferredLen = strlen($chunk->text());
            $spanSum = 0;
            foreach ($chunk->spans as $span) {
                $spanSum += $span->locator->byteEnd - $span->locator->byteStart;
            }
            if ($inferredLen > $spanSum && ($inferredLen - $spanSum) % $lastIndex === 0) {
                $joinerLen = intdiv($inferredLen - $spanSum, $lastIndex);
            }
        }
        foreach ($chunk->spans as $spanIndex => $span) {
            $locator = $span->locator;
            $spanStart = $locator->byteStart;
            $spanEnd = $locator->byteEnd;
            $partLen = $spanEnd - $spanStart;
            $unitAtoms = $this->byUnit[$locator->kind . ':' . $locator->unitId->value] ?? [];
            foreach ($unitAtoms as $atom) {
                $ovStart = max($spanStart, $atom['byteStart']);
                $ovEnd = min($spanEnd, $atom['byteEnd']);
                if ($ovStart < $ovEnd) {
                    $ranges[] = new AtomicByteRange(
                        $offset + ($ovStart - $spanStart),
                        $offset + ($ovEnd - $spanStart),
                        $atom['kind'],
                    );
                }
            }
            $offset += $partLen + ($spanIndex < $lastIndex ? $joinerLen : 0);
        }

        return $ranges;
    }
}
