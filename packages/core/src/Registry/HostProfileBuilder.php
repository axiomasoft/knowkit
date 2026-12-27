<?php
declare(strict_types=1);

namespace KnowKit\Registry;

use KnowKit\Domain\{AdapterId, AdapterKind, Capability, CredentialRef, Fingerprint, Sha256, TokenizerIdentity};
use KnowKit\Domain\Contract\{ContractValidator, JsonObject};

/** Fluent builder for validated HostProfile instances without hand-authoring JSON documents. */
final class HostProfileBuilder
{
    /** @var array<string, JsonObject> */
    private array $bindings = [];

    /** @var array<string, JsonObject> */
    private array $parserProfiles = [];

    /** @var array<string, JsonObject> */
    private array $searchProfiles = [];

    private string $coverageVersion = '1';
    private string $coverageState = 'complete';
    private int $maxBytes = 8192;
    private int $maxFragments = 8;
    private int $maxAssets = 0;
    private ?int $maxTokens = null;
    private ?JsonObject $tokenizer = null;
    private ?JsonObject $externalOwnerContract = null;

    public function __construct(
        private readonly string $id,
        private readonly string $version = '1',
    ) {
    }

    public static function fromProfile(HostProfile $profile): self
    {
        return $profile->toBuilder();
    }

    /** @internal */
    public static function fromDocument(JsonObject $document): self
    {
        $builder = new self($document->string('id'), $document->string('version'));

        foreach ($document->object('adapterBindings') as $port => $binding) {
            if (!$binding instanceof JsonObject) {
                continue;
            }
            $kind = AdapterKind::from((string) $port);
            $builder->bind(
                $kind,
                new AdapterId($binding->string('adapterId')),
                $binding->object('config')->members(),
                $binding->stringList('capabilities'),
                $binding->stringList('featureClaims'),
            );
        }

        foreach ($document->object('parserProfiles') as $name => $entry) {
            if ($entry instanceof JsonObject) {
                $builder->parserProfile(
                    (string) $name,
                    $entry->string('version'),
                    new Fingerprint($entry->string('signature')),
                );
            }
        }

        foreach ($document->object('searchProfiles') as $name => $entry) {
            if ($entry instanceof JsonObject) {
                $builder->searchProfile(
                    (string) $name,
                    $entry->string('version'),
                    new Fingerprint($entry->string('signature')),
                );
            }
        }

        $coverage = $document->object('coveragePolicy');
        $builder->coveragePolicy($coverage->string('version'), $coverage->string('state'));

        $quotas = $document->object('quotas');
        $maxTokens = $quotas->get('maxTokens');
        $builder->quotas(
            $quotas->int('maxBytes'),
            $quotas->int('maxFragments'),
            $quotas->int('maxAssets'),
            is_int($maxTokens) ? $maxTokens : null,
        );

        $tokenizer = $document->get('tokenizer');
        if ($tokenizer instanceof JsonObject) {
            $builder->tokenizer(new TokenizerIdentity(
                new AdapterId($tokenizer->string('tokenizerId')),
                $tokenizer->string('tokenizerVersion'),
                new Sha256($tokenizer->string('vocabularyDigest')),
            ));
        }

        $externalOwner = $document->get('externalOwnerContract');
        if ($externalOwner instanceof JsonObject) {
            $builder->externalOwnerContract(
                $externalOwner->string('id'),
                $externalOwner->string('version'),
                $externalOwner->int('maxAgeSeconds'),
            );
        }

        return $builder;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<Capability|string> $capabilities
     * @param list<string> $featureClaims
     */
    public function bind(
        AdapterKind $kind,
        AdapterId $adapterId,
        array $config = [],
        array $capabilities = [],
        array $featureClaims = [],
    ): self {
        $capStrings = [];
        foreach ($capabilities as $capability) {
            $capStrings[] = $capability instanceof Capability ? $capability->value : $capability;
        }
        $this->bindings[$kind->value] = new JsonObject([
            'adapterId' => $adapterId->value,
            'config' => new JsonObject(self::normalizeMap($config)),
            'capabilities' => $capStrings,
            'featureClaims' => $featureClaims,
        ]);

        return $this;
    }

    /**
     * @param array<array-key, mixed> $map
     * @return array<string, mixed>
     */
    private static function normalizeMap(array $map): array
    {
        $out = [];
        foreach ($map as $key => $value) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException('Config object keys must be strings');
            }
            $out[$key] = self::normalizeValue($value);
        }

