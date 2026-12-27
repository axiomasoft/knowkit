<?php
declare(strict_types=1);

namespace KnowKit\ContextCompilers\Compiler\Strategy;

use KnowKit\ContextCompilers\Contracts\CacheCompilationStrategy;
use KnowKit\ContextCompilers\Domain\CacheProfile;
use KnowKit\ContextCompilers\Domain\CompiledContextEnvelope;
use KnowKit\Domain\Layers\ResolvedLayerStack;

/** Bit-stable prefix; the provider caches automatically. expectedPrefixHash is verified each turn. */
final readonly class ImplicitPrefixStrategy implements CacheCompilationStrategy
{
    public function apply(
        CompiledContextEnvelope $base,
        CacheProfile $profile,
        ResolvedLayerStack $stack,
        int $expectedCohortCallsPerHour,
    ): CompiledContextEnvelope {
        $prefix = $base->prefixTokens();
        $cached = $prefix >= $profile->minCacheableTokens ? $prefix : 0;

        return $base->with(
            clearExternalCacheKey: true,
            estimatedCachedTokens: $cached,
            estimatedUncachedTokens: $base->totalTokens() - $cached,
        );
    }
}
