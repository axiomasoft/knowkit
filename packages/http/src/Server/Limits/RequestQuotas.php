<?php

declare(strict_types=1);

namespace KnowKit\Http\Server\Limits;

use KnowKit\Adapter\LocalQuota\TenantQuota;
use KnowKit\Domain\TenantId;
use KnowKit\Port\QuotaGate;
use KnowKit\Port\QuotaLease;

final readonly class RequestQuotas
{
    /**
     * @param array<string, array{lane: string, concurrent: int, perMinute: int}> $operationPolicies
     */
    public function __construct(
        private QuotaGate $store = new TenantQuota(),
        private int $searchConcurrent = 16,
        private int $ingestConcurrent = 4,
        private int $searchPerMinute = 60,
        private int $ingestPerMinute = 10,
        private array $operationPolicies = [],
    ) {
        foreach ([$searchConcurrent, $ingestConcurrent] as $limit) {
            if ($limit < 1 || $limit > 1024) {
                throw new \InvalidArgumentException('Finite host quotas required');
            }
        }
        foreach ([$searchPerMinute, $ingestPerMinute] as $limit) {
            if ($limit < 1 || $limit > 1000000) {
                throw new \InvalidArgumentException('Finite host quotas required');
            }
        }
        foreach ($operationPolicies as $operation => $policy) {
            /** @var int|string $operation */
            if (!is_string($operation) || $operation === '') {
                throw new \InvalidArgumentException('Named operation required');
            }
            if (
                preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $policy['lane']) !== 1
                || $policy['concurrent'] < 1 || $policy['concurrent'] > 1024
                || $policy['perMinute'] < 1 || $policy['perMinute'] > 1000000
            ) {
                throw new \InvalidArgumentException('Finite named operation quota required');
            }
        }
    }

    public function acquire(TenantId $tenant, string $operation): ?QuotaLease
    {
        if (isset($this->operationPolicies[$operation])) {
            $policy = $this->operationPolicies[$operation];

            return $this->store->acquire(
                tenant: $tenant,
                lane: $policy['lane'],
                concurrent: $policy['concurrent'],
                perMinute: $policy['perMinute'],
            );
        }
        if ($operation === 'search') {
            return $this->store->acquire(tenant: $tenant, lane: 'search', concurrent: $this->searchConcurrent, perMinute: $this->searchPerMinute);
        }
        if (in_array($operation, ['addVersion', 'startIngestJob', 'reprocess'], true)) {
            return $this->store->acquire(tenant: $tenant, lane: 'ingest', concurrent: $this->ingestConcurrent, perMinute: $this->ingestPerMinute);
        }

        return null;
    }
}
