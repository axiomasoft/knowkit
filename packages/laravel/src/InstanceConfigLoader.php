<?php

declare(strict_types=1);

namespace KnowKit\Laravel;

use Illuminate\Contracts\Config\Repository;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\InstanceId;
use KnowKit\Domain\IsolationPreset;
use KnowKit\Domain\Outcome;
use KnowKit\Registry\AdapterRegistry;
use KnowKit\Registry\HostProfile;
use KnowKit\Registry\HostProfileBuilder;

/** Parses and validates `knowkit.default` and `knowkit.instances` into typed InstanceConfig objects. */
final readonly class InstanceConfigLoader
{
    /**
     * @param callable(string): AdapterRegistry $resolveAdapterRegistry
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
     * @param callable(string): AdapterRegistry $resolveAdapterRegistry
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
        $httpGuard = $http['guard'] ?? null;
        if ($httpGuard !== null && (!is_string($httpGuard) || trim($httpGuard) === '')) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_http_guard');
        }

        $jobs = $raw['jobs'] ?? ['enabled' => false];
        if (!is_array($jobs) || !is_bool($jobs['enabled'] ?? false)) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_enable_flag');
        }
        $jobsEnabled = (bool) ($jobs['enabled'] ?? false);

        $verifiedDigest = $raw['verified_profile_digest'] ?? null;
        if ($verifiedDigest !== null && (!is_string($verifiedDigest) || preg_match('/\A[a-f0-9]{64}\z/D', $verifiedDigest) !== 1)) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_verified_profile_digest');
        }

        $readinessResolver = $raw['readiness_resolver'] ?? null;
        if ($readinessResolver !== null && !$readinessResolver instanceof \Closure) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_readiness_resolver');
        }

        $registry = $this->resolveRegistry($name, $raw, $resolveAdapterRegistry);

        $profileRaw = $raw['profile'] ?? null;
        $validatedProfile = null;
        if ($profileRaw !== null) {
            $effectiveRegistry = $registry ?? $resolveAdapterRegistry($name);
            $registry = $effectiveRegistry;
            $validatedProfile = $this->parseProfile($profileRaw, $effectiveRegistry);
        }

        return new InstanceConfig(
            id: $instanceId,
            preset: $preset,
            profile: $validatedProfile,
            credentials: $credentials,
            httpEnabled: $httpEnabled,
            registrar: $http['registrar'] ?? null,
            jobsEnabled: $jobsEnabled,
            adapterRegistry: $registry,
            verifiedProfileDigest: $verifiedDigest,
            readinessResolver: $readinessResolver,
            httpGuard: $httpGuard,
        );
    }

    /**
     * @param array<array-key, mixed> $raw
     * @param callable(string): AdapterRegistry $resolveAdapterRegistry
     */
    private function resolveRegistry(string $name, array $raw, callable $resolveAdapterRegistry): ?AdapterRegistry
    {
        if (!array_key_exists('adapter_registry', $raw) || $raw['adapter_registry'] === null) {
            return null;
        }
        $candidate = $raw['adapter_registry'];
        if ($candidate instanceof \Closure) {
            $candidate = $candidate($name);
        }
        if (!$candidate instanceof AdapterRegistry) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_adapter_registry');
        }

        return $candidate;
    }

    private function parseProfile(mixed $profileRaw, AdapterRegistry $registry): HostProfile
    {
        if ($profileRaw instanceof HostProfile) {
            return $profileRaw;
        }
        if ($profileRaw instanceof HostProfileBuilder) {
            return $profileRaw->build($registry);
        }
        if ($profileRaw instanceof \Closure) {
            $resolved = $profileRaw($registry);
            if (!$resolved instanceof HostProfile) {
                throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'host_profile_invalid');
            }

            return $resolved;
        }
        if (is_string($profileRaw)) {
            return HostProfile::fromJson(json: $profileRaw, registry: $registry);
        }
        if (is_array($profileRaw)) {
            $document = self::arrayToProfileDocument($profileRaw);

            return new HostProfile(document: $document, registry: $registry);
        }

        throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'host_profile_invalid');
    }

    /**
     * Converts a PHP associative array from config/knowkit.php into a typed JsonObject,
     * ensuring known object fields remain empty JsonObjects instead of JSON arrays when [].
     *
     * @param array<array-key, mixed> $raw
     */
    private static function arrayToProfileDocument(array $raw): JsonObject
    {
        $objectKeys = [
            'adapterBindings' => true,
            'parserProfiles' => true,
            'searchProfiles' => true,
            'coveragePolicy' => true,
            'quotas' => true,
            'tokenizer' => true,
            'externalOwnerContract' => true,
        ];
        $members = [];
        foreach ($raw as $key => $value) {
            if (!is_string($key)) {
                throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'host_profile_invalid');
            }
            if ($key === 'adapterBindings' && is_array($value)) {
                $bindings = [];
                foreach ($value as $port => $binding) {
                    if (!is_string($port) || !is_array($binding)) {
                        throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'host_profile_invalid');
                    }
                    $bindingMembers = [];
                    foreach ($binding as $bKey => $bVal) {
                        if (!is_string($bKey)) {
                            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'host_profile_invalid');
                        }
                        $bindingMembers[$bKey] = ($bKey === 'config' && is_array($bVal))
                            ? self::arrayToJsonObject($bVal)
                            : self::normalizeJsonValue($bVal);
                    }
                    $bindings[$port] = new JsonObject($bindingMembers);
                }
                $members[$key] = new JsonObject($bindings);
                continue;
            }
            if (isset($objectKeys[$key]) && is_array($value)) {
                $members[$key] = self::arrayToJsonObject($value);
                continue;
            }
            $members[$key] = self::normalizeJsonValue($value);
        }

        return new JsonObject($members);
    }

    /** @param array<array-key, mixed> $map */
    private static function arrayToJsonObject(array $map): JsonObject
    {
        $out = [];
        foreach ($map as $key => $value) {
            if (!is_string($key)) {
                throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'host_profile_invalid');
            }
            $out[$key] = self::normalizeJsonValue($value);
        }

        return new JsonObject($out);
    }

    private static function normalizeJsonValue(mixed $value): mixed
    {
        if ($value instanceof JsonObject) {
            return $value;
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map(self::normalizeJsonValue(...), $value);
            }

            return self::arrayToJsonObject($value);
        }

        return $value;
    }
}
