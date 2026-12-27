<?php

declare(strict_types=1);

namespace KnowKit\Application\Retrieval\Pruning;

use KnowKit\Application\Chunking\CanonicalMap;
use KnowKit\Application\Retrieval\CitationWireBuilder;
use KnowKit\Domain\Chunk;
use KnowKit\Domain\Contract\HashDomain;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\IrDocument;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\Pruning\AtomicByteRange;
use KnowKit\Domain\Pruning\PrunedSelection;
use KnowKit\Domain\Span;
use KnowKit\Domain\TextLocator;
use KnowKit\Domain\Ulid;

final readonly class SubspanProjector
{
    /**
     * @param list<AtomicByteRange> $atomicRanges
     */
    public function project(
        Chunk $chunk,
        IrDocument $document,
        array $atomicRanges,
        PrunedSelection $selection,
        CanonicalMap $map,
        string $joiner = ' … ',
        bool $strictAtomRejection = false,
        ?int $maxKeptBytes = null,
        ?string $chunkJoiner = null,
        ?JsonObject $chunkMetadata = null,
        ?Ulid $citationId = null,
    ): JsonObject {
        if (!$selection->chunkRef->equals($chunk->ref)) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
        }
        if (preg_match('//u', $joiner) !== 1 || mb_strlen($joiner, 'UTF-8') < 1 || mb_strlen($joiner, 'UTF-8') > 16) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
        }

        $chunkText = $chunk->text();
        $textLen = strlen($chunkText);
        foreach ($atomicRanges as $atom) {
            if ($atom->endByte > $textLen) {
                throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
            }
        }

        $ranges = $this->validateSubspans($selection, $chunkText, $textLen);
        $protected = $this->protectAtomicRanges($ranges, $atomicRanges, $chunkText, $textLen, $strictAtomRejection);
        $merged = $this->mergeRanges($protected, $maxKeptBytes);
        $mappedSpans = $this->mapToCanonicalSpans($merged, $chunk, $chunkText, $map, $chunkJoiner);

        return $this->assembleCitationFragment(
            $chunk,
            $map,
            $mappedSpans,
            $joiner,
            $maxKeptBytes,
            $chunkMetadata,
            $citationId,
        );
    }

    /**
     * 1. Validate raw subspans: bounds, strict ascending non-overlapping, UTF-8 boundaries.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function validateSubspans(PrunedSelection $selection, string $chunkText, int $textLen): array
    {
        $ranges = [];
        $prevEnd = 0;
        foreach ($selection->subspans as $subspan) {
            $start = $subspan->startByte;
            $end = $subspan->endByte;
            if ($start < 0 || $start >= $end || $end > $textLen || $start < $prevEnd) {
                throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
            }
            self::assertUtf8Slice($chunkText, $start, $end, $textLen);
            $ranges[] = [$start, $end];
            $prevEnd = $end;
        }

        return $ranges;
    }

    /**
     * 2. Enforce indivisible AtomicByteRange protection via sorted sweep.
     *
     * @param list<array{0: int, 1: int}> $ranges
     * @param list<AtomicByteRange> $atomicRanges
     * @return list<array{0: int, 1: int}>
     */
    private function protectAtomicRanges(
        array $ranges,
        array $atomicRanges,
        string $chunkText,
        int $textLen,
        bool $strictAtomRejection,
    ): array {
        $sortedAtoms = $atomicRanges;
        usort($sortedAtoms, static fn (AtomicByteRange $a, AtomicByteRange $b): int =>
            ($a->startByte <=> $b->startByte) ?: ($b->endByte <=> $a->endByte));
        $atomCount = count($sortedAtoms);
        $protected = [];
        foreach ($ranges as [$start, $end]) {
            if ($atomCount > 0) {
                $changed = true;
                while ($changed) {
                    $changed = false;
                    foreach ($sortedAtoms as $atom) {
                        if ($atom->startByte >= $end) {
                            break;
                        }
                        if ($atom->overlaps($start, $end) && !$atom->isContainedIn($start, $end)) {
                            if ($strictAtomRejection) {
                                throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
                            }
                            $start = min($start, $atom->startByte);
                            $end = max($end, $atom->endByte);
                            $changed = true;
                        }
                    }
                }
            }
            self::assertUtf8Slice($chunkText, $start, $end, $textLen);
            $protected[] = [$start, $end];
        }

        return $protected;
    }

    /**
     * Merge any overlapping or touching ranges produced by atom expansion and enforce byte ceiling.
     *
     * @param list<array{0: int, 1: int}> $protected
     * @return list<array{0: int, 1: int}>
     */
    private function mergeRanges(array $protected, ?int $maxKeptBytes): array
    {
        $merged = [];
        foreach ($protected as [$start, $end]) {
            $lastIndex = count($merged) - 1;
            if ($lastIndex >= 0 && $start <= $merged[$lastIndex][1]) {
                $merged[$lastIndex][1] = max($merged[$lastIndex][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        if ($maxKeptBytes !== null) {
            $keptBytes = 0;
            foreach ($merged as [$start, $end]) {
                $keptBytes += $end - $start;
            }
            if ($keptBytes > $maxKeptBytes) {
                throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
            }
        }

        return $merged;
    }

    /**
     * 3. Map chunk-local byte ranges back to canonical IrDocument Spans.
     *
     * @param list<array{0: int, 1: int}> $merged
     * @return non-empty-list<Span>
     */
    private function mapToCanonicalSpans(
        array $merged,
        Chunk $chunk,
        string $chunkText,
        CanonicalMap $map,
        ?string $chunkJoiner,
    ): array {
        $spanSegments = $this->resolveChunkSpanSegments($chunk, $chunkText, $map, $chunkJoiner);
        $mappedSpans = [];
        foreach ($merged as [$start, $end]) {
            $matchedAny = false;
            foreach ($spanSegments as $segment) {
                $ovStart = max($start, $segment['localStart']);
                $ovEnd = min($end, $segment['localEnd']);
                if ($ovStart >= $ovEnd) {
                    continue;
                }
                $matchedAny = true;
                $dStart = $ovStart - $segment['localStart'];
                $dEnd = $ovEnd - $segment['localStart'];
                $mappedSpans[] = $this->sliceSpan($segment['span'], $dStart, $dEnd);
            }
            if (!$matchedAny) {
                throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
            }
        }

        if ($mappedSpans === [] || count($mappedSpans) > 64) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
        }

        return $mappedSpans;
    }

    /**
     * 4. Verify via SpanAssembler, recompute fragmentDigest, and build the citation fragment.
     *
     * @param non-empty-list<Span> $mappedSpans
     */
    private function assembleCitationFragment(
        Chunk $chunk,
        CanonicalMap $map,
        array $mappedSpans,
        string $joiner,
        ?int $maxKeptBytes,
        ?JsonObject $chunkMetadata,
        ?Ulid $citationId,
    ): JsonObject {
        $effectiveJoiner = count($mappedSpans) > 1 ? $joiner : null;
        $prunedText = $map->assembler->assemble($mappedSpans, $effectiveJoiner);
        if ($maxKeptBytes !== null && strlen($prunedText) > $maxKeptBytes) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
        }
        $fragmentDigest = hash('sha256', $prunedText);

        $origin = $chunkMetadata?->get('origin') ?? 'source';
        if (!is_string($origin) || !in_array($origin, ['source', 'ocr'], true)) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
        }
        $supportingRefs = $chunkMetadata?->get('supportingRefs');
        $wireSpans = $map->wire($mappedSpans);

        $effectiveCitationId = $citationId ?? Ulid::fromHashDomain(
            HashDomain::EvidenceSet,
            new JsonObject([
                'kind' => 'pruned_citation',
                'chunkId' => $chunk->ref->chunkId->value,
                'contentDigest' => $fragmentDigest,
                'spans' => $wireSpans,
            ]),
        );

        return CitationWireBuilder::fragment(
            $effectiveCitationId,
            $chunk,
            $prunedText,
            $effectiveJoiner,
            $fragmentDigest,
            $origin,
            $wireSpans,
            'pruned_verbatim_subspans',
            is_array($supportingRefs) ? array_values($supportingRefs) : null,
        );
    }

    private static function assertUtf8Slice(string $text, int $start, int $end, int $textLen): void
    {
        if ((ord($text[$start]) & 0xC0) === 0x80) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
        }
        if ($end < $textLen && (ord($text[$end]) & 0xC0) === 0x80) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
        }
        $zwj = "\xE2\x80\x8D";
        foreach ([$start, $end] as $cut) {
            if (($cut >= 3 && substr($text, $cut - 3, 3) === $zwj) || substr($text, $cut, 3) === $zwj) {
                throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
            }
        }
        $slice = substr($text, $start, $end - $start);
        if ($slice === '' || preg_match('//u', $slice) !== 1) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan');
        }
    }

    /**
     * @return list<array{span: Span, localStart: int, localEnd: int}>
     */
    private function resolveChunkSpanSegments(
        Chunk $chunk,
        string $chunkText,
        CanonicalMap $map,
        ?string $chunkJoiner,
    ): array {
        $spans = $chunk->spans;
        if (count($spans) === 1) {
            if ($map->assembler->assemble([$spans[0]], null) !== $chunkText) {
                throw new DomainFailure(Outcome::Incompatible, 'source_text_mismatch');
            }

            return [[
                'span' => $spans[0],
                'localStart' => 0,
                'localEnd' => strlen($chunkText),
            ]];
        }

        $parts = [];
        foreach ($spans as $span) {
            $parts[] = $map->assembler->assemble([$span], null);
        }

        if ($chunkJoiner === null) {
            $firstLen = strlen($parts[0]);
            $secondPos = strpos($chunkText, $parts[1], $firstLen);
            if ($secondPos === false) {
                throw new DomainFailure(Outcome::Incompatible, 'source_text_mismatch');
            }
            $chunkJoiner = substr($chunkText, $firstLen, $secondPos - $firstLen);
        }

        if (implode($chunkJoiner, $parts) !== $chunkText) {
            throw new DomainFailure(Outcome::Incompatible, 'source_text_mismatch');
        }

        $segments = [];
        $offset = 0;
        $joinerLen = strlen($chunkJoiner);
        foreach ($spans as $index => $span) {
            $partLen = strlen($parts[$index]);
            $segments[] = [
                'span' => $span,
                'localStart' => $offset,
                'localEnd' => $offset + $partLen,
            ];
            $offset += $partLen + $joinerLen;
        }

        return $segments;
    }

    private function sliceSpan(Span $span, int $deltaStart, int $deltaEnd): Span
    {
        $loc = $span->locator;
        $newStart = $loc->byteStart + $deltaStart;
        $newEnd = $loc->byteStart + $deltaEnd;

        $locator = $loc->kind === 'page'
            ? TextLocator::page(
                $loc->unitId,
                $loc->physicalNo ?? throw new DomainFailure(Outcome::Incompatible, 'invalid_pruned_subspan'),
                $loc->printedLabel,
                $loc->blockId,
                $newStart,
                $newEnd,
                $loc->bbox,
            )
            : TextLocator::segment(
                $loc->unitId,
                $loc->blockId,
                $newStart,
                $newEnd,
            );

        return new Span($locator, $span->textDigest);
    }
}
