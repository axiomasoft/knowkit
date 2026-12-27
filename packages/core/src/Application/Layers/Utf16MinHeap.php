<?php
declare(strict_types=1);

namespace KnowKit\Application\Layers;

/**
 * Min-heap ordering layer identifiers by UTF-16BE code-unit sequence, breaking ties by raw UTF-8 id.
 *
 * @internal
 * @extends \SplHeap<array{0: string, 1: string}>
 */
final class Utf16MinHeap extends \SplHeap
{
    protected function compare(mixed $value1, mixed $value2): int
    {
        /** @var array{0: string, 1: string} $value1 */
        /** @var array{0: string, 1: string} $value2 */
        return strcmp($value2[0], $value1[0]) ?: strcmp($value2[1], $value1[1]);
    }
}
