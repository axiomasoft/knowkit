<?php
declare(strict_types=1);

namespace KnowKit\Registry;

use KnowKit\Domain\{AdapterId, Capability, CapabilityDeclaration, CredentialRef, DomainFailure, EffectiveProfile, Fingerprint, FrozenJson, Outcome, Sha256, TokenizerIdentity};
use KnowKit\Domain\Contract\{ContractValidator, JsonObject, ProfileSafetyGuard, SchemaSet, StrictJson};

/** Frozen host customization. Metadata is explicit; validation never constructs adapters. */
final class HostProfile
{
    private static ?ContractValidator $validator = null;
    private static string $schemaId = '';

    private readonly FrozenJson $value;
    private readonly FrozenJson $input;
    private readonly EffectiveProfile $effective;
    private readonly Fingerprint $digest;
    public readonly ?TokenizerIdentity $tokenizer;

    public static function fromJson(string $json, AdapterRegistry $registry, ?ContractValidator $validator = null): self
    {
        $value = StrictJson::decode($json);
        if (!$value instanceof JsonObject) {
            throw new \InvalidArgumentException('Host profile object required');
        }

        return new self($value, $registry, $validator);
    }

    public function __construct(JsonObject $document, AdapterRegistry $registry, ?ContractValidator $validator = null)
    {
        [$resolvedValidator, $schemaId] = self::validator($validator);
        if ($resolvedValidator->validateValue($document, $schemaId) !== []) {
            throw new DomainFailure(Outcome::Incompatible, 'host_profile_invalid');
        }
        ProfileSafetyGuard::assertSafe($document);
        $this->input = new FrozenJson($document);

        [$bindings, $configuration, $required, $metadata, $redacted] = self::compileBindings($document, $registry);
        $this->tokenizer = self::resolveTokenizer($document, $bindings, $metadata, $required, $registry);
        if ($document->get('quotas')->get('maxTokens') !== null && $this->tokenizer === null) {
            throw new DomainFailure(Outcome::Incompatible, 'tokenizer_required');
        }

        $this->value = new FrozenJson(
            $document->with('adapterBindings', new JsonObject($redacted))
                ->with('adapters', new JsonObject($metadata)),
        );
        $this->digest = new Fingerprint(hash('sha256', $this->value->canonical()));

        // Preserve the P1.5 Factory API, while binding its digest to ALL host semantic inputs.
        $this->effective = new EffectiveProfile(
            'host:' . $this->digest->value,
            $document->string('version'),
            $bindings,
            $configuration,
            $required,
        );
        foreach ($bindings as $id) {
            $registry->validate($id, $this->effective);
        }
    }

    public function toWire(): JsonObject
    {
        return $this->value->toWire();
    }

    public function digest(): Fingerprint
    {
        return $this->digest;
    }

    public function effectiveProfile(): EffectiveProfile
    {
        return $this->effective;
    }

    public function withQuotas(JsonObject $quotas, AdapterRegistry $registry, ?ContractValidator $validator = null): self
    {
        return new self($this->input->toWire()->with('quotas', $quotas), $registry, $validator);
    }

    /** @return array{digest: string} */
    public function __debugInfo(): array
    {
        return ['digest' => $this->digest->value];
    }

