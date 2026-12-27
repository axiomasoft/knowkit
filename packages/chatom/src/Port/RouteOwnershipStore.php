<?php

declare(strict_types=1);

namespace KnowKit\Chatom\Port;

use KnowKit\Chatom\Domain\ConversationRef;
use KnowKit\Chatom\Domain\RouteRegistration;

/** Lookup store for conversation route ownership (supports DB/Redis-backed scaling beyond in-memory arrays). */
interface RouteOwnershipStore
{
    public function ownerFor(ConversationRef $conversation): ?RouteRegistration;
}
