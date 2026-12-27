<?php
declare(strict_types=1);

namespace KnowKit\ContextCompilers\Compiler;

use KnowKit\ContextCompilers\Codec\CodecRegistry;
use KnowKit\ContextCompilers\Codec\ContextFormatCodec;
use KnowKit\ContextCompilers\Compiler\Strategy\CompactNoCacheStrategy;
use KnowKit\ContextCompilers\Compiler\Strategy\ExplicitBreakpointsStrategy;
use KnowKit\ContextCompilers\Compiler\Strategy\ExplicitServerObjectStrategy;
use KnowKit\ContextCompilers\Compiler\Strategy\ImplicitPrefixStrategy;
use KnowKit\ContextCompilers\Compiler\Strategy\LocalRadixPrefixStrategy;
use KnowKit\ContextCompilers\Contracts\CacheCompilationStrategy;
use KnowKit\ContextCompilers\Contracts\HistorySanitizer;
use KnowKit\ContextCompilers\Contracts\PromptCacheCompilerInterface;
use KnowKit\ContextCompilers\Domain\CacheProfile;
use KnowKit\ContextCompilers\Domain\CacheSemantics;
use KnowKit\ContextCompilers\Domain\CitationAliasMap;
use KnowKit\ContextCompilers\Domain\CompiledBlock;
use KnowKit\ContextCompilers\Domain\CompiledContextEnvelope;
use KnowKit\ContextCompilers\Sanitizer\ThinkingBlockStripper;
use KnowKit\Domain\Contract\Jcs;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\EvidenceSet;
use KnowKit\Domain\Layers\DeliveryMode;
use KnowKit\Domain\Layers\LayerNode;
use KnowKit\Domain\Layers\ResolvedLayerStack;
use KnowKit\Domain\Layers\TrustTier;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\Scope;
use KnowKit\Domain\Sha256;
use KnowKit\Domain\TenantId;

