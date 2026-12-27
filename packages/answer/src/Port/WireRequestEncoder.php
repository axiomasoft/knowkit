<?php

declare(strict_types=1);

namespace KnowKit\Answer\Port;

use KnowKit\Answer\Adapter\Psr18\ChatMessage;
use KnowKit\Answer\Domain\ResolvedModelBinding;

/**
 * Provider-agnostic wire request encoder for grounded model invocations.
 * Encoded bytes are hashed before admission and egress approval (ARCH-EGRESS).
 */
interface WireRequestEncoder
{
    /** @param list<ChatMessage> $messages */
    public function encode(ResolvedModelBinding $binding, array $messages): string;

    public function layout(): string;
}
