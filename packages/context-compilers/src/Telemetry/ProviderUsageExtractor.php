<?php
declare(strict_types=1);

namespace KnowKit\ContextCompilers\Telemetry;

/**
 * Pluggable extractor mapping a provider-specific usage payload into bounded integer token counts.
 * Return null when this extractor does not recognize the provider usage shape.
 */
interface ProviderUsageExtractor
{
    /**
     * @param array<string, mixed> $usage
     * @return array{cacheReadTokens: ?int, cacheWriteTokens: ?int, uncachedInputTokens: ?int}|null
     */
    public function extract(array $usage): ?array;
}
