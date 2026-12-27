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
 *     text?: string,
 *     requiresRead?: bool,
 *     table?: array{rowRange: array{int, int}, cells: list<JsonObject>}
 * }
 * @phpstan-type PendingGroupState array{
 *     units: non-empty-list<UnitShape>,
 *     spanCount: int,
 *     text: string,
 *     contextPrefix: string,
 *     parentId: ?string,
 *     origin: string,
 *     provenanceJcs: string,
 *     contextCount: int,
 *     contextJcs: string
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
        /** @var PendingGroupState|null $pending */
        $pending = null;

        foreach ($map->blocks as $block) {
            $units = $this->unitsForBlock($map, $block);
            foreach ($units as $unit) {
                $this->processUnit($map, $budget, $accumulator, $block, $unit, $pending);
            }
        }
        if ($pending !== null) {
            $accumulator->emit($pending['units'], $pending['text']);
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
     * @param PendingGroupState|null $pending
     */
    private function processUnit(
        CanonicalMap $map,
        ChunkBudget $budget,
        ChunkEmissionAccumulator $accumulator,
        JsonObject $block,
        array $unit,
        ?array &$pending,
    ): void {
        if ($unit['spans'] === [] || ($unit['requiresRead'] ?? false)) {
            if ($pending !== null) {
                $accumulator->emit($pending['units'], $pending['text']);
                $pending = null;
            }
            $accumulator->followup($unit, 'canonical_text_required');
            return;
        }
        $spanCount = count($unit['spans']);
        $prefix = $this->contextPrefix($unit);
        $unitText = $spanCount <= 64 ? $map->text($unit['spans']) : null;
        if ($unitText !== null) {
            $unit['text'] = $unitText;
        }
        if ($unitText === null || !$this->within($budget, $prefix, $unitText)) {
            if ($pending !== null) {
                $accumulator->emit($pending['units'], $pending['text']);
                $pending = null;
            }
            if ($block->get('kind') !== 'text') {
                $accumulator->followup($unit, 'structural_unit_exceeds_budget');
                return;
            }
            $pieces = $this->split($map, $budget, $unit, $prefix);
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
        if ($pending !== null && (!$packable || !$this->compatibleWithPending($pending, $unit))) {
            $accumulator->emit($pending['units'], $pending['text']);
            $pending = null;
        }
        if (!$packable) {
            $accumulator->emit([$unit], $unitText);
            return;
        }
        if ($pending !== null) {
            $combinedSpans = $pending['spanCount'] + $spanCount;
            $combinedText = $pending['text'] . "\n" . $unitText;
            if ($combinedSpans > 64 || !$this->within($budget, $pending['contextPrefix'], $combinedText)) {
                $accumulator->emit($pending['units'], $pending['text']);
                $last = $pending['units'][array_key_last($pending['units'])];
                $lastText = $last['text'] ?? $map->text($last['spans']);
                $lastSpans = count($last['spans']);
                $prevMeta = $pending;
                $pending = null;
                if (
                    $budget->overlapBlocks === 1
                    && $last['whole']
                    && ($lastSpans + $spanCount) <= 64
                    && $this->within($budget, $prevMeta['contextPrefix'], $lastText . "\n" . $unitText)
                ) {
                    $pending = [
                        'units' => [$last, $unit],
                        'spanCount' => $lastSpans + $spanCount,
                        'text' => $lastText . "\n" . $unitText,
                        'contextPrefix' => $prevMeta['contextPrefix'],
                        'parentId' => $prevMeta['parentId'],
                        'origin' => $prevMeta['origin'],
                        'provenanceJcs' => $prevMeta['provenanceJcs'],
                        'contextCount' => $prevMeta['contextCount'],
                        'contextJcs' => $prevMeta['contextJcs'],
                    ];
                    return;
                }
            } else {
                $pending['units'][] = $unit;
                $pending['spanCount'] = $combinedSpans;
                $pending['text'] = $combinedText;
                return;
            }
        }
        $parentId = $block->get('parentId');
        $pending = [
            'units' => [$unit],
            'spanCount' => $spanCount,
            'text' => $unitText,
            'contextPrefix' => $prefix,
            'parentId' => is_string($parentId) ? $parentId : null,
            'origin' => (string) $block->get('origin'),
            'provenanceJcs' => Jcs::canonicalize($block->get('provenance')),
            'contextCount' => count($unit['context']),
            'contextJcs' => Jcs::canonicalize($unit['context']),
        ];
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
     * @param PendingGroupState $pending
     * @param UnitShape $unit
     */
    private function compatibleWithPending(array $pending, array $unit): bool
    {
        $block = $unit['block'];
        if ($pending['parentId'] !== $block->get('parentId')
            || $pending['origin'] !== $block->get('origin')) {
            return false;
        }
        if ($pending['contextCount'] !== count($unit['context'])) {
            return false;
        }
        if ($pending['provenanceJcs'] !== Jcs::canonicalize($block->get('provenance'))) {
            return false;
        }
        return $pending['contextJcs'] === Jcs::canonicalize($unit['context']);
    }

    /**
     * Sentence boundaries first; then byte boundaries on UTF-8 codepoints. Never trim canonical bytes.
     *
     * @param UnitShape $unit
     * @return list<UnitShape>
     */
    private function split(CanonicalMap $map, ChunkBudget $budget, array $unit, string $prefix): array
    {
        $pieces = [];
        // fits() joins this context to the quote with a newline. The quote bytes are already the span text,
        // so budget probes must not re-slice the unit on every codepoint.
        foreach ($unit['spans'] as $span) {
            $text = $map->text([$span]);
            $locator = $span->locator->toWire();
            $sentences = $this->splitter->split($text);
            $start = $locator->get('byteStart');
            $buffer = '';
            foreach ($sentences as $sentence) {
                if ($buffer !== '' && !$this->within($budget, $prefix, $buffer . $sentence)) {
                    $pieces[] = $this->sliceUnit($map, $unit, $locator, $start, strlen($buffer), $buffer);
                    $start += strlen($buffer);
                    $buffer = '';
                }
                while ($sentence !== '' && !$this->within($budget, $prefix, $sentence)) {
                    $room = min(strlen($sentence), $budget->maxBytes - strlen($prefix));
                    $cut = $room > 0 ? $this->maxFittingPrefix($budget, $prefix, $sentence, $room) : '';
                    if ($cut === '') {
                        return [];
                    }
                    $pieces[] = $this->sliceUnit($map, $unit, $locator, $start, strlen($cut), $cut);
                    $start += strlen($cut);
                    $sentence = substr($sentence, strlen($cut));
                }
                $buffer .= $sentence;
            }
            if ($buffer !== '') {
                $pieces[] = $this->sliceUnit($map, $unit, $locator, $start, strlen($buffer), $buffer);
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
    private function sliceUnit(CanonicalMap $map, array $unit, JsonObject $locator, int $start, int $length, string $sliceText): array
    {
        $unit['spans'] = [$map->span($locator->with('byteStart', $start)->with('byteEnd', $start + $length))];
        $unit['whole'] = false;
        $unit['text'] = $sliceText;
        return $unit;
    }
}
