<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Catalog;

use KnowKit\Domain\{DomainFailure, Outcome, PageCursor, SourceId};
use KnowKit\Domain\Contract\{Jcs, JsonObject};

/** HMAC-authenticated keyset cursor bound to tenant, KB, filter, security scope, and limit. */
final readonly class SignedPageCursor
{
    public function __construct(#[\SensitiveParameter] private string $secret)
    {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('Cursor secret >= 32 bytes required');
        }
    }

    public function decode(PageCursor $cursor): string
    {
        if ($cursor->token === null) {
            return '';
        }
        $parts = explode('.', $cursor->token);
        if (count($parts) !== 2 || !hash_equals($this->sign($cursor, $parts[0]), $parts[1])) {
            throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
        }
        return (new SourceId($parts[0]))->value;
    }

    public function encode(PageCursor $cursor, string $lastId): string
    {
        return $lastId . '.' . $this->sign($cursor, $lastId);
    }

    private function sign(PageCursor $cursor, string $id): string
    {
        return hash_hmac('sha256', $this->binding($cursor) . "\0" . $id, $this->secret);
    }

    private function binding(PageCursor $cursor): string
    {
        return Jcs::canonicalize(new JsonObject([
            'tenant' => $cursor->tenantId->value,
            'kb' => $cursor->kbId->value,
            'collection' => $cursor->filter->collectionId?->value,
            'security' => $cursor->securityScopeDigest->value,
            'limit' => $cursor->limit,
        ]));
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['cursor' => 'hmac-sha256'];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('SignedPageCursor cannot be serialized');
    }
}
