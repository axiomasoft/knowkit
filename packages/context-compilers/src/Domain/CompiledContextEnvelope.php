<?php
declare(strict_types=1);

namespace KnowKit\ContextCompilers\Domain;

use KnowKit\Domain\Contract\Jcs;
use KnowKit\Domain\Sha256;

final readonly class CompiledContextEnvelope
{
    /**
     * @param list<array<string, mixed>> $canonicalTools
     * @param list<CompiledBlock> $systemBlocks ONLY TrustTier::TrustedDirective
     * @param list<CompiledBlock> $staticDataPrefixBlocks CuratedReference / pinned R0-R1 (role='user', NEVER 'system')
     * @param list<CompiledBlock> $historyBlocks
     * @param list<CompiledBlock> $volatileSuffixBlocks UntrustedEvidence & DynamicOverlay ONLY here
     * @param array<string, string> $routingHints e.g. ['cache_salt' => 'tenant:...']
     */
    public function __construct(
        public Sha256 $targetProfileDigest,
        public ?string $externalCacheKey,
        public Sha256 $expectedPrefixHash,
        public array $canonicalTools,
        public array $systemBlocks,
        public array $staticDataPrefixBlocks,
        public array $historyBlocks,
        public array $volatileSuffixBlocks,
        public array $routingHints,
        public CitationAliasMap $citationAliasMap,
        public int $estimatedCachedTokens,
        public int $estimatedUncachedTokens,
        public bool $compactionRecommended,
        private ?string $canonicalToolsJson = null,
    ) {
    }

    public function canonicalToolsJson(): string
    {
        return $this->canonicalToolsJson ?? Jcs::canonicalize($this->canonicalTools);
    }

    public function prefixTokens(): int
    {
        $sum = $this->canonicalTools === []
            ? 0
            : intdiv(strlen($this->canonicalToolsJson()) + 3, 4);
        foreach ($this->systemBlocks as $b) {
            $sum += $b->tokenEstimate;
        }
        foreach ($this->staticDataPrefixBlocks as $b) {
            $sum += $b->tokenEstimate;
        }

        return $sum;
    }

    public function totalTokens(): int
    {
        $sum = $this->prefixTokens();
        foreach ($this->historyBlocks as $b) {
            $sum += $b->tokenEstimate;
        }
        foreach ($this->volatileSuffixBlocks as $b) {
            $sum += $b->tokenEstimate;
        }

        return $sum;
    }

    /**
     * @param array<string, string>|null $routingHints
     * @param list<CompiledBlock>|null $systemBlocks
     * @param list<CompiledBlock>|null $staticDataPrefixBlocks
     * @param list<CompiledBlock>|null $historyBlocks
     */
    public function with(
        ?string $externalCacheKey = null,
        bool $clearExternalCacheKey = false,
        ?array $routingHints = null,
        ?array $systemBlocks = null,
        ?array $staticDataPrefixBlocks = null,
        ?array $historyBlocks = null,
        ?int $estimatedCachedTokens = null,
        ?int $estimatedUncachedTokens = null,
        ?bool $compactionRecommended = null,
    ): self {
        $resolvedCacheKey = $clearExternalCacheKey
            ? null
            : ($externalCacheKey ?? $this->externalCacheKey);

        return new self(
            $this->targetProfileDigest,
            $resolvedCacheKey,
            $this->expectedPrefixHash,
            $this->canonicalTools,
            $systemBlocks ?? $this->systemBlocks,
            $staticDataPrefixBlocks ?? $this->staticDataPrefixBlocks,
            $historyBlocks ?? $this->historyBlocks,
            $this->volatileSuffixBlocks,
            $routingHints ?? $this->routingHints,
            $this->citationAliasMap,
            $estimatedCachedTokens ?? $this->estimatedCachedTokens,
            $estimatedUncachedTokens ?? $this->estimatedUncachedTokens,
            $compactionRecommended ?? $this->compactionRecommended,
            $this->canonicalToolsJson,
        );
    }
}