    /**
     * Sorted JSON-pointer diff of safe exports; neither profile is mutated.
     *
     * @return list<array<string, mixed>>
     */
    public function diff(self $other): array
    {
        $changes = [];
        $visit = function (mixed $a, mixed $b, string $path) use (&$visit, &$changes): void {
            if (SchemaSet::jsonEqual($a, $b)) {
                return;
            }
            if ($a instanceof JsonObject && $b instanceof JsonObject) {
                $keys = array_unique([...$a->keys(), ...$b->keys()]);
                sort($keys, SORT_STRING);
                foreach ($keys as $key) {
                    $childPath = $path . SchemaSet::pointer($key);
                    if ($a->has($key) !== $b->has($key)) {
                        $changes[] = [
                            'path' => $childPath,
                            'before' => $a->get($key),
                            'after' => $b->get($key),
                            'beforePresent' => $a->has($key),
                            'afterPresent' => $b->has($key),
                        ];
                    } else {
                        $visit($a->get($key), $b->get($key), $childPath);
                    }
                }
            } else {
                $changes[] = ['path' => $path, 'before' => $a, 'after' => $b];
            }
        };
        $visit($this->toWire(), $other->toWire(), '');
        usort($changes, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $changes;
    }

    private const SCHEMA_ID = 'urn:knowkit:host-profile:1';

    /** @return array{0: ContractValidator, 1: string} */
    private static function validator(?ContractValidator $provided): array
    {
        if ($provided !== null) {
            return [$provided, self::$schemaId !== '' ? self::$schemaId : self::SCHEMA_ID];
        }
        if (self::$validator === null) {
            $schema = StrictJson::decode((string) file_get_contents(__DIR__ . '/host-profile.schema.json'));
            if (!$schema instanceof JsonObject || !is_string($schema->get('$id'))) {
                throw new \LogicException('Invalid host profile schema');
            }
            self::$schemaId = $schema->get('$id');
            self::$validator = new ContractValidator(new SchemaSet([self::$schemaId => $schema]));
        }

        return [self::$validator, self::$schemaId];
    }

    /**
     * @return array{
     *     0: array<string, AdapterId>,
     *     1: array<string, array<string, mixed>>,
     *     2: array<string, list<Capability>>,
     *     3: array<string, JsonObject>,
     *     4: array<string, JsonObject>,
     * }
     */
    private static function compileBindings(JsonObject $document, AdapterRegistry $registry): array
    {
        $bindings = $configuration = $required = $metadata = $redacted = [];
        foreach ($document->object('adapterBindings') as $port => $binding) {
            if (!$binding instanceof JsonObject) {
                throw new DomainFailure(Outcome::Incompatible, 'host_profile_invalid');
            }
            $id = new AdapterId($binding->string('adapterId'));
            $descriptor = $registry->describe($id);
            if ($descriptor->kind->value !== $port) {
                throw new DomainFailure(Outcome::Incompatible, 'adapter_kind_mismatch');
            }
            if (isset($configuration[$id->value])) {
                throw new DomainFailure(Outcome::Incompatible, 'duplicate_adapter_binding');
            }
            $bindings[$port] = $id;
            $config = $binding->object('config');
            $configuration[$id->value] = self::configuration($config);
            $caps = [];
            foreach ($binding->stringList('capabilities') as $name) {
                $cap = CapabilityDeclaration::named($name)->id;
                $caps[$cap->value] = $cap;
            }
            $required[$id->value] = array_values($caps);
            foreach ($binding->stringList('featureClaims') as $name) {
                if (($descriptor->features[$name] ?? false) !== true) {
                    throw new DomainFailure(Outcome::Incompatible, 'unsupported_capability');
                }
            }
            $metadata[$id->value] = new JsonObject([
                'kind' => $port,
                'version' => $descriptor->version,
                'packageFingerprint' => $descriptor->packageFingerprint?->value,
                'weightsFingerprint' => $descriptor->weightsFingerprint?->value,
                'configSchemaDigest' => hash('sha256', $descriptor->configSchema->canonical()),
                'capabilities' => array_map(
                    static fn(CapabilityDeclaration $c): JsonObject => new JsonObject([
                        'id' => $c->id->value,
                        'requires' => array_map(static fn(Capability $r): string => $r->value, $c->requires),
                    ]),
                    $descriptor->capabilities,
                ),
                'features' => new JsonObject($descriptor->features),
                'requiresExt' => $descriptor->requiresExt,
                'tokenizerIdentity' => $descriptor->tokenizerIdentity?->toWire(),
            ]);
            $redacted[$port] = $binding->with('config', ProfileSafetyGuard::redactObject($config));
        }

        return [$bindings, $configuration, $required, $metadata, $redacted];
    }

    /**
     * @param array<string, AdapterId> $bindings
     * @param array<string, JsonObject> $metadata
     * @param array<string, list<Capability>> $required
     */
    private static function resolveTokenizer(
        JsonObject $document,
        array $bindings,
        array $metadata,
        array $required,
        AdapterRegistry $registry,
    ): ?TokenizerIdentity {
        $tokenizer = $document->get('tokenizer');
        if (!$tokenizer instanceof JsonObject) {
            return null;
        }
        $identity = new TokenizerIdentity(
            new AdapterId($tokenizer->string('tokenizerId')),
            $tokenizer->string('tokenizerVersion'),
            new Sha256($tokenizer->string('vocabularyDigest')),
        );
        $id = $bindings['tokenizer'] ?? null;
        if ($id?->value !== $identity->id->value
            || $metadata[$id->value]->get('version') !== $identity->version
            || !in_array(Capability::ExactTokenizer, $required[$id->value], true)) {
            throw new DomainFailure(Outcome::Incompatible, 'tokenizer_mismatch');
        }
        $declared = $registry->describe($id)->tokenizerIdentity;
        if ($declared === null) {
            throw new DomainFailure(Outcome::Incompatible, 'tokenizer_mismatch');
        }
        $declared->assertCompatible($identity);

        return $identity;
    }

    /** @return array<string, mixed> */
    private static function configuration(JsonObject $object): array
    {
        $out = [];
        foreach ($object as $key => $value) {
            if ($value instanceof JsonObject && $value->has('credentialRef')) {
                if (count($value) !== 2 || !is_string($value->get('credentialRef')) || !is_bool($value->get('present'))) {
                    throw new DomainFailure(Outcome::Incompatible, 'unsafe_profile_setting');
                }
                $value = new CredentialRef($value->string('credentialRef'), $value->bool('present'));
            } elseif ($value instanceof JsonObject) {
                $value = self::configuration($value);
            } elseif (is_array($value)) {
                $value = self::configurationList($value);
            }
            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * @param array<array-key, mixed> $items
     * @return array<array-key, mixed>
     */
    private static function configurationList(array $items): array
    {
        $out = [];
        foreach ($items as $key => $item) {
            if ($item instanceof JsonObject && $item->has('credentialRef')) {
                if (count($item) !== 2 || !is_string($item->get('credentialRef')) || !is_bool($item->get('present'))) {
                    throw new DomainFailure(Outcome::Incompatible, 'unsafe_profile_setting');
                }
                $out[$key] = new CredentialRef($item->string('credentialRef'), $item->bool('present'));
            } elseif ($item instanceof JsonObject) {
                $out[$key] = self::configuration($item);
            } elseif (is_array($item)) {
                $out[$key] = self::configurationList($item);
            } else {
                $out[$key] = $item;
            }
        }
        return $out;
    }
}
