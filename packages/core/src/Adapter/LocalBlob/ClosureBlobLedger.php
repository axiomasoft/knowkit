<?php
declare(strict_types=1);

namespace KnowKit\Adapter\LocalBlob;

use KnowKit\Domain\{BlobRef, BlobWriteReservation, Cursor, ResourceId, ResourcePage, ResourceRef, Sha256, SourceId, Uint64, Ulid, UtcInstant};

/** Adapts legacy closure-map ledger callbacks to the typed BlobLedgerPort contract. */
final readonly class ClosureBlobLedger implements BlobLedgerPort
{
    private const REQUIRED = [
        'inspectWriter',
        'finalizeIdentity',
        'closeWriter',
        'markUncertain',
        'requireAccepted',
        'listUnreferenced',
        'quarantine',
        'recoveryRef',
        'reconcileWriter',
    ];

    /** @param array<string, \Closure> $callbacks */
    public function __construct(private array $callbacks)
    {
        foreach (self::REQUIRED as $name) {
            if (!($callbacks[$name] ?? null) instanceof \Closure) {
                throw new \InvalidArgumentException('Durable ledger callbacks required');
            }
        }
    }

    public function inspectWriter(BlobWriteReservation $reservation): array
    {
        return ($this->callbacks['inspectWriter'])($reservation);
    }

    public function finalizeIdentity(BlobWriteReservation $reservation, Sha256 $digest, Uint64 $byteLength): void
    {
        ($this->callbacks['finalizeIdentity'])($reservation, $digest, $byteLength);
    }

    public function closeWriter(BlobWriteReservation $reservation): ?BlobRef
    {
        return ($this->callbacks['closeWriter'])($reservation);
    }

    public function markUncertain(BlobWriteReservation $reservation): void
    {
        ($this->callbacks['markUncertain'])($reservation);
    }

    public function requireAccepted(BlobRef $ref): ResourceRef
    {
        return ($this->callbacks['requireAccepted'])($ref);
    }

    public function listUnreferenced(UtcInstant $before, Cursor $cursor): ResourcePage
    {
        return ($this->callbacks['listUnreferenced'])($before, $cursor);
    }

    public function quarantine(SourceId $source, string $key, ResourceId $id, ?Ulid $staging): void
    {
        ($this->callbacks['quarantine'])($source, $key, $id, $staging);
    }

    public function recoveryRef(BlobWriteReservation $reservation): BlobRef
    {
        return ($this->callbacks['recoveryRef'])($reservation);
    }

    public function reconcileWriter(BlobWriteReservation $reservation, \Closure $proveRunnerStopped, \Closure $verifyObject): ?BlobRef
    {
        return ($this->callbacks['reconcileWriter'])($reservation, $proveRunnerStopped, $verifyObject);
    }
}
