<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Support;

use KnowKit\Adapter\Postgres\Catalog\PdoCatalogTransaction;
use KnowKit\Domain\{LockMode, TenantId};

/** Runs short tenant-locked PostgreSQL transactions with explicit lock mode or joins an active guarded one. */
final readonly class TenantTxRunner
{
    public function __construct(private PdoCatalogTransaction $tx, private TenantId $tenant) {}

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function read(callable $operation): mixed
    {
        return $this->run(LockMode::Share, $operation);
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function write(callable $operation): mixed
    {
        return $this->run(LockMode::Update, $operation);
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(LockMode $mode, callable $operation): mixed
    {
        return $this->tx->run(function () use ($mode, $operation): mixed {
            $this->tx->lockTenant($this->tenant, $mode);
            return $operation();
        });
    }

    /**
     * Reuses an active caller transaction after verifying tenant guard ownership, or opens a fresh one.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function inTx(LockMode $mode, callable $operation): mixed
    {
        if ($this->tx->db->pdo->inTransaction()) {
            $this->tx->requireTenant($this->tenant, $mode === LockMode::Update);
            return $operation();
        }
        return $this->run($mode, $operation);
    }
}
