<?php

declare(strict_types=1);

namespace KnowKit\Http\Server;

use KnowKit\Application\Access\AccessContext;
use KnowKit\Domain\Ulid;

/**
 * Optional post-authentication HTTP observer hook.
 * Never exposes raw request or response body bytes; observer errors are isolated.
 */
interface HttpObserver
{
    public function beforeExecute(AccessContext $context, Route $route, Ulid $requestId): void;

    public function afterResponse(
        AccessContext $context,
        Route $route,
        Ulid $requestId,
        int $status,
        int $durationMs,
    ): void;
}