final readonly class PromptCacheCompiler implements PromptCacheCompilerInterface
{
    private const DYNAMIC_PATTERN = '/[0-7][0-9A-HJKMNP-TV-Z]{25}|[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}|\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/';

    private HistorySanitizer $sanitizer;

    /** @var array<string, CacheCompilationStrategy> */
    private array $strategies;

    /**
     * @param array<string, CacheCompilationStrategy> $strategies Optional strategy overrides keyed by CacheSemantics->value.
     */
    public function __construct(
        ?HistorySanitizer $stripper = null,
        private CompactNoCacheStrategy $compact = new CompactNoCacheStrategy(),
        array $strategies = [],
        private ?CodecRegistry $codecs = null,
    ) {
        $this->sanitizer = $stripper ?? new ThinkingBlockStripper();
        $resolved = [
            CacheSemantics::ExplicitServerObject->value => new ExplicitServerObjectStrategy(),
            CacheSemantics::ExplicitBreakpoints->value => new ExplicitBreakpointsStrategy(),
            CacheSemantics::ImplicitPrefix->value => new ImplicitPrefixStrategy(),
            CacheSemantics::LocalRadixPrefix->value => new LocalRadixPrefixStrategy(),
            CacheSemantics::CompactNoCache->value => $this->compact,
        ];
        foreach ($strategies as $key => $strategy) {
            if (!array_key_exists($key, $resolved)) {
                throw new \InvalidArgumentException('Unknown CacheSemantics strategy key: ' . $key);
            }
            $resolved[$key] = $strategy;
        }
        $this->strategies = $resolved;
    }

    public function compile(
        Scope $scope,
        ResolvedLayerStack $stack,
        EvidenceSet $evidence,
        CacheProfile $profile,
        array $history = [],
        array $tools = [],
        int $expectedCohortCallsPerHour = 1,
        ?string $previousPrefixHash = null,
    ): CompiledContextEnvelope {
        $scope->assertTenant($stack->tenantId);
        $evidenceWire = $evidence->toWire();
        self::assertWireTenant($scope, $evidenceWire->get('tenantId'));
        $snapshotRef = $evidenceWire->get('snapshotRef');
        if ($snapshotRef instanceof JsonObject && $snapshotRef->has('tenantId')) {
            self::assertWireTenant($scope, $snapshotRef->get('tenantId'));
        }
        if ($expectedCohortCallsPerHour < 0) {
            throw new \InvalidArgumentException('expectedCohortCallsPerHour must be >= 0');
        }

        $codec = $this->codecs?->resolve($profile->preferredCodec);

        $system = [];
        $static = [];
        $volatile = [];
        foreach ($stack->nodes as $node) {
            $this->route($node, $system, $static, $volatile, $codec);
        }
        $aliasMap = CitationAliasMap::fromEvidenceSet($evidence);
        $evidenceLines = [];
        $fragments = $evidenceWire->get('fragments');
        if (is_array($fragments)) {
            foreach ($fragments as $fragment) {
                if (!$fragment instanceof JsonObject) {
                    continue;
                }
                $citationWire = $fragment->get('citation');
                if (!$citationWire instanceof JsonObject) {
                    continue;
                }
                self::assertWireTenant($scope, $citationWire->get('tenantId'));
                $alias = $aliasMap->aliasFor(new \KnowKit\Domain\Ulid((string) $citationWire->get('citationId')));
                if ($alias === null) {
                    throw new \InvalidArgumentException('Missing citation alias for evidence fragment');
                }
                $evidenceLines[] = '[' . $alias . '] ' . (string) $fragment->get('text');
            }
        }
        if ($evidenceLines !== []) {
            $volatile[] = self::block('user', TrustTier::UntrustedEvidence, implode("\n\n", $evidenceLines));
        }

        [$canonicalTools, $canonicalToolsJson] = self::canonicalToolsWithJson($tools);
        $historyBlocks = [];
        foreach ($this->sanitizer->sanitize($history, $profile->stripPriorThinkingBlocks) as $message) {
            $role = $message['role'] ?? 'user';
            $content = $message['content'] ?? '';
            $text = is_string($content) ? $content : Jcs::canonicalize($content);
            $historyBlocks[] = self::block(
                $role === 'assistant' ? 'assistant' : 'user',
                TrustTier::UntrustedEvidence,
                $text,
            );
        }

        // RFC 8785 key order for ASCII keys: "static" < "system" < "tools".
        $prefixPayload = '{"static":'
            . Jcs::canonicalize(array_map(static fn(CompiledBlock $b): string => $b->contentDigest->value, $static))
            . ',"system":'
            . Jcs::canonicalize(array_map(static fn(CompiledBlock $b): string => $b->contentDigest->value, $system))
            . ',"tools":'
            . $canonicalToolsJson
            . '}';
        $prefixHash = new Sha256(hash('sha256', $prefixPayload));

        $base = new CompiledContextEnvelope(
            new Sha256(hash('sha256', Jcs::canonicalize([
                'profileId' => $profile->profileId,
                'semantics' => $profile->semantics->value,
                'minCacheableTokens' => $profile->minCacheableTokens,
                'maxBreakpoints' => $profile->maxBreakpoints,
                'readCostBps' => $profile->readCostBps,
                'writeCostBps' => $profile->writeCostBps,
                'hourlyStorageBps' => $profile->hourlyStorageBps,
                'ttlSeconds' => $profile->ttlSeconds,
                'preferredCodec' => $profile->preferredCodec,
            ]))),
            null,
            $prefixHash,
            $canonicalTools,
            $system,
            $static,
            $historyBlocks,
            $volatile,
            [],
            $aliasMap,
            0,
            0,
            false,
            $canonicalToolsJson,
        );
        self::assertDynamicFreePrefix($base);

        $strategy = $this->strategyFor($profile->semantics);
        $envelope = $strategy->apply($base, $profile, $stack, $expectedCohortCallsPerHour);

        if ($previousPrefixHash !== null) {
            $hints = $envelope->routingHints;
            $hints['prefix_drift_detected'] = hash_equals($previousPrefixHash, $prefixHash->value) ? 'false' : 'true';
            $envelope = $envelope->with(routingHints: $hints);
        }

        self::assertDynamicFreePrefix($envelope);
        self::assertTrustBoundary($envelope);

        return $envelope;
    }

    private function strategyFor(CacheSemantics $semantics): CacheCompilationStrategy
    {
        return $this->strategies[$semantics->value];
    }

    /** ARCH-UNTRUSTED invariant, enforced on every strategy output. */
    public static function assertTrustBoundary(CompiledContextEnvelope $e): void
    {
        foreach ($e->systemBlocks as $b) {
            if ($b->trustTier !== TrustTier::TrustedDirective || $b->role !== 'system') {
                throw new \LogicException('ARCH-UNTRUSTED: systemBlocks accept only TrustedDirective');
            }
        }
        foreach ($e->staticDataPrefixBlocks as $b) {
            if ($b->trustTier !== TrustTier::CuratedReference || $b->role === 'system') {
                throw new \LogicException('ARCH-UNTRUSTED: static prefix accepts only CuratedReference as non-system');
            }
        }
        foreach ([...$e->historyBlocks, ...$e->volatileSuffixBlocks] as $b) {
            if ($b->role === 'system' || $b->trustTier === TrustTier::TrustedDirective) {
                throw new \LogicException('ARCH-UNTRUSTED: trusted/system content outside the prefix');
            }
        }
        foreach ($e->volatileSuffixBlocks as $b) {
            if ($b->trustTier !== TrustTier::UntrustedEvidence && $b->trustTier !== TrustTier::DynamicOverlay) {
                throw new \LogicException('ARCH-UNTRUSTED: volatile suffix accepts only untrusted/dynamic tiers');
            }
        }
    }

    public static function assertDynamicFreePrefix(CompiledContextEnvelope $e): void
    {
        foreach ($e->systemBlocks as $b) {
            if (preg_match(self::DYNAMIC_PATTERN, $b->content) === 1) {
                throw new \LogicException('Dynamic value (date/UUID/ULID) above VolatileSuffix breaks prefix stability');
            }
        }
        foreach ($e->staticDataPrefixBlocks as $b) {
            if (preg_match(self::DYNAMIC_PATTERN, $b->content) === 1) {
                throw new \LogicException('Dynamic value (date/UUID/ULID) above VolatileSuffix breaks prefix stability');
            }
        }
        if (preg_match(self::DYNAMIC_PATTERN, $e->canonicalToolsJson()) === 1) {
            throw new \LogicException('Dynamic value (date/UUID/ULID) in tools breaks prefix stability');
        }
    }

    public static function prefixTokens(CompiledContextEnvelope $e): int
    {
        return $e->prefixTokens();
    }

    public static function totalTokens(CompiledContextEnvelope $e): int
    {
        return $e->totalTokens();
    }

    /**
     * @param array{
     *   externalCacheKey?: ?string,
     *   routingHints?: array<string, string>,
     *   systemBlocks?: list<CompiledBlock>,
     *   staticDataPrefixBlocks?: list<CompiledBlock>,
     *   historyBlocks?: list<CompiledBlock>,
     *   estimatedCachedTokens?: int,
     *   estimatedUncachedTokens?: int,
     *   compactionRecommended?: bool
     * } $o
     */
    public static function replace(CompiledContextEnvelope $e, array $o): CompiledContextEnvelope
    {
        $hasCacheKey = array_key_exists('externalCacheKey', $o);

        return $e->with(
            externalCacheKey: $hasCacheKey ? $o['externalCacheKey'] : null,
            clearExternalCacheKey: $hasCacheKey && $o['externalCacheKey'] === null,
            routingHints: $o['routingHints'] ?? null,
            systemBlocks: $o['systemBlocks'] ?? null,
            staticDataPrefixBlocks: $o['staticDataPrefixBlocks'] ?? null,
            historyBlocks: $o['historyBlocks'] ?? null,
            estimatedCachedTokens: $o['estimatedCachedTokens'] ?? null,
            estimatedUncachedTokens: $o['estimatedUncachedTokens'] ?? null,
            compactionRecommended: $o['compactionRecommended'] ?? null,
        );
    }

    /**
     * @param list<CompiledBlock> $system
     * @param list<CompiledBlock> $static
     * @param list<CompiledBlock> $volatile
     */
    private function route(
        LayerNode $node,
        array &$system,
        array &$static,
        array &$volatile,
        ?ContextFormatCodec $codec = null,
    ): void {
        $content = $codec !== null ? $codec->encode($node->ruleValues) : Jcs::canonicalize($node->ruleValues);
        $pinned = $node->deliveryMode === DeliveryMode::PinnedPrefix || $node->deliveryMode === DeliveryMode::SessionPinned;
        switch ($node->trustTier) {
            case TrustTier::TrustedDirective:
                if (!$pinned) {
                    throw new \LogicException('ARCH-UNTRUSTED: TrustedDirective must be pinned');
                }
                $system[] = self::block('system', TrustTier::TrustedDirective, $content);
                break;
            case TrustTier::CuratedReference:
                if ($pinned) {
                    $static[] = self::block('user', TrustTier::CuratedReference, $content);
                }
                break;
            case TrustTier::UntrustedEvidence:
            case TrustTier::DynamicOverlay:
                if ($node->deliveryMode === DeliveryMode::VolatileSuffix) {
                    $volatile[] = self::block('user', $node->trustTier, $content);
                }
                break;
        }
    }

    private static function block(string $role, TrustTier $tier, string $content): CompiledBlock
    {
        return new CompiledBlock(
            $role,
            $tier,
            $content,
            null,
            intdiv(strlen($content) + 3, 4),
            new Sha256(hash('sha256', $content)),
        );
    }

    /**
     * @param list<array<string, mixed>> $tools
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    private static function canonicalToolsWithJson(array $tools): array
    {
        if ($tools === []) {
            return [[], '[]'];
        }
        $keyed = [];
        foreach ($tools as $tool) {
            $keyed[Jcs::canonicalize($tool)] = $tool;
        }
        ksort($keyed, SORT_STRING);

        return [array_values($keyed), '[' . implode(',', array_keys($keyed)) . ']'];
    }

    private static function assertWireTenant(Scope $scope, mixed $tenantId): void
    {
        if (!is_string($tenantId)) {
            throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
        }
        try {
            $scope->assertTenant(new TenantId($tenantId));
        } catch (\InvalidArgumentException) {
            throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
        }
    }
}
