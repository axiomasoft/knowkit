<?php
declare(strict_types=1);

namespace KnowKit\Domain\Layers;

use KnowKit\Domain\{ActorId, Fingerprint, Sha256, SourceVersionRef, TenantId, Ulid, UtcInstant, ValueGuard};
use KnowKit\Domain\Contract\{HashDomain, JsonObject};

final readonly class DirectiveArtifact
{
    private Fingerprint $digest;

    /**
     * @param list<SourceVersionRef> $derivedFrom
     */
    public function __construct(
        public TenantId $tenantId,
        public Ulid $directiveId,
        public int $version,
        public string $title,
        public string $contentFormat,
        public string $body,
        public Sha256 $bodyDigest,
        public JsonObject $lockedRules,
        public ActorId $promotedBy,
        public UtcInstant $promotedAt,
        public array $derivedFrom,
        public Sha256 $approvalDigest,
    ) {
        if ($version < 1 || $version > 1000000) {
            throw new \InvalidArgumentException('Directive version must be 1..1000000');
        }
        ValueGuard::text($title, 256);
        if ($contentFormat !== 'compact_markdown' && $contentFormat !== 'canonical_json') {
            throw new \InvalidArgumentException('Unsupported directive contentFormat');
        }
        if ($body === '' || preg_match('//u', $body) !== 1 || mb_strlen($body, 'UTF-8') > 131072) {
            throw new \InvalidArgumentException('Bounded nonempty UTF-8 body required');
        }
        RuleValueValidator::assertRuleMap($lockedRules, 'lockedRules');
        ValueGuard::objects($derivedFrom, SourceVersionRef::class, 64);
        $this->digest = new Fingerprint(HashDomain::DirectiveArtifact->digest($this->toWire()));
    }

    public function toWire(): JsonObject
    {
        return new JsonObject([
            'schemaVersion' => 'directive-artifact:1',
            'tenantId' => $this->tenantId->value,
            'directiveId' => $this->directiveId->value,
            'version' => $this->version,
            'title' => $this->title,
            'contentFormat' => $this->contentFormat,
            'body' => $this->body,
            'bodyDigest' => $this->bodyDigest->value,
            'lockedRules' => $this->lockedRules,
            'promotedBy' => $this->promotedBy->value,
            'promotedAt' => $this->promotedAt->value,
            'derivedFrom' => array_map(
                static fn(SourceVersionRef $ref): JsonObject => $ref->toWire(),
                $this->derivedFrom,
            ),
            'approvalDigest' => $this->approvalDigest->value,
        ]);
    }

    public function artifactDigest(): Fingerprint
    {
        return $this->digest;
    }
}
