<?php

declare(strict_types=1);

namespace KnowKit\Laravel\Http;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use KnowKit\Application\Access\HostIdentity;
use KnowKit\Domain\InstanceId;

/** Extended identity resolver receiving the full request and optional routed KnowKit instance. */
interface ContextualHttpIdentity extends HttpIdentity
{
    public function forRequest(Authenticatable $user, Request $request, ?InstanceId $instanceId): HostIdentity;
}
