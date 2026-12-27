<?php

declare(strict_types=1);

namespace KnowKit\Laravel;

use KnowKit\Domain\InstanceId;
use KnowKit\Domain\IsolationPreset;
use KnowKit\Registry\HostProfile;

/** Validated per-instance Laravel configuration value object. */
final readonly class InstanceConfig
{
    public function __construct(
        public InstanceId $id,
        public IsolationPreset $preset,
        public ?HostProfile $profile,
        public EnvironmentCredentials $credentials,
        public bool $httpEnabled,
        public mixed $registrar,
        public bool $jobsEnabled,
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
        );
    }
}
