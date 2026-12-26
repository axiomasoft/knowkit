<?php
declare(strict_types=1);

namespace KnowKit\Application\Chunking;

use KnowKit\Domain\Contract\JsonObject;

/**
 * Typed memo cache for CanonicalMap path and heading lookups.
 *
 * @internal
 */
final class CanonicalMapCache
{
    /** @var array<string, list<string>> */
    public array $path = [];

    /** @var array<string, list<JsonObject>> */
    public array $headings = [];

    /** @var array<string, JsonObject> */
    public array $headingContext = [];
}