        return $out;
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return $value;
        }
        if ($value instanceof CredentialRef) {
            return new JsonObject([
                'credentialRef' => $value->handle,
                'present' => $value->present,
            ]);
        }
        if ($value instanceof JsonObject) {
            return new JsonObject(self::normalizeMap($value->members()));
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map(self::normalizeValue(...), $value);
            }
            return new JsonObject(self::normalizeMap($value));
        }

        throw new \InvalidArgumentException('Unsupported HostProfile config value type');
    }

    public function parserProfile(string $name, string $version, Fingerprint $signature): self
    {
        $this->parserProfiles[$name] = new JsonObject([
            'version' => $version,
            'signature' => $signature->value,
        ]);

        return $this;
    }

    public function searchProfile(string $name, string $version, Fingerprint $signature): self
    {
        $this->searchProfiles[$name] = new JsonObject([
            'version' => $version,
            'signature' => $signature->value,
        ]);

        return $this;
    }

    public function coveragePolicy(string $version, string $state): self
    {
        $this->coverageVersion = $version;
        $this->coverageState = $state;

        return $this;
    }

    public function quotas(int $maxBytes, int $maxFragments, int $maxAssets = 0, ?int $maxTokens = null): self
    {
        $this->maxBytes = $maxBytes;
        $this->maxFragments = $maxFragments;
        $this->maxAssets = $maxAssets;
        $this->maxTokens = $maxTokens;

        return $this;
    }

    public function tokenizer(TokenizerIdentity $identity): self
    {
        $this->tokenizer = new JsonObject([
            'tokenizerId' => $identity->id->value,
            'tokenizerVersion' => $identity->version,
            'vocabularyDigest' => $identity->vocabularyDigest->value,
        ]);

        return $this;
    }

    public function externalOwnerContract(string $id, string $version, int $maxAgeSeconds): self
    {
        $this->externalOwnerContract = new JsonObject([
            'id' => $id,
            'version' => $version,
            'maxAgeSeconds' => $maxAgeSeconds,
        ]);

        return $this;
    }

    public function toJsonObject(): JsonObject
    {
        $quotas = [
            'maxBytes' => $this->maxBytes,
            'maxFragments' => $this->maxFragments,
            'maxAssets' => $this->maxAssets,
        ];
        if ($this->maxTokens !== null) {
            $quotas['maxTokens'] = $this->maxTokens;
        }
        $members = [
            'schemaVersion' => 'host-profile:1',
            'id' => $this->id,
            'version' => $this->version,
            'adapterBindings' => new JsonObject($this->bindings),
            'parserProfiles' => new JsonObject($this->parserProfiles),
            'searchProfiles' => new JsonObject($this->searchProfiles),
            'coveragePolicy' => new JsonObject([
                'version' => $this->coverageVersion,
                'state' => $this->coverageState,
            ]),
            'quotas' => new JsonObject($quotas),
        ];
        if ($this->tokenizer !== null) {
            $members['tokenizer'] = $this->tokenizer;
        }
        if ($this->externalOwnerContract !== null) {
            $members['externalOwnerContract'] = $this->externalOwnerContract;
        }

        return new JsonObject($members);
    }

    public function build(AdapterRegistry $registry, ?ContractValidator $validator = null): HostProfile
    {
        return new HostProfile($this->toJsonObject(), $registry, $validator);
    }
}
