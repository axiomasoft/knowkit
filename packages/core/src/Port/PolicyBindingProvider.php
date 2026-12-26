<?php
declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\Scope;

/** Supplies the current authoritative policy binding object for a trusted Scope. */
interface PolicyBindingProvider
{
    public function bindingFor(Scope $scope): JsonObject;
}
