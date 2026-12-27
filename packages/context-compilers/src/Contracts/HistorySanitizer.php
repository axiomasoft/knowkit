<?php
declare(strict_types=1);

namespace KnowKit\ContextCompilers\Contracts;

/**
 * Pluggable conversation history sanitizer executed before building CompiledContextEnvelope history blocks.
 */
interface HistorySanitizer
{
    /**
     * @param list<array<string, mixed>> $history
     * @return list<array<string, mixed>>
     */
    public function sanitize(array $history, bool $enabled): array;
}
