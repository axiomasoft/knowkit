<?php
declare(strict_types=1);

namespace KnowKit\Application\Chunking;

use KnowKit\Application\Validation\SpanAssembler;
use KnowKit\Domain\{DocumentId, DocumentRevisionRef, IrDocument, Sha256, Span, TextLocator};
use KnowKit\Domain\Contract\JsonObject;

/** Uses the existing canonical span verifier, including full revision and tenant binding. */
final readonly class CanonicalMap
{
    public SpanAssembler $assembler;
    /** @var array<string, JsonObject> */
    public array $blocks;
    /** @var array<string, JsonObject> */
    private array $units;
    private CanonicalMapCache $cache;

    public function __construct(IrDocument $document, DocumentRevisionRef $revision, DocumentId $documentId)
    {
        $this->assembler = new SpanAssembler($document, $revision, $documentId);
        $this->blocks = $this->assembler->index->blocks;
        $this->units = $this->assembler->index->units;
        $this->cache = new CanonicalMapCache();
    }

    public function span(JsonObject $locator): Span
    {
        $key = $locator->get('kind') === 'page' ? 'pageId' : 'segmentId';
        $unit = $this->units[$key . ':' . $locator->get($key)];
        return new Span(TextLocator::fromWire($locator), new Sha256($unit->get('textDigest')));
    }

    /**
     * @param list<JsonObject> $locators
     * @return list<Span>
     */
    public function spans(array $locators): array
    {
        return array_map($this->span(...), $locators);
    }

    /** @param list<Span> $spans */
    public function text(array $spans): string
    {
        return $this->assembler->assemble($spans, count($spans) > 1 ? "\n" : null);
    }

    /**
     * @param list<Span> $spans
     * @return list<JsonObject>
     */
    public function wire(array $spans): array
    {
        return array_map(
            static fn(Span $s): JsonObject => $s->locator->toWire()->with('textDigest', $s->textDigest->value),
            $spans,
        );
    }

    /** @return list<string> */
    public function path(JsonObject $block): array
    {
        $id = $block->get('blockId');
        if (isset($this->cache->path[$id])) {
            return $this->cache->path[$id];
        }
        $nodes = [$id];
        while (($parent = $block->get('parentId')) !== null) {
            $nodes[] = $parent;
            $block = $this->blocks[$parent];
        }
        // Callers pop this list. Copy-on-write keeps the cached path intact.
        return $this->cache->path[$id] = array_reverse($nodes);
    }

    /**
     * Inherited headings are search context with their own refs, never added to quote spans.
     *
     * @return list<JsonObject>
     */
    public function headings(JsonObject $block): array
    {
        $id = $block->get('blockId');
        if (isset($this->cache->headings[$id])) {
            return $this->cache->headings[$id];
        }
        $context = [];
        foreach (array_slice($this->path($block), 0, -1) as $ancestor) {
            $parent = $this->blocks[$ancestor];
            if ($parent->get('kind') === 'heading' && $parent->get('spans') !== []) {
                $context[] = $this->headingContext($parent);
            }
        }
        return $this->cache->headings[$id] = $context;
    }

    private function headingContext(JsonObject $heading): JsonObject
    {
        $id = $heading->get('blockId');
        if (isset($this->cache->headingContext[$id])) {
            return $this->cache->headingContext[$id];
        }
        return $this->cache->headingContext[$id] = $this->context('inherited_heading', $this->spans($heading->get('spans')));
    }

    /** @param list<Span> $spans */
    public function context(string $role, array $spans): JsonObject
    {
        $block = $this->blocks[$spans[0]->locator->blockId->value];
        return new JsonObject([
            'role' => $role,
            'origin' => $block->get('origin'),
            'provenance' => $block->get('provenance'),
            'isQuote' => false,
            'spans' => $this->wire($spans),
            'joiner' => count($spans) > 1 ? "\n" : null,
            'text' => $this->text($spans),
        ]);
    }
}
