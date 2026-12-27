<?php
declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\{KbId, TenantId};
use KnowKit\Domain\Contract\JsonObject;

/** Authoritative catalog policy-binding reader for verifying receipt epochs under transaction locks. */
interface PolicyBindingReader
{
    public function currentKbPolicyBinding(TenantId $tenantId, KbId $kbId): JsonObject;
}
