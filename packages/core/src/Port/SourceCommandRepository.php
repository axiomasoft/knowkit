<?php
declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\{MutationContext, RegisterSource, Scope, Source, SourceVersion};

/** Narrow persistence port for authorized, idempotent source registration and source version acceptance. */
interface SourceCommandRepository
{
    public function registerSourceMetadata(Scope $scope, RegisterSource $command, MutationContext $context): Source;

    public function acceptSourceVersion(Scope $scope, SourceVersion $version, MutationContext $context): SourceVersion;
}
