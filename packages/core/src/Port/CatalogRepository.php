<?php
declare(strict_types=1);

namespace KnowKit\Port;

/**
 * Every read/write checks tenant identity, including returned records, joins and FKs.
 * Mutations run inside the caller transaction under the approved ordered locks and fresh access/lifecycle checks.
 * Check MutationContext expectedRevision/expectedEpoch against authoritative rows before writing.
 * Idempotency is unique (tenant,key): same command digest returns the original accepted metadata;
 * a different digest conflicts, rollback records no success. Replay never grants disclosure authority.
 * Low-level inserts retain their signatures; they reject mutation of an existing exact identity.
 */
interface CatalogRepository extends CatalogCommandRepository, CatalogQueryRepository, CatalogSeedRepository
{
}
