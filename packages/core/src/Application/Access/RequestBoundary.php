<?php
declare(strict_types=1);

namespace KnowKit\Application\Access;

use KnowKit\Domain\{DomainFailure, Outcome};
use KnowKit\Domain\Contract\JsonObject;

/** Shared transport/tool guard. Authentication is always supplied by the host, never the body. */
final readonly class RequestBoundary
{
    public const FORBIDDEN_FIELDS = [
        'scope', 'context', 'identity', 'accessContext', 'policyContext', 'usageContext',
        'tenant', 'tenantId', 'kbId', 'subject', 'subjectId', 'actorId', 'audience',
        'grants', 'scopes', 'egress', 'purpose', 'policyEpoch', 'hostScopeHash',
    ];

    public function __construct(private HostIdentity $host) {}

    public static function assertUntrustedPayload(JsonObject $payload): void
    {
        foreach (self::FORBIDDEN_FIELDS as $field) {
            if ($payload->has($field)) {
                throw new DomainFailure(Outcome::Denied, 'untrusted_context');
            }
        }
    }

    public function context(JsonObject $body): AccessContext
    {
        $context = AccessContext::fromHost($this->host);
        self::assertUntrustedPayload($body);
        return $context;
    }
}
