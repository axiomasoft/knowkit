<?php

declare(strict_types=1);

namespace KnowKit\Application\SourceNavigation;

use KnowKit\Domain\Navigation\Projection;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Outcome;

/** @internal Whitespace-only baseline; no trim, casefold, punctuation or canonical normalization. */
final class WhitespaceProjection
{
    /** Whitespace runs collapse to one space; every other code point keeps its own map entry. */
    private const RUN = '/\G(([\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+)|([^\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+))/u';

    public function project(string $text): Projection
    {
        $projected = '';
        $runs = '';
        $flags = '';
        $offset = 0;
        $length = strlen($text);
        $hasCollapsed = false;
        while ($offset < $length && preg_match(self::RUN, $text, $match, 0, $offset) === 1) {
            $original = $match[0];
            $runLen = strlen($original);
            $end = $offset + $runLen;
            $projectedStart = strlen($projected);
            if (($match[2] ?? '') !== '') {
                $projected .= ' ';
                $runs .= pack('N4', $projectedStart, $projectedStart + 1, $offset, $end);
                $flags .= "\x00";
                if ($original !== ' ') {
                    $hasCollapsed = true;
                }
            } else {
                $projected .= $original;
                $runs .= pack('N4', $projectedStart, $projectedStart + $runLen, $offset, $end);
                $flags .= "\x01";
            }
            $offset = $end;
        }
        if ($offset !== $length) {
            throw new DomainFailure(Outcome::Incompatible, 'projection_failed');
        }
        if (!$hasCollapsed && $projected === $text) {
            return Projection::identity($text);
        }

        return Projection::fromRuns($projected, $runs, $flags);
    }
}
