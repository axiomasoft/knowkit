<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres;

use KnowKit\Adapter\Postgres\Catalog\{Connection, PdoCatalogTransaction};
use KnowKit\Domain\{DomainEvent, DomainFailure, Outcome, TenantId};
use KnowKit\Domain\Contract\{Jcs, JsonObject, StrictJson};
use KnowKit\Port\Outbox;

/** Append only, caller transaction. Delivery owns separate short transactions. */
final readonly class PdoOutbox implements Outbox
{
    public function __construct(private Connection $db, private PdoCatalogTransaction $transaction)
    {
        if ($db !== $transaction->db) {
            throw new \InvalidArgumentException('Shared caller connection required');
        }
    }

    public function append(DomainEvent|JsonObject $event): void
    {
        $w = $event instanceof DomainEvent ? $event->toWire() : $event;
        $canonical = $event instanceof DomainEvent ? $event->canonical() : Jcs::canonicalize($event);
        $tenantId = (string) $w->get('tenantId');
        $eventId = (string) $w->get('eventId');
        $this->transaction->requireTenant(new TenantId($tenantId), true);
        $result = $this->db->execute(
            'INSERT INTO ' . $this->db->table('outbox') .
            '(tenant_id,id,event_json,payload_digest,aggregate_version) VALUES (?,?,?::jsonb,?,?) ON CONFLICT (tenant_id,id) DO NOTHING',
            [
                $tenantId,
                $eventId,
                $canonical,
                (string) $w->get('payloadDigest'),
                (string) $w->get('aggregateVersion'),
            ],
        );
        if ($result->rowCount() === 1) {
            return;
        }
        $stored = $this->db->row(
            'SELECT event_json FROM ' . $this->db->table('outbox') . ' WHERE tenant_id=? AND id=?',
            [$tenantId, $eventId],
        );
        if ($stored === null || Jcs::canonicalize(StrictJson::decode((string) $stored['event_json'])) !== $canonical) {
            throw new DomainFailure(Outcome::Incompatible, 'immutable_conflict');
        }
    }
}
