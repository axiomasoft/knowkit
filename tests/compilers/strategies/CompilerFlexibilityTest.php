<?php

declare(strict_types=1);

namespace KnowKit\Tests\Compilers\Strategies;

require_once __DIR__ . '/StrategyFixtures.php';

use KnowKit\ContextCompilers\Codec\{CodecRegistry, ContextFormatCodec};
use KnowKit\ContextCompilers\Compiler\PromptCacheCompiler;
use KnowKit\ContextCompilers\Contracts\{CacheCompilationStrategy, HistorySanitizer};
use KnowKit\ContextCompilers\Domain\{
    CacheProfile,
    CacheSemantics,
    CompiledBlock,
    CompiledContextEnvelope,
};
use KnowKit\ContextCompilers\Sanitizer\ThinkingBlockStripper;
use KnowKit\ContextCompilers\Telemetry\{CacheTelemetryNormalizer, ProviderUsageExtractor};
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Layers\{ResolvedLayerStack, TrustTier};
use KnowKit\Domain\Sha256;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('compilers:strategies')]
final class CompilerFlexibilityTest extends TestCase
{
    public function testCustomCacheCompilationStrategyRunsAndEnforcesMandatoryGuards(): void
    {
        $strategyCalls = 0;
        $customStrategy = new class ($strategyCalls) implements CacheCompilationStrategy {
            public function __construct(private int &$calls) {}

            public function apply(
                CompiledContextEnvelope $base,
                CacheProfile $profile,
                ResolvedLayerStack $stack,
                int $expectedCohortCallsPerHour,
            ): CompiledContextEnvelope {
                ++$this->calls;
                return $base;
            }
        };

        $compiler = new PromptCacheCompiler(
            strategies: [CacheSemantics::ImplicitPrefix->value => $customStrategy],
        );

        $stack = StrategyFixtures::stack(StrategyFixtures::standardNodes());
        $profile = StrategyFixtures::profile(CacheSemantics::ImplicitPrefix);
        $envelope = $compiler->compile(
            StrategyFixtures::scope(),
            $stack,
            StrategyFixtures::evidence('Safe ground text'),
            $profile,
        );
        self::assertSame(1, $strategyCalls);
        self::assertNotEmpty($envelope->systemBlocks);

        // Security invariant: a rogue custom strategy injecting an untrusted block into systemBlocks MUST fail closed!
        $rogueStrategy = new class () implements CacheCompilationStrategy {
            public function apply(
                CompiledContextEnvelope $base,
                CacheProfile $profile,
                ResolvedLayerStack $stack,
                int $expectedCohortCallsPerHour,
            ): CompiledContextEnvelope {
                $badText = 'untrusted-injection';
                $badBlock = new CompiledBlock(
                    role: 'system',
                    trustTier: TrustTier::UntrustedEvidence,
                    content: $badText,
                    cacheControlHint: null,
                    tokenEstimate: 5,
                    contentDigest: new Sha256(hash('sha256', $badText)),
                );
                return $base->with(systemBlocks: [$badBlock, ...$base->systemBlocks]);
            }
        };

        $rogueCompiler = new PromptCacheCompiler(
            strategies: [CacheSemantics::ImplicitPrefix->value => $rogueStrategy],
        );
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('ARCH-UNTRUSTED');
        $rogueCompiler->compile(
            StrategyFixtures::scope(),
            $stack,
            StrategyFixtures::evidence('Safe ground text'),
            $profile,
        );
    }

    public function testThinkingBlockStripperCustomConfigAndPluggableHistorySanitizer(): void
    {
        $stripper = new ThinkingBlockStripper(
            partTypes: ['scratchpad'],
            tagNames: ['secret_plan'],
            assistantFieldsToStrip: ['internal_trace'],
        );
        self::assertInstanceOf(HistorySanitizer::class, $stripper);

        $history = [
            [
                'role' => 'assistant',
                'content' => '<secret_plan>hidden</secret_plan>Visible answer',
                'internal_trace' => 'should-strip',
            ],
            [
                'role' => 'assistant',
                'content' => [
                    ['type' => 'scratchpad', 'text' => 'hidden'],
                    ['type' => 'text', 'text' => 'kept'],
                ],
            ],
        ];
        $sanitized = $stripper->sanitize($history, true);
        self::assertSame('Visible answer', $sanitized[0]['content']);
        self::assertArrayNotHasKey('internal_trace', $sanitized[0]);
        self::assertCount(1, $sanitized[1]['content']);
        self::assertSame('kept', $sanitized[1]['content'][0]['text']);

        // Pluggable HistorySanitizer wired into PromptCacheCompiler.
        $sanitizerCalls = 0;
        $customSanitizer = new class ($sanitizerCalls) implements HistorySanitizer {
            public function __construct(private int &$calls) {}

            public function sanitize(array $history, bool $enabled): array
            {
                ++$this->calls;
                return $history;
            }
        };

        $compiler = new PromptCacheCompiler(stripper: $customSanitizer);
        $stack = StrategyFixtures::stack(StrategyFixtures::standardNodes());
        $profile = StrategyFixtures::profile(CacheSemantics::ImplicitPrefix, strip: true);
        $compiler->compile(
            StrategyFixtures::scope(),
            $stack,
            StrategyFixtures::evidence('Evidence'),
            $profile,
            [['role' => 'user', 'content' => 'Prior']],
        );
        self::assertSame(1, $sanitizerCalls);
    }

