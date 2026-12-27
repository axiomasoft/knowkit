<?php
declare(strict_types=1);

namespace KnowKit\Application\Validation;

use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\IrDocument;

/** Shared single-pass index of IR pages, segments, and blocks used by SpanAssembler and CanonicalMap. */
final readonly class IndexedIrDocument
{
    /**
     * @param array<string, JsonObject> $units Keyed by "pageId:<id>" or "segmentId:<id>"
     * @param array<string, JsonObject> $blocks Keyed by blockId
     */
    private function __construct(
        public IrDocument $document,
        public array $units,
        public array $blocks,
    ) {
    }

    public static function fromDocument(IrDocument $document): self
    {
        $ir = $document->toWire();
        $units = [];
        $blocks = [];
        foreach (['pages' => 'pageId', 'segments' => 'segmentId'] as $collection => $key) {
            foreach ($ir->get($collection) as $unit) {
                $units[$key . ':' . $unit->get($key)] = $unit;
            }
        }
        foreach ($ir->get('blocks') as $block) {
            $blocks[$block->get('blockId')] = $block;
        }

        return new self($document, $units, $blocks);
    }
}
