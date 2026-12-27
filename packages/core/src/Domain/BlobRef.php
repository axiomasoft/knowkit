<?php
declare(strict_types=1);

namespace KnowKit\Domain;

final readonly class BlobRef
{
    public function __construct(public TenantId $tenantId, public SourceId $sourceId, public Sha256 $digest,
        public Uint64 $byteLength, public string $storageId, public string $objectVersion, public string $ownerKind)
    {
        ValueGuard::text($storageId, 128); ValueGuard::text($objectVersion, 256);
        if (!in_array($ownerKind, ['owned', 'external'], true)) { throw new \InvalidArgumentException('Owner kind required'); }
    }

    public function equals(self $other): bool
    {
        return $this->tenantId->equals($other->tenantId)
            && $this->sourceId->equals($other->sourceId)
            && $this->digest->equals($other->digest)
            && $this->byteLength->equals($other->byteLength)
            && $this->storageId === $other->storageId
            && $this->objectVersion === $other->objectVersion
            && $this->ownerKind === $other->ownerKind;
    }
}
