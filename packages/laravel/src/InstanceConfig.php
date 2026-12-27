<?php

declare(strict_types=1);

namespace KnowKit\Laravel;

use KnowKit\Domain\InstanceId;
use KnowKit\Domain\IsolationPreset;
use KnowKit\Registry\AdapterRegistry;
use KnowKit\Registry\HostProfile;
use KnowKit\Registry\ReadinessReport;

/** Validated per-instance Laravel configuration value object. */
final readonly class InstanceConfig
{
    /**
     * @param (\Closure(InstanceId, HostProfile): ReadinessReport)|null $readinessResolver
     */
    public function __construct(
        public InstanceId $id,
        public IsolationPreset $preset,
        public ?HostProfile $profile,
        public EnvironmentCredentials $credentials,
        public bool $httpEnabled,
        public mixed $registrar,
        public bool $jobsEnabled,
        public ?AdapterRegistry $adapterRegistry = null,
        public ?string $verifiedProfileDigest = null,
        public ?\Closure $readinessResolver = null,
        public ?string $httpGuard = null,
    ) {
    }

    /**
     * @param array{
     *     id: InstanceId,
     *     preset: IsolationPreset,
     *     profile: ?HostProfile,
     *     credentials: EnvironmentCredentials,
     *     httpEnabled: bool,
     *     registrar: mixed,
     *     jobsEnabled: bool,
     *     adapterRegistry?: ?AdapterRegistry,
     *     verifiedProfileDigest?: ?string,
     *     readinessResolver?: (\Closure(InstanceId, HostProfile): ReadinessReport)|null,
     *     httpGuard?: ?string,
     * } $raw
     */
    public static function fromArray(array $raw): self
    {
        return new self(
            id: $raw['id'],
            preset: $raw['preset'],
            profile: $raw['profile'],
            credentials: $raw['credentials'],
            httpEnabled: $raw['httpEnabled'],
            registrar: $raw['registrar'],
            jobsEnabled: $raw['jobsEnabled'],
            adapterRegistry: $raw['adapterRegistry'] ?? null,
            verifiedProfileDigest: $raw['verifiedProfileDigest'] ?? null,
            readinessResolver: $raw['readinessResolver'] ?? null,
            httpGuard: $raw['httpGuard'] ?? null,
        );
    }
}
