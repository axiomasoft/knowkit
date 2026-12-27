<?php
declare(strict_types=1);

namespace KnowKit\Adapter\LocalBlob;

use KnowKit\Domain\{BlobRef, BlobWriteReservation, Cursor, ResourceId, ResourcePage, ResourceRef, Sha256, SourceId, Uint64, Ulid, UtcInstant};

/** Typed durable ledger port for LocalBlobStore. Implementations execute tenant-bound SQL outside blob I/O. */
interface BlobLedgerPort
{
    /** @return array{resource: array<string, mixed>, writer: array<string, mixed>} */
    public function inspectWriter(BlobWriteReservation $reservation): array;

    public function finalizeIdentity(BlobWriteReservation $reservation, Sha256 $digest, Uint64 $byteLength): void;

    public function closeWriter(BlobWriteReservation $reservation): ?BlobRef;

    public function markUncertain(BlobWriteReservation $reservation): void;

    public function requireAccepted(BlobRef $ref): ResourceRef;

    public function listUnreferenced(UtcInstant $before, Cursor $cursor): ResourcePage;

    public function quarantine(SourceId $source, string $key, ResourceId $id, ?Ulid $staging): void;

    public function recoveryRef(BlobWriteReservation $reservation): BlobRef;

    public function reconcileWriter(BlobWriteReservation $reservation, \Closure $proveRunnerStopped, \Closure $verifyObject): ?BlobRef;
}
