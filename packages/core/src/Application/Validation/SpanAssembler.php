<?php
declare(strict_types=1);

namespace KnowKit\Application\Validation;

use KnowKit\Domain\{Chunk, DocumentId, DocumentRevisionRef, DomainFailure, IrDocument, Outcome, Span};
use KnowKit\Domain\Contract\{ContractViolation, Jcs, JsonObject};

/** Exact canonical slices, in declared order; never reconstruct from search snippets. */
final readonly class SpanAssembler
{
    public IndexedIrDocument $index;
    /** Unit hash and UTF-8 flag. Span::slice repeats both for every subrange of the same immutable text. */
    private SpanAssemblerCache $cache;

    public function __construct(
        private IrDocument $document,
        private DocumentRevisionRef $revision,
        private ?DocumentId $documentId = null,
        ?IndexedIrDocument $index = null,
    ) {
        $ir = $document->toWire();
        if ($ir->get('tenantId') !== $revision->sourceRef->tenantId->value) {
            self::fail('scope_mismatch', Outcome::Denied);
        }
        if (
            $ir->get('sourceVersionId') !== $revision->sourceRef->sourceVersionId->value
            || Jcs::canonicalize($ir->get('parserSignature')) !== Jcs::canonicalize($revision->parserSignature->toWire())
            || hash('sha256', $document->canonical()) !== $revision->irDigest->value
        ) {
            self::fail('immutable_conflict');
        }
        $this->index = ($index !== null && $index->document === $document)
            ? $index
            : IndexedIrDocument::fromDocument($document);
        $this->cache = new SpanAssemblerCache();
    }

    /** @param array<array-key,mixed> $spans Checked here as a nonempty bounded ordered list of Span. */
    public function assemble(array $spans, ?string $joiner): string
    {
        if (
            !array_is_list($spans)
            || $spans === []
            || count($spans) > 1024
            || ((count($spans) > 1) !== ($joiner !== null))
            || ($joiner !== null && (preg_match('//u', $joiner) !== 1 || mb_strlen($joiner, 'UTF-8') < 1
                || mb_strlen($joiner, 'UTF-8') > 16))
        ) {
            self::fail('invalid_span');
        }
        $parts = [];
        foreach ($spans as $span) {
            if (!$span instanceof Span) {
                self::fail('invalid_span');
            }
            $loc = $span->locator;
            $block = $this->index->blocks[$loc->blockId->value] ?? null;
            $key = $loc->kind === 'page' ? 'pageId' : 'segmentId';
            $unitKey = $key . ':' . $loc->unitId->value;
            $unit = $this->index->units[$unitKey] ?? null;
            if ($block === null || $unit === null) {
                self::fail('unknown_reference');
            }
            if (
                $key === 'pageId'
                && ($unit->get('physicalNo') !== $loc->physicalNo
                    || $unit->get('printedLabel') !== $loc->printedLabel)
            ) {
                self::fail('binding_mismatch');
            }
            // Chunking may take a subrange, but cannot fabricate a block's source range or geometry.
            if (!$this->containsSpan($loc->blockId->value, $block, $loc)) {
                self::fail('binding_mismatch');
            }
            try {
                $parts[] = $this->slice($span, $unit, $unitKey);
            } catch (ContractViolation $error) {
                self::fail($error->errorCode);
            }
        }
        return implode($joiner ?? '', $parts);
    }

    private function containsSpan(string $blockId, JsonObject $block, \KnowKit\Domain\TextLocator $loc): bool
    {
        if (!isset($this->cache->blockSpans[$blockId])) {
            $exact = [];
            $byUnit = [];
            foreach ($block->get('spans') as $original) {
                $kind = (string) $original->get('kind');
                $unitId = (string) $original->get($kind === 'page' ? 'pageId' : 'segmentId');
                $start = (int) $original->get('byteStart');
                $end = (int) $original->get('byteEnd');
                $bbox = $original->get('bbox');
                $unitBucket = $kind . ':' . $unitId;
                $exact[$unitBucket . ':' . $start . ':' . $end][] = $bbox;
                $byUnit[$unitBucket][] = ['start' => $start, 'end' => $end, 'bbox' => $bbox];
            }
            $this->cache->blockSpans[$blockId] = ['exact' => $exact, 'byUnit' => $byUnit];
        }
        $indexed = $this->cache->blockSpans[$blockId];
        $unitBucket = $loc->kind . ':' . $loc->unitId->value;
        $exactKey = $unitBucket . ':' . $loc->byteStart . ':' . $loc->byteEnd;
        if (isset($indexed['exact'][$exactKey])) {
            if ($loc->bbox === null) {
                return true;
            }
            foreach ($indexed['exact'][$exactKey] as $origBbox) {
                if (self::bboxMatches($loc->bbox, $origBbox)) {
                    return true;
                }
            }
        }
        foreach ($indexed['byUnit'][$unitBucket] ?? [] as $entry) {
            if (
                $entry['start'] <= $loc->byteStart
                && $entry['end'] >= $loc->byteEnd
                && ($loc->bbox === null || self::bboxMatches($loc->bbox, $entry['bbox']))
            ) {
                return true;
            }
        }

        return false;
    }

    private static function bboxMatches(\KnowKit\Domain\Bbox $bbox, mixed $original): bool
    {
        return $original instanceof JsonObject
            && $original->count() === 7
            && $original->get('space') === 'page-millionths-top-left-v1'
            && $original->get('origin') === 'top-left'
            && $original->get('view') === 'rotated-page'
            && $original->get('x0') === $bbox->x0
            && $original->get('y0') === $bbox->y0
            && $original->get('x1') === $bbox->x1
            && $original->get('y1') === $bbox->y1;
    }

    /**
     * Same checks as Span::slice then TextLocator::slice. The unit hash and UTF-8 scan are once per unit,
     * not once per subrange; digest is still compared before the UTF-8 check.
     */
    private function slice(Span $span, JsonObject $unit, string $unitKey): string
    {
        $text = $unit->get('text');
        if (!isset($this->cache->hash[$unitKey])) {
            $this->cache->hash[$unitKey] = hash('sha256', $text);
        }
        if (!hash_equals($span->textDigest->value, $this->cache->hash[$unitKey])) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }
        if (!isset($this->cache->utf8[$unitKey])) {
            $this->cache->utf8[$unitKey] = preg_match('//u', $text) === 1;
        }
        if ($this->cache->utf8[$unitKey] !== true) {
            throw new \InvalidArgumentException('UTF8 required');
        }
        $loc = $span->locator;
        $length = strlen($text);
        if ($loc->byteEnd > $length) {
            throw new ContractViolation('span_out_of_range');
        }
        if ((ord($text[$loc->byteStart]) & 0xC0) === 0x80
            || ($loc->byteEnd < $length && (ord($text[$loc->byteEnd]) & 0xC0) === 0x80)) {
            throw new ContractViolation('utf8_boundary');
        }
        return substr($text, $loc->byteStart, $loc->byteEnd - $loc->byteStart);
    }

    public function assertChunk(Chunk $chunk, ?string $joiner): void
    {
        if (!$chunk->ref->revisionRef->sourceRef->tenantId->equals($this->revision->sourceRef->tenantId)) {
            self::fail('scope_mismatch', Outcome::Denied);
        }
        if (!$chunk->ref->revisionRef->equals($this->revision)) {
            self::fail('immutable_conflict');
        }
        if ($this->documentId === null) {
            self::fail('document_binding_required');
        }
        if (!$chunk->documentId->equals($this->documentId)) {
            self::fail('binding_mismatch');
        }
        if ($chunk->text() !== $this->assemble($chunk->spans, $joiner)) {
            self::fail('source_text_mismatch');
        }
    }

    private static function fail(string $code, Outcome $outcome = Outcome::Incompatible): never
    {
        throw new DomainFailure($outcome, $code);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['revision' => $this->revision];
    }
}
