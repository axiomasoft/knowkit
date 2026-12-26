<?php

declare(strict_types=1);

namespace KnowKit\Domain;

use KnowKit\Domain\Contract\JsonObject;

/** A search-only whitespace representation with explicit ranges into immutable citation spans. */
final readonly class EvidenceRepresentation
{
    private FrozenJson $value;

    public function __construct(JsonObject $fragment)
    {
        $text = $fragment->get('text');
        if (!is_string($text) || preg_match('//u', $text) !== 1) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_utf8');
        }
        $spanEntries = $this->spanIntervals($fragment, $text);
        preg_match_all('/\s+|[^\s]+/u', $text, $matches, PREG_OFFSET_CAPTURE);
        $normalized = '';
        $mapping = [];
        $textLength = strlen($text);
        $spanCursor = 0;
        $spanCount = count($spanEntries);
        foreach ($matches[0] as [$token, $start]) {
            $tokenLength = strlen($token);
            $whitespace = strspn($token, " \t\n\r\f\v") === $tokenLength
                || (preg_match('/[\x80-\xff]/', $token) === 1 && preg_match('/^\s+$/u', $token) === 1);
            if ($whitespace && ($normalized === '' || $start + $tokenLength === $textLength)) {
                continue;
            }
            $end = $start + $tokenLength;
            while ($spanCursor < $spanCount && $spanEntries[$spanCursor]['end'] <= $start) {
                $spanCursor++;
            }
            $ranges = [];
            for ($i = $spanCursor; $i < $spanCount && $spanEntries[$i]['start'] < $end; $i++) {
                $entry = $spanEntries[$i];
                $left = max($start, $entry['start']);
                $right = min($end, $entry['end']);
                if ($left < $right) {
                    $ranges[] = new JsonObject([
                        'spanIndex' => $entry['index'],
                        'byteStart' => $entry['byteStart'] + $left - $entry['start'],
                        'byteEnd' => $entry['byteStart'] + $right - $entry['start'],
                    ]);
                }
            }
            $value = $whitespace ? ' ' : $token;
            $normStart = strlen($normalized);
            $mapping[] = new JsonObject([
                'normalizedByteStart' => $normStart,
                'normalizedByteEnd' => $normStart + strlen($value),
                'sourceRanges' => $ranges,
            ]);
            $normalized .= $value;
        }
        $this->value = new FrozenJson(new JsonObject([
            'revision' => 'canonical-whitespace:1',
            'citationId' => $fragment->get('citation')->get('citationId'),
            'fragmentDigest' => $fragment->get('fragmentDigest'),
            'normalizedText' => $normalized,
            'mapping' => $mapping,
        ]));
    }

    public function toWire(): JsonObject
    {
        return $this->value->toWire();
    }

    /**
     * Validate span coverage and precompute fragment-relative byte intervals for O(Tokens + Spans) mapping.
     *
     * @return list<array{index: int, start: int, end: int, byteStart: int}>
     */
    private function spanIntervals(JsonObject $fragment, string $text): array
    {
        $spans = $fragment->get('citation')?->get('spans');
        if (!is_array($spans) || $spans === []) {
            throw new DomainFailure(Outcome::Incompatible, 'binding_mismatch');
        }
        $joiner = $fragment->get('joiner');
        $joinerBytes = is_string($joiner) ? strlen($joiner) : 0;
        $intervals = [];
        $offset = 0;
        $last = count($spans) - 1;
        foreach ($spans as $index => $span) {
            if (!$span instanceof JsonObject || !is_int($span->get('byteStart')) || !is_int($span->get('byteEnd'))) {
                throw new DomainFailure(Outcome::Incompatible, 'binding_mismatch');
            }
            $byteStart = $span->get('byteStart');
            $length = $span->get('byteEnd') - $byteStart;
            if ($length < 1) {
                throw new DomainFailure(Outcome::Incompatible, 'binding_mismatch');
            }
            $intervals[] = ['index' => (int) $index, 'start' => $offset, 'end' => $offset + $length, 'byteStart' => $byteStart];
            $offset += $length;
            if ($index !== $last) {
                $offset += $joinerBytes;
            }
        }
        if ($offset !== strlen($text)) {
            throw new DomainFailure(Outcome::Incompatible, 'binding_mismatch');
        }
        return $intervals;
    }
}
