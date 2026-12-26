<?php
declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\{AddMembership, Collection, CreateCollection, CreateKB, KnowledgeBase, MutationContext, Scope, SourceMembership};

interface CatalogCommandRepository
{
    public function createKnowledgeBase(Scope $access, CreateKB $command, MutationContext $context): KnowledgeBase;
    public function createCollection(Scope $access, CreateCollection $command, MutationContext $context): Collection;
    public function addMembership(Scope $access, AddMembership $command, MutationContext $context): SourceMembership;
}
