<?php
declare(strict_types=1);

namespace KnowKit\Application\Validation;

/**
 * Typed per-unit cache for SpanAssembler.
 *
 * @internal
 */
final class SpanAssemblerCache
{
    /** @var array<string, string> */
    public array $hash = [];

    /** @var array<string, bool> */
    public array $utf8 = [];

    /**
     * Per-block span containment index built lazily on first access.
     *
     * @var array<string, array{
     *     exact: array<string, list<mixed>>,
     *     byUnit: array<string, list<array{start: int, end: int, bbox: mixed}>>
     * }>
     */
    public array $blockSpans = [];
}
