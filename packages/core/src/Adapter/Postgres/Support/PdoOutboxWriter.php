<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Support;

use KnowKit\Adapter\Postgres\Catalog\{Connection, PdoCatalogTransaction};
use KnowKit\Adapter\Postgres\PdoOutbox;
use KnowKit\Domain\DomainEvent;

/** Shared convenience writer delegating to PdoOutbox inside the caller's guarded transaction. */
final readonly class PdoOutboxWriter
{
    private PdoOutbox $outbox;

    public function __construct(Connection $db, PdoCatalogTransaction $tx)
    {
        $this->outbox = new PdoOutbox($db, $tx);
    }

    public function append(DomainEvent $event): void
    {
        $this->outbox->append($event);
    }
}
