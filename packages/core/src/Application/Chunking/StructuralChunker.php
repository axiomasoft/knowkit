<?php
declare(strict_types=1);

namespace KnowKit\Application\Chunking;

use KnowKit\Domain\{ChunkSet, ChunkSetId, ChunkerProfile, DocumentId, DocumentRevisionRef, IrDocument, Span};
use KnowKit\Domain\Contract\{Jcs, JsonObject};
use KnowKit\Port\{ChunkSetBuilder, SpanSplitter, Tokenizer};

/**
 * Revision-bound implementation of the existing port. build() additionally returns
 * the immutable metadata sidecar needed by persistence and bounded read followups.
 * Reuses SpanAssembler (P2.5 adaptation of AgenTools GenericValidator); no donor runtime.
 *
 * @phpstan-type UnitShape array{
 *     block: JsonObject,
 *     spans: list<Span>,
 *     context: list<JsonObject>,
 *     whole: bool,
 *     requiresRead?: bool,
 *     table?: array{rowRange: array{int, int}, cells: list<JsonObject>}
 * }
 */
final readonly class StructuralChunker implements ChunkSetBuilder
{
    private SpanSplitter $splitter;
    private TableUnitGrouper $tableGrouper;

    public function __construct(
        public DocumentRevisionRef $revision,
        public DocumentId $documentId,
        private ?Tokenizer $tokenizer = null,
        ?SpanSplitter $splitter = null,
    ) {
        $this->splitter = $splitter ?? new SentenceSpanSplitter();
        $this->tableGrouper = new TableUnitGrouper();
    }

    public function revision(): DocumentRevisionRef
    {
        return $this->revision;
    }

    public function documentId(): DocumentId
    {
        return $this->documentId;
    }

    public function chunk(IrDocument $document, ChunkerProfile $profile): ChunkSet
    {
        return $this->build($document, $profile)->chunkSet;
    }

    public function build(IrDocument $document, ChunkerProfile $profile): ChunkingResult
    {
        $map = new CanonicalMap($document, $this->revision, $this->documentId);
        $budget = new ChunkBudget($profile, $this->tokenizer);
        $identity = new JsonObject([
            'representationVersion' => 'structural-chunkset:1',
            'revisionRef' => $this->revision->toWire(),
            'documentId' => $this->documentId->value,
            'chunkerSignature' => $profile->signature->toWire(),
        ]);
        $setId = new ChunkSetId(ChunkEmissionAccumulator::contentId($identity->with('identityKind', 'chunkset')));
        $accumulator = new ChunkEmissionAccumulator($this->revision, $this->documentId, $map, $setId);
        /** @var list<UnitShape> $pending */
        $pending = [];

        foreach ($map->blocks as $block) {
            $units = $this->unitsForBlock($map, $block);
            foreach ($units as $unit) {
                $this->processUnit($map, $budget, $accumulator, $block, $unit, $pending);
            }
        }
        if ($pending !== []) {
            $accumulator->emit($pending);
        }

        $manifest = $identity
            ->with('chunkSetId', $setId->value)
            ->with('chunks', $accumulator->entries())
            ->with('followups', $accumulator->followups())
            ->with('coverage', $document->toWire()->get('coverage'));

        return new ChunkingResult(new ChunkSet($this->revision, $setId, $profile->signature, $accumulator->chunks()), $manifest);
    }

    /**
     * @param UnitShape $unit
     * @param list<UnitShape> $pending
     */
    private function processUnit(
        CanonicalMap $map,
        ChunkBudget $budget,
        ChunkEmissionAccumulator $accumulator,
        JsonObject $block,
        array $unit,
        array &$pending,
    ): void {
        if ($unit['spans'] === [] || ($unit['requiresRead'] ?? false)) {
            if ($pending !== []) {
                $accumulator->emit($pending);
                $pending = [];
            }
            $accumulator->followup($unit, 'canonical_text_required');
            return;
        }
        if (!$this->fits($map, $budget, [$unit])) {
            if ($pending !== []) {
                $accumulator->emit($pending);
                $pending = [];
            }
            if ($block->get('kind') !== 'text') {
                $accumulator->followup($unit, 'structural_unit_exceeds_budget');
                return;
            }
            $pieces = $this->split($map, $budget, $unit);
            if ($pieces === []) {
                $accumulator->followup($unit, 'budget_exhausted');
            } else {
                foreach ($pieces as $piece) {
                    $accumulator->emit([$piece]);
                }
            }
            return;
        }
        $packable = $block->get('kind') === 'text';
        if ($pending !== [] && (!$packable || !$this->compatible($pending[0], $unit))) {
            $accumulator->emit($pending);
            $pending = [];
        }
        if (!$packable) {
            $accumulator->emit([$unit]);
            return;
        }
        if ($pending !== [] && !$this->fits($map, $budget, [...$pending, $unit])) {
            $accumulator->emit($pending);
            $last = $pending[array_key_last($pending)];
            $pending = [];
            if ($budget->overlapBlocks === 1 && $last['whole'] && $this->fits($map, $budget, [$last, $unit])) {
                $pending[] = $last;
            }
        }
        $pending[] = $unit;
    }

    /** @return list<UnitShape> */
    private function unitsForBlock(CanonicalMap $map, JsonObject $block): array
    {
        if ($block->get('kind') === 'table') {
            $units = $this->tableGrouper->group($map, $block);
            return $units === [] ? [$this->unit($map, $block)] : $units;
        }

        return [$this->unit($map, $block)];
    }

    /** @return UnitShape */
    private function unit(CanonicalMap $map, JsonObject $block): array
    {
        return [
            'block' => $block,
            'spans' => $map->spans($block->get('spans')),
            'context' => $map->headings($block),
            'whole' => true,
        ];
    }

    /**
     * @param UnitShape $a
     * @param UnitShape $b
     */
    private function compatible(array $a, array $b): bool
    {
        if ($a['block']->get('parentId') !== $b['block']->get('parentId')
            || $a['block']->get('origin') !== $b['block']->get('origin')) {
            return false;
        }
        if (Jcs::canonicalize($a['block']->get('provenance')) !== Jcs::canonicalize($b['block']->get('provenance'))) {
            return false;
        }
        return count($a['context']) === count($b['context'])
            && Jcs::canonicalize($a['context']) === Jcs::canonicalize($b['context']);
    }

    /** @param non-empty-list<UnitShape> $units */
    private function fits(CanonicalMap $map, ChunkBudget $budget, array $units): bool
    {
        /** @var list<Span> $spans */
        $spans = array_merge(...array_column($units, 'spans'));
        if (count($spans) > 64) {
            return false;
        }
        $parts = array_map(static fn(JsonObject $c): string => $c->get('text'), $units[0]['context']);
        $parts[] = $map->text($spans);
        return $budget->fits(implode("\n", $parts));
    }

    /**
     * Sentence boundaries first; then byte boundaries on UTF-8 codepoints. Never trim canonical bytes.
     *
     * @param UnitShape $unit
     * @return list<UnitShape>
     */
    private function split(CanonicalMap $map, ChunkBudget $budget, array $unit): array
    {
        $pieces = [];
        // fits() joins this context to the quote with a newline. The quote bytes are already the span text,
        // so budget probes must not re-slice the unit on every codepoint.
        $prefix = $this->contextPrefix($unit);
        foreach ($unit['spans'] as $span) {
            $text = $map->text([$span]);
            $locator = $span->locator->toWire();
            $sentences = $this->splitter->split($text);
            $start = $locator->get('byteStart');
            $buffer = '';
            foreach ($sentences as $sentence) {
                if ($buffer !== '' && !$this->within($budget, $prefix, $buffer . $sentence)) {
                    $pieces[] = $this->sliceUnit($map, $unit, $locator, $start, strlen($buffer));
                    $start += strlen($buffer);
                    $buffer = '';
                }
                while ($sentence !== '' && !$this->within($budget, $prefix, $sentence)) {
                    $room = min(strlen($sentence), $budget->maxBytes - strlen($prefix));
                    $cut = $room > 0 ? $this->maxFittingPrefix($budget, $prefix, $sentence, $room) : '';
                    if ($cut === '') {
                        return [];
                    }
                    $pieces[] = $this->sliceUnit($map, $unit, $locator, $start, strlen($cut));
                    $start += strlen($cut);
                    $sentence = substr($sentence, strlen($cut));
                }
                $buffer .= $sentence;
            }
            if ($buffer !== '') {
                $pieces[] = $this->sliceUnit($map, $unit, $locator, $start, strlen($buffer));
            }
        }
        return $pieces;
    }

    /** Binary search over UTF-8 codepoint counts to avoid O(L^2) shrinking and mb_strcut rounding loops. */
    private function maxFittingPrefix(ChunkBudget $budget, string $prefix, string $sentence, int $maxRoom): string
    {
        $candidate = mb_strcut($sentence, 0, $maxRoom, 'UTF-8');
        if ($candidate === '' || $this->within($budget, $prefix, $candidate)) {
            return $candidate;
        }
        $lo = 0;
        $hi = mb_strlen($candidate, 'UTF-8') - 1;
        $best = '';
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            $probe = mb_substr($candidate, 0, $mid, 'UTF-8');
            if ($this->within($budget, $prefix, $probe)) {
                $best = $probe;
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        return $best;
    }

    /** @param UnitShape $unit */
    private function contextPrefix(array $unit): string
    {
        $texts = [];
        foreach ($unit['context'] as $context) {
            $texts[] = $context->get('text');
        }
        return $texts === [] ? '' : implode("\n", $texts) . "\n";
    }

    private function within(ChunkBudget $budget, string $prefix, string $slice): bool
    {
        return $budget->fits($prefix === '' ? $slice : $prefix . $slice);
    }

    /**
     * @param UnitShape $unit
     * @return UnitShape
     */
    private function sliceUnit(CanonicalMap $map, array $unit, JsonObject $locator, int $start, int $length): array
    {
        $unit['spans'] = [$map->span($locator->with('byteStart', $start)->with('byteEnd', $start + $length))];
        $unit['whole'] = false;
        return $unit;
    }
}
