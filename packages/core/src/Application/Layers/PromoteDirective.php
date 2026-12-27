<?php
declare(strict_types=1);

namespace KnowKit\Application\Layers;

use KnowKit\Domain\{Sha256, SourceVersionRef, Ulid, ValueGuard};
use KnowKit\Domain\Contract\JsonObject;

final readonly class PromoteDirective
{
    /**
     * @param list<SourceVersionRef> $derivedFrom
     */
    public function __construct(
        public Ulid $directiveId,
        public int $version,
        public string $title,
        public string $contentFormat,
        public string $body,
        public JsonObject $lockedRules,
        public array $derivedFrom,
        public Sha256 $approvalDigest,
    ) {
        ValueGuard::objects($derivedFrom, SourceVersionRef::class, 64);
    }
}
