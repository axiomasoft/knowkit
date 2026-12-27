<?php

declare(strict_types=1);

namespace KnowKit\Adapter\Lexical;

use KnowKit\Domain\Contract\ContractValidator;
use KnowKit\Domain\Contract\HashDomain;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Outcome;

/** @internal Bounded 16-entry LRU of immutable schema-validation results; never an authorization or search-result cache. */
final class SealedManifest
{
    private const CAPACITY = 16;

    /** @var array<string, JsonObject> */
    private array $cache = [];

    public function load(string $bytes, string $expectedDigest, ContractValidator $validator): JsonObject
    {
        $key = $expectedDigest . ':' . hash('sha256', $bytes);
        if (isset($this->cache[$key])) {
            $value = $this->cache[$key];
            unset($this->cache[$key]);
            $this->cache[$key] = $value;
            return $value;
        }
        $wire = $validator->decodeValid(bytes: $bytes, schemaId: 'urn:knowkit:schema:index-manifest:1.0');
        if (!hash_equals($expectedDigest, HashDomain::IndexManifest->digest($wire))) {
            throw new DomainFailure(Outcome::Incompatible, 'manifest_mismatch');
        }
        if (count($this->cache) >= self::CAPACITY) {
            $oldest = array_key_first($this->cache);
            unset($this->cache[$oldest]);
        }
        $this->cache[$key] = $wire;

        return $wire;
    }
}
