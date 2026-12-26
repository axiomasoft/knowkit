<?php
declare(strict_types=1);

namespace KnowKit\Registry;

use KnowKit\Domain\{AdapterId, Capability, CapabilityDeclaration, DomainFailure, EffectiveProfile, Fingerprint, Outcome};
use KnowKit\Domain\Contract\{ContractValidator, SchemaSet};
use KnowKit\Port\Tokenizer;

/** Explicit register -> boot -> resolve; no scans, implicit defaults or paid verification. */
final class AdapterRegistry
{
    /** @var array<string, array{AdapterDescriptor, Factory<*>}> */
    private array $entries = [];

    /** @var array<string, array{validator: ContractValidator, schemaId: string}> */
    private array $validators = [];

    private bool $booted = false;

    /** @param Factory<*> $factory */
    public function register(AdapterDescriptor $descriptor, Factory $factory): void
    {
        if ($this->booted || isset($this->entries[$descriptor->id->value])) {
            throw new DomainFailure(Outcome::Incompatible, 'duplicate_adapter');
        }
        $this->entries[$descriptor->id->value] = [$descriptor, $factory];
    }

    public function has(AdapterId $id): bool
    {
        return isset($this->entries[$id->value]);
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    /** @return array<string, AdapterDescriptor> */
    public function descriptors(): array
    {
        $out = [];
        foreach ($this->entries as $id => [$descriptor]) {
            $out[$id] = $descriptor;
        }
        return $out;
    }

    public function describe(AdapterId $id): AdapterDescriptor
    {
        return $this->entry($id)[0];
    }

    public function boot(): void
    {
        $validators = [];
        foreach ($this->entries as $key => [$descriptor]) {
            $graph = [];
            foreach ($descriptor->capabilities as $capability) {
                if (isset($graph[$capability->id->value])) {
                    throw new DomainFailure(Outcome::Incompatible, 'duplicate_capability');
                }
                $graph[$capability->id->value] = array_map(static fn(Capability $c): string => $c->value, $capability->requires);
            }
            $visiting = $visited = [];
            $visit = function (string $name) use (&$visit, &$visiting, &$visited, $graph): void {
                if (!array_key_exists($name, $graph)) {
                    throw new DomainFailure(Outcome::Incompatible, 'unsupported_capability');
                }
                if (isset($visiting[$name])) {
                    throw new DomainFailure(Outcome::Incompatible, 'capability_cycle');
                }
                if (isset($visited[$name])) {
                    return;
                }
                $visiting[$name] = true;
                foreach ($graph[$name] as $dependency) {
                    $visit($dependency);
                }
                unset($visiting[$name]);
                $visited[$name] = true;
            };
            foreach (array_keys($graph) as $name) {
                $visit($name);
            }
            $schema = $descriptor->configSchema->toWire();
            $schemaId = $schema->string('$id');
            $validators[$key] = [
                'validator' => new ContractValidator(new SchemaSet([$schemaId => $schema])),
                'schemaId' => $schemaId,
            ];
        }
        $this->validators = $validators;
        $this->booted = true;
    }

    public function resolve(AdapterId $id, EffectiveProfile $profile): object
    {
        [$descriptor, $factory] = $this->entry($id); // A typo errors before touching another factory.
        $this->validate($id, $profile);
        $instance = $factory->create($profile);
        $contract = PortContracts::interfaceFor($descriptor->kind);
        if (!$instance instanceof $contract) {
            throw new DomainFailure(Outcome::Incompatible, 'adapter_contract_violation');
        }
        if ($instance instanceof Tokenizer && $descriptor->tokenizerIdentity !== null) {
            $instance->capabilities()->requireExact($descriptor->tokenizerIdentity);
        }
        return $instance;
    }

    /**
     * Typed resolution helper verifying the resolved adapter implements $contract.
     *
     * @template T of object
     * @param class-string<T> $contract
     * @return T
     */
    public function resolveAs(AdapterId $id, EffectiveProfile $profile, string $contract): object
    {
        $instance = $this->resolve($id, $profile);
        if (!$instance instanceof $contract) {
            throw new DomainFailure(Outcome::Incompatible, 'adapter_contract_violation');
        }
        return $instance;
    }

    /** Offline validation only. Neither this nor describe/readiness invokes Factory. */
    public function validate(AdapterId $id, EffectiveProfile $profile): void
    {
        [$descriptor] = $this->entry($id);
        if (!$this->booted) {
            throw new DomainFailure(Outcome::Incompatible, 'registry_not_booted');
        }
        $bound = false;
        foreach ($profile->adapterBindings as $port => $adapter) {
            if ($adapter->value === $id->value) {
                $bound = true;
                if ($port !== $descriptor->kind->value) {
                    throw new DomainFailure(Outcome::Incompatible, 'adapter_kind_mismatch');
                }
            }
        }
        if (!$bound) {
            throw new DomainFailure(Outcome::Incompatible, 'unknown_adapter');
        }
        $config = $profile->config($id);
        foreach ($descriptor->requiresExt as $ext) {
            if (!extension_loaded($ext)) {
                throw new DomainFailure(Outcome::Unavailable, 'extension_unavailable');
            }
        }
        $provided = array_map(static fn(CapabilityDeclaration $cap): Capability => $cap->id, $descriptor->capabilities);
        foreach ($profile->requiredCapabilities[$id->value] ?? [] as $required) {
            if (!in_array($required, $provided, true)) {
                throw new DomainFailure(Outcome::Incompatible, 'unsupported_capability');
            }
        }
        $cached = $this->validators[$id->value] ?? null;
        if ($cached === null) {
            $schema = $descriptor->configSchema->toWire();
            $schemaId = $schema->string('$id');
            $cached = [
                'validator' => new ContractValidator(new SchemaSet([$schemaId => $schema])),
                'schemaId' => $schemaId,
            ];
            $this->validators[$id->value] = $cached;
        }
        if ($cached['validator']->validateValue($config, $cached['schemaId']) !== []) {
            throw new DomainFailure(Outcome::Incompatible, 'adapter_configuration_invalid');
        }
    }

    public function readiness(
        AdapterId $id,
        HostProfile $profile,
        bool $enabled = true,
        ?Fingerprint $verifiedProfile = null,
        bool $failed = false,
    ): ReadinessReport {
        try {
            $this->entry($id);
        } catch (DomainFailure) {
            return new ReadinessReport(false, $enabled, false, false, $failed, true);
        }
        try {
            $this->validate($id, $profile->effectiveProfile());
            $configured = true;
        } catch (DomainFailure) {
            $configured = false;
        }
        return new ReadinessReport(
            true,
            $enabled,
            $configured,
            $configured && $verifiedProfile?->equals($profile->digest()) === true,
            $failed,
            false,
        );
    }

    /** @return array{AdapterDescriptor, Factory<*>} */
    private function entry(AdapterId $id): array
    {
        return $this->entries[$id->value] ?? throw new DomainFailure(Outcome::Incompatible, 'unknown_adapter');
    }
}
