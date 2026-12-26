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
}
