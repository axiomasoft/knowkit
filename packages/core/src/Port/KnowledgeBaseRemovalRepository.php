<?php
declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\{MutationContext, Scope};

/** Narrow persistence port for authorized, idempotent knowledge-base removal. */
interface KnowledgeBaseRemovalRepository
{
    /** @return list<string> */
    public function removeKnowledgeBase(Scope $scope, MutationContext $context): array;
}
