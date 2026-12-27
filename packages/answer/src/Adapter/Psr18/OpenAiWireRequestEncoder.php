<?php

declare(strict_types=1);

namespace KnowKit\Answer\Adapter\Psr18;

use KnowKit\Answer\Application\GroundingPromptComposer;
use KnowKit\Answer\Domain\ResolvedModelBinding;
use KnowKit\Answer\Port\WireRequestEncoder;

/** OpenAI chat-completions wire encoder delegating to OpenAiRequest::bytes(). */
final readonly class OpenAiWireRequestEncoder implements WireRequestEncoder
{
    public const DEFAULT_MAX_REQUEST_BYTES = 32768;
    public const HARD_MAX_REQUEST_BYTES = 1048576;

    public function __construct(
        private int $maxRequestBytes = self::DEFAULT_MAX_REQUEST_BYTES,
    ) {
        if ($maxRequestBytes < 1 || $maxRequestBytes > self::HARD_MAX_REQUEST_BYTES) {
            throw new \InvalidArgumentException(
                'maxRequestBytes must be between 1 and ' . self::HARD_MAX_REQUEST_BYTES,
            );
        }
    }

    /** @param list<ChatMessage> $messages */
    public function encode(ResolvedModelBinding $binding, array $messages): string
    {
        return OpenAiRequest::bytes($binding, $messages, $this->maxRequestBytes);
    }

    public function layout(): string
    {
        return GroundingPromptComposer::LAYOUT;
    }
}
