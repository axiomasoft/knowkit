<?php
declare(strict_types=1);

namespace KnowKit\ContextCompilers\Compiler\Strategy;

use KnowKit\ContextCompilers\Contracts\CacheCompilationStrategy;
use KnowKit\ContextCompilers\Domain\CacheProfile;
use KnowKit\ContextCompilers\Domain\CompiledContextEnvelope;
use KnowKit\Domain\Layers\ResolvedLayerStack;

final readonly class ExplicitServerObjectStrategy implements CacheCompilationStrategy
{
    public function __construct(private ImplicitPrefixStrategy $fallback = new ImplicitPrefixStrategy())
    {
    }

    /** breakEvenCalls = ceil((write - 10000 + storage) / max(1, 10000 - read)) + 1, integer-only. */
    public static function breakEvenCalls(CacheProfile $profile): int
    {
        $numerator = max(0, $profile->writeCostBps - 10000 + $profile->hourlyStorageBps);
        $denominator = max(1, 10000 - $profile->readCostBps);

        return intdiv($numerator + $denominator - 1, $denominator) + 1;
    }

    public function apply(
        CompiledContextEnvelope $base,
        CacheProfile $profile,
        ResolvedLayerStack $stack,
        int $expectedCohortCallsPerHour,
    ): CompiledContextEnvelope {
        $prefix = $base->prefixTokens();
        if (
            $expectedCohortCallsPerHour < self::breakEvenCalls($profile)
            || $prefix < $profile->minCacheableTokens
        ) {
            return $this->fallback->apply($base, $profile, $stack, $expectedCohortCallsPerHour);
        }

        return $base->with(
            externalCacheKey: 'kk-cache:' . $stack->sessionPrefixDigest->value,
            estimatedCachedTokens: $prefix,
            estimatedUncachedTokens: $base->totalTokens() - $prefix,
        );
    }
}
