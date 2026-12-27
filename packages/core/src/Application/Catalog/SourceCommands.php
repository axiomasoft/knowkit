<?php
declare(strict_types=1);

namespace KnowKit\Application\Catalog;

use KnowKit\Domain\{LockMode, MutationContext, Operation, RegisterSource, ResourceRef, Scope, Source, SourceVersion};
use KnowKit\Port\{CatalogTransaction, SourceCommandRepository};

final readonly class SourceCommands
{
    /**
     * @param SourceCommandRepository|\Closure(Scope, RegisterSource, MutationContext): Source $registerMetadata
     * @param SourceCommandRepository|\Closure(Scope, SourceVersion, MutationContext): SourceVersion $acceptMetadata
     */
    public function __construct(
        private SourceCommandRepository|\Closure $registerMetadata,
        private SourceCommandRepository|\Closure $acceptMetadata,
        private CatalogTransaction $transaction,
        private MutationAuthorizer $authority,
    ) {
    }

    public static function fromRepository(
        SourceCommandRepository $repository,
        CatalogTransaction $transaction,
        MutationAuthorizer $authority,
    ): self {
        return new self($repository, $repository, $transaction, $authority);
    }

    public function register(Scope $scope, RegisterSource $command, MutationContext $context): Source
    {
        $this->authority->prepare(
            $scope,
            new ResourceRef($scope->tenantId, 'source', $command->sourceId),
            Operation::SourceRegister,
        );
        return $this->transaction->run(function () use ($scope, $command, $context): Source {
            $this->transaction->lockTenant($scope->tenantId, LockMode::Update);
            return $this->registerMetadata instanceof SourceCommandRepository
                ? $this->registerMetadata->registerSourceMetadata($scope, $command, $context)
                : ($this->registerMetadata)($scope, $command, $context);
        });
    }

    public function acceptVersion(Scope $scope, SourceVersion $version, MutationContext $context): SourceVersion
    {
        $scope->assertTenant($version->ref->tenantId);
        $this->authority->prepare(
            $scope,
            new ResourceRef($scope->tenantId, 'source', $version->ref->sourceId),
            Operation::SourceVersionAdd,
        );
        return $this->transaction->run(function () use ($scope, $version, $context): SourceVersion {
            $this->transaction->lockTenant($scope->tenantId, LockMode::Update);
            $this->transaction->lockSources([$version->ref->sourceId], LockMode::Update);
            return $this->acceptMetadata instanceof SourceCommandRepository
                ? $this->acceptMetadata->acceptSourceVersion($scope, $version, $context)
                : ($this->acceptMetadata)($scope, $version, $context);
        });
    }
}
