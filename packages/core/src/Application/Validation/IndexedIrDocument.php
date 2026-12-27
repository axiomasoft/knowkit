<?php
declare(strict_types=1);

namespace KnowKit\Application\Validation;

use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\IrDocument;

/** Shared single-pass index of IR pages, segments, and blocks used across validation, artifacts, and distillation. */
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
                if ($unit instanceof JsonObject) {
                    $units[$key . ':' . (string) $unit->get($key)] = $unit;
                }
            }
        }
        foreach ($ir->get('blocks') as $block) {
            if ($block instanceof JsonObject) {
                $blocks[(string) $block->get('blockId')] = $block;
            }
        }

        return new self($document, $units, $blocks);
    }

    /** @return list<JsonObject> */
    public function orderedBlocks(): array
    {
        $ordered = array_values($this->blocks);
        usort($ordered, static function (JsonObject $a, JsonObject $b): int {
            $cmp = (int) $a->get('order') <=> (int) $b->get('order');
            return $cmp !== 0 ? $cmp : strcmp((string) $a->get('blockId'), (string) $b->get('blockId'));
        });

        return $ordered;
    }

    public function unitText(string $kind, string $id): string
    {
        $key = ($kind === 'page' ? 'pageId:' : 'segmentId:') . $id;
        $unit = $this->units[$key] ?? null;

        return $unit instanceof JsonObject ? (string) $unit->get('text') : '';
    }

    public function pageLabel(string $pageId): string
    {
        $page = $this->units['pageId:' . $pageId] ?? null;
        if (!$page instanceof JsonObject) {
            return $pageId;
        }
        $printed = $page->get('printedLabel');

        return is_string($printed) && $printed !== ''
            ? $printed
            : ('p.' . (string) $page->get('physicalNo'));
    }

    public function sliceBlockText(JsonObject $block, string $glue = ''): string
    {
        $parts = [];
        foreach ($block->get('spans') as $span) {
            if (!$span instanceof JsonObject) {
                continue;
            }
            $kind = (string) $span->get('kind');
            $start = (int) $span->get('byteStart');
            $end = (int) $span->get('byteEnd');
            $unitText = $this->unitText(
                $kind,
                $kind === 'page' ? (string) $span->get('pageId') : (string) $span->get('segmentId'),
            );
            if ($unitText !== '' && $end > $start && $end <= strlen($unitText)) {
                $parts[] = substr($unitText, $start, $end - $start);
            }
        }

        return implode($glue, $parts);
    }

    public function totalTextBytes(): int
    {
        $bytes = 0;
        foreach ($this->units as $unit) {
            $bytes += strlen((string) $unit->get('text'));
        }

        return $bytes;
    }

    public function corpusText(): string
    {
        $parts = [];
        foreach ($this->units as $unit) {
            $parts[] = (string) $unit->get('text');
        }

        return implode("\n", $parts);
    }
}
