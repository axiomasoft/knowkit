<?php
declare(strict_types=1);

namespace KnowKit\Domain\Layers;

use KnowKit\Domain\{Fingerprint, KbId, LocalId, Sha256, SnapshotId, SnapshotRef, TenantId, Ulid, ValueGuard};
use KnowKit\Domain\Contract\JsonObject;

final readonly class LayerBacking
{
    /**
     * @param list<LocalId>|null $serverIds
     */
    private function __construct(
        public string $kind,
        public ?Ulid $directiveId = null,
        public ?Sha256 $directiveDigest = null,
        public ?SnapshotRef $snapshotRef = null,
        public ?Ulid $catalogMountId = null,
        public ?TenantId $catalogTenantId = null,
        public ?Sha256 $mountGrantDigest = null,
        public ?array $serverIds = null,
        public ?LocalId $overlayKey = null,
    ) {
    }

    public static function directive(Ulid $directiveId, Sha256 $directiveDigest): self
    {
        return new self('directive', directiveId: $directiveId, directiveDigest: $directiveDigest);
    }

    public static function snapshot(SnapshotRef $snapshotRef): self
    {
        return new self('snapshot', snapshotRef: $snapshotRef);
    }

    public static function catalogMount(Ulid $catalogMountId, TenantId $catalogTenantId, Sha256 $mountGrantDigest): self
    {
        return new self(
            'catalog_mount',
            catalogMountId: $catalogMountId,
            catalogTenantId: $catalogTenantId,
            mountGrantDigest: $mountGrantDigest,
        );
    }

    /** @param list<LocalId> $serverIds */
    public static function toolCatalog(array $serverIds): self
    {
        ValueGuard::objects($serverIds, LocalId::class, 32);
        return new self('tool_catalog', serverIds: $serverIds);
    }

    public static function overlay(LocalId $overlayKey): self
    {
        return new self('overlay', overlayKey: $overlayKey);
    }

    public static function fromWire(JsonObject $wire): self
    {
        $kind = $wire->string('kind');

        return match ($kind) {
            'directive' => self::directive(
                new Ulid($wire->string('directiveId')),
                new Sha256($wire->string('directiveDigest')),
            ),
            'snapshot' => self::snapshot(
                self::snapshotRefFromWire($wire->object('snapshotRef')),
            ),
            'catalog_mount' => self::catalogMount(
                new Ulid($wire->string('catalogMountId')),
                new TenantId($wire->string('catalogTenantId')),
                new Sha256($wire->string('mountGrantDigest')),
            ),
            'tool_catalog' => self::toolCatalog(
                array_map(static fn(string $id): LocalId => new LocalId($id), $wire->stringList('serverIds')),
            ),
            'overlay' => self::overlay(new LocalId($wire->string('overlayKey'))),
            default => throw new \InvalidArgumentException('Unknown LayerBacking kind: ' . $kind),
        };
    }

    private static function snapshotRefFromWire(JsonObject $wire): SnapshotRef
    {
        return new SnapshotRef(
            new TenantId($wire->string('tenantId')),
            new KbId($wire->string('kbId')),
            new SnapshotId($wire->string('snapshotId')),
            new Fingerprint($wire->string('manifestDigest')),
        );
    }

    public function toWire(): JsonObject
    {
        return match ($this->kind) {
            'directive' => new JsonObject([
                'kind' => 'directive',
                'directiveId' => $this->directiveId?->value,
                'directiveDigest' => $this->directiveDigest?->value,
            ]),
            'snapshot' => new JsonObject([
                'kind' => 'snapshot',
                'snapshotRef' => $this->snapshotRef?->toWire(),
            ]),
            'catalog_mount' => new JsonObject([
                'kind' => 'catalog_mount',
                'catalogMountId' => $this->catalogMountId?->value,
                'catalogTenantId' => $this->catalogTenantId?->value,
                'mountGrantDigest' => $this->mountGrantDigest?->value,
            ]),
            'tool_catalog' => new JsonObject([
                'kind' => 'tool_catalog',
                'serverIds' => array_map(
                    static fn(LocalId $id): string => $id->value,
                    $this->serverIds ?? [],
                ),
            ]),
            'overlay' => new JsonObject([
                'kind' => 'overlay',
                'overlayKey' => $this->overlayKey?->value,
            ]),
            default => throw new \LogicException('Unknown LayerBacking kind'),
        };
    }
}
