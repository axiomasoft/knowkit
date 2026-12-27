<?php

declare(strict_types=1);

namespace KnowKit\Laravel;

use Illuminate\Contracts\Config\Repository;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\InstanceId;
use KnowKit\Domain\IsolationPreset;
use KnowKit\Domain\Outcome;
use KnowKit\Registry\AdapterRegistry;
use KnowKit\Registry\HostProfile;

/** Parses and validates `knowkit.default` and `knowkit.instances` into typed InstanceConfig objects. */
final readonly class InstanceConfigLoader
{
    /**
     * @param callable(): AdapterRegistry $resolveAdapterRegistry
     * @return array{defaultName: string, instances: array<string, InstanceConfig>}
     */
    public function load(Repository $config, callable $resolveAdapterRegistry): array
    {
        $defaultName = $config->get('knowkit.default');
        if (!is_string($defaultName) || $defaultName === '') {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_default_instance');
        }
        $rawInstances = $config->get('knowkit.instances');
        if (!is_array($rawInstances)) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_instances_config');
        }

        /** @var array<string, InstanceConfig> $instances */
        $instances = [];
        foreach ($rawInstances as $name => $raw) {
            if (!is_string($name) || !is_array($raw)) {
                throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_instances_config');
            }
            $instances[$name] = $this->parseInstance($name, $raw, $resolveAdapterRegistry);
        }

        return [
            'defaultName' => $defaultName,
            'instances' => $instances,
        ];
    }

    /**
     * @param array<array-key, mixed> $raw
     * @param callable(): AdapterRegistry $resolveAdapterRegistry
     */
    private function parseInstance(string $name, array $raw, callable $resolveAdapterRegistry): InstanceConfig
    {
        $instanceId = InstanceId::fromString($name);

        $presetRaw = $raw['preset'] ?? IsolationPreset::SingleLocal->value;
        if (!is_string($presetRaw)) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_isolation_preset');
        }
        $preset = IsolationPreset::tryFrom($presetRaw);
        if ($preset === null) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_isolation_preset');
        }

        $credNames = $raw['credentials'] ?? [];
        if (!is_array($credNames)) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_environment_reference');
        }
        $credentials = new EnvironmentCredentials($credNames);

        $http = $raw['http'] ?? ['enabled' => false, 'registrar' => null];
        if (!is_array($http) || !is_bool($http['enabled'] ?? false)) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_enable_flag');
        }
        $httpEnabled = (bool) ($http['enabled'] ?? false);

        $jobs = $raw['jobs'] ?? ['enabled' => false];
        if (!is_array($jobs) || !is_bool($jobs['enabled'] ?? false)) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_enable_flag');
        }
        $jobsEnabled = (bool) ($jobs['enabled'] ?? false);

        $profileRaw = $raw['profile'] ?? null;
        $validatedProfile = null;
        if ($profileRaw !== null) {
            if (!is_string($profileRaw)) {
                throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'host_profile_invalid');
            }
            $validatedProfile = HostProfile::fromJson(
                json: $profileRaw,
                registry: $resolveAdapterRegistry(),
            );
        }

        return new InstanceConfig(
            id: $instanceId,
            preset: $preset,
            profile: $validatedProfile,
            credentials: $credentials,
            httpEnabled: $httpEnabled,
            registrar: $http['registrar'] ?? null,
            jobsEnabled: $jobsEnabled,
        );
    }
}
