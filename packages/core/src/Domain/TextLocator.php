<?php
declare(strict_types=1);

namespace KnowKit\Domain;

use KnowKit\Domain\Contract\{JsonObject, LocatorConversion};

final readonly class TextLocator
{
    private function __construct(
        public string $kind,
        public LocalId $unitId,
        public ?int $physicalNo,
        public ?string $printedLabel,
        public LocalId $blockId,
        public int $byteStart,
        public int $byteEnd,
        public ?Bbox $bbox = null,
    ) {}

    public static function page(LocalId $pageId, int $physicalNo, ?string $printedLabel, LocalId $blockId,
        int $byteStart, int $byteEnd, ?Bbox $bbox = null): self
    {
        self::offsets($byteStart, $byteEnd);
        if ($physicalNo < 1 || $physicalNo > 4294967295) { throw new \InvalidArgumentException('Physical page must be 1-based'); }
        if ($printedLabel !== null) { ValueGuard::text($printedLabel, 64); }
        return new self('page', $pageId, $physicalNo, $printedLabel, $blockId, $byteStart, $byteEnd, $bbox);
    }

    public static function segment(LocalId $segmentId, LocalId $blockId, int $byteStart, int $byteEnd): self
    {
        self::offsets($byteStart, $byteEnd);
        return new self('segment', $segmentId, null, null, $blockId, $byteStart, $byteEnd, null);
    }

    public static function fromWire(JsonObject $wire): self
    {
        $kind = $wire->string('kind');
        $blockId = new LocalId($wire->string('blockId'));
        $byteStart = $wire->int('byteStart');
        $byteEnd = $wire->int('byteEnd');
        if ($kind === 'page') {
            if (!$wire->has('printedLabel')) {
                throw new \InvalidArgumentException('printedLabel member required on page locator');
            }
            if ($wire->has('segmentId')) {
                throw new \InvalidArgumentException('segmentId forbidden on page locator');
            }
            $bboxWire = $wire->optionalObject('bbox');
            $bbox = null;
            if ($bboxWire !== null) {
                if ($bboxWire->string('space') !== 'page-millionths-top-left-v1'
                    || $bboxWire->string('origin') !== 'top-left'
                    || $bboxWire->string('view') !== 'rotated-page') {
                    throw new \InvalidArgumentException('Unsupported bbox coordinate system');
                }
                $bbox = new Bbox($bboxWire->int('x0'), $bboxWire->int('y0'), $bboxWire->int('x1'), $bboxWire->int('y1'));
            }
            return self::page(
                new LocalId($wire->string('pageId')),
                $wire->int('physicalNo'),
                $wire->optionalString('printedLabel'),
                $blockId,
                $byteStart,
                $byteEnd,
                $bbox,
            );
        }
        if ($kind === 'segment') {
            foreach (['pageId', 'physicalNo', 'printedLabel', 'bbox'] as $forbidden) {
                if ($wire->has($forbidden)) {
                    throw new \InvalidArgumentException($forbidden . ' forbidden on segment locator');
                }
            }
            return self::segment(
                new LocalId($wire->string('segmentId')),
                $blockId,
                $byteStart,
                $byteEnd,
            );
        }
        throw new \InvalidArgumentException('Unknown locator kind: ' . $kind);
    }

    public function toWire(): JsonObject
    {
        if ($this->kind === 'page') {
            $members = [
                'kind' => 'page',
                'pageId' => $this->unitId->value,
                'physicalNo' => $this->physicalNo,
                'printedLabel' => $this->printedLabel,
                'blockId' => $this->blockId->value,
                'byteStart' => $this->byteStart,
                'byteEnd' => $this->byteEnd,
            ];
            if ($this->bbox !== null) {
                $members['bbox'] = $this->bbox->toWire();
            }
            return new JsonObject($members);
        }
        return new JsonObject([
            'kind' => 'segment',
            'segmentId' => $this->unitId->value,
            'blockId' => $this->blockId->value,
            'byteStart' => $this->byteStart,
            'byteEnd' => $this->byteEnd,
        ]);
    }

    public function physicalNo(): ?int { return $this->physicalNo; }

    public function sameUnit(self $other): bool
    {
        return $this->kind === $other->kind && $this->unitId->value === $other->unitId->value;
    }

    public function overlaps(self $other): bool
    {
        return $this->sameUnit($other)
            && $this->byteStart < $other->byteEnd
            && $other->byteStart < $this->byteEnd;
    }

    public function equals(self $other): bool
    {
        if ($this->kind !== $other->kind
            || $this->unitId->value !== $other->unitId->value
            || $this->physicalNo !== $other->physicalNo
            || $this->printedLabel !== $other->printedLabel
            || $this->blockId->value !== $other->blockId->value
            || $this->byteStart !== $other->byteStart
            || $this->byteEnd !== $other->byteEnd) {
            return false;
        }
        if ($this->bbox === null || $other->bbox === null) {
            return $this->bbox === $other->bbox;
        }
        return $this->bbox->x0 === $other->bbox->x0
            && $this->bbox->y0 === $other->bbox->y0
            && $this->bbox->x1 === $other->bbox->x1
            && $this->bbox->y1 === $other->bbox->y1;
    }

    public function slice(string $text): string
    {
        if (preg_match('//u', $text) !== 1) { throw new \InvalidArgumentException('UTF8 required'); }
        return LocatorConversion::resolveSpan($this->toWire()->with('text', $text))->get('text');
    }

    private static function offsets(int $start, int $end): void
    {
        if ($start < 0 || $end <= $start || $end > 4294967295) { throw new \InvalidArgumentException('Nonempty uint32 span required'); }
    }
}