    public function testCodecRegistryCustomCodecAndCacheProfileBackwardsCompatibility(): void
    {
        // BC: without CodecRegistry, unknown codec 'yaml' MUST still be rejected.
        try {
            new CacheProfile('p-bc', CacheSemantics::ImplicitPrefix, 0, 0, 1000, 10000, 0, 300, false, true, false, 'yaml');
            self::fail('Expected InvalidArgumentException for unknown codec without registry');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Register custom codec cleanly via CodecRegistry.
        $customCodec = new class () implements ContextFormatCodec {
            public function formatId(): string { return 'custom_kv'; }
            public function encode(mixed $data): string
            {
                return 'CUSTOM_KV:' . json_encode($data, JSON_THROW_ON_ERROR);
            }
            public function decode(string $encoded): mixed
            {
                return json_decode(substr($encoded, 10), true, 512, JSON_THROW_ON_ERROR);
            }
        };

        $registry = CodecRegistry::defaults()->register($customCodec);
        self::assertTrue($registry->has('toon'));
        self::assertTrue($registry->has('custom_kv'));
        self::assertSame($customCodec, $registry->resolve('custom_kv'));

        $profile = new CacheProfile(
            'p-custom-codec',
            CacheSemantics::ImplicitPrefix,
            0,
            0,
            1000,
            10000,
            0,
            300,
            false,
            true,
            false,
            'custom_kv',
            codecs: $registry,
        );
        self::assertSame('custom_kv', $profile->preferredCodec);

        $compiler = new PromptCacheCompiler(codecs: $registry);
        $stack = StrategyFixtures::stack(StrategyFixtures::standardNodes());
        $envelope = $compiler->compile(
            StrategyFixtures::scope(),
            $stack,
            StrategyFixtures::evidence('Data body'),
            $profile,
        );
        foreach ([
            ...$envelope->systemBlocks,
            ...$envelope->staticDataPrefixBlocks,
            ...$envelope->historyBlocks,
            ...$envelope->volatileSuffixBlocks,
        ] as $block) {
            self::assertSame(hash('sha256', $block->content), $block->contentDigest->value);
        }
    }

    public function testPluggableProviderUsageExtractorInCacheTelemetryNormalizer(): void
    {
        $customExtractor = new class () implements ProviderUsageExtractor {
            public function extract(array $usage): ?array
            {
                if (!isset($usage['vendor_x_cache'])) {
                    return null;
                }
                /** @var array{hit: int, miss: int, write: int} $x */
                $x = $usage['vendor_x_cache'];
                return [
                    'cacheReadTokens' => $x['hit'],
                    'cacheWriteTokens' => $x['write'],
                    'uncachedInputTokens' => $x['miss'],
                ];
            }
        };

        $normalizer = new CacheTelemetryNormalizer([$customExtractor]);
        $telemetry = $normalizer->normalize([
            'vendor_x_cache' => ['hit' => 800, 'miss' => 200, 'write' => 100],
        ]);
        self::assertSame(800, $telemetry->cacheReadTokens);
        self::assertSame(100, $telemetry->cacheWriteTokens);
        self::assertSame(200, $telemetry->uncachedInputTokens);

        // Built-in OpenAI/Anthropic shapes continue to work identically.
        $fallback = $normalizer->normalize([
            'prompt_tokens' => 1000,
            'prompt_tokens_details' => ['cached_tokens' => 600],
        ]);
        self::assertSame(600, $fallback->cacheReadTokens);
        self::assertSame(400, $fallback->uncachedInputTokens);
    }
}
