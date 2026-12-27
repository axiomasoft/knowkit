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

    /**
     * @var array<string, array{
     *     manifest: JsonObject,
     *     membersBySourceVersion: array<string, list<JsonObject>>,
     *     profileParserJcs: string,
     *     profileChunkerJcs: string,
     * }>
     */
    private array $cache = [];

    public function isEmpty(): bool
    {
        return $this->cache === [];
    }

    /**
     * Look up an already-verified immutable manifest by (expectedDigest, rawBytesSha256).
     *
     * @return array{
     *     manifest: JsonObject,
     *     membersBySourceVersion: array<string, list<JsonObject>>,
     *     profileParserJcs: string,
     *     profileChunkerJcs: string,
     * }|null
     */
    public function getVerified(string $expectedDigest, string $rawSha256): ?array
    {
        $key = $expectedDigest . ':' . $rawSha256;
        if (!isset($this->cache[$key])) {
            return null;
        }
        $value = $this->cache[$key];
        unset($this->cache[$key]);
        $this->cache[$key] = $value;
        return $value;
    }

    /**
     * @return array{
     *     manifest: JsonObject,
     *     membersBySourceVersion: array<string, list<JsonObject>>,
     *     profileParserJcs: string,
     *     profileChunkerJcs: string,
     * }
     */
    public function loadIndexed(string $bytes, string $expectedDigest, ContractValidator $validator, ?string $rawDigest = null): array
    {
        $rawSha256 = $rawDigest ?? hash('sha256', $bytes);
        $cached = $this->getVerified($expectedDigest, $rawSha256);
        if ($cached !== null) {
            return $cached;
        }
        $wire = $validator->decodeValid(bytes: $bytes, schemaId: 'urn:knowkit:schema:index-manifest:1.0');
        if (!hash_equals($expectedDigest, HashDomain::IndexManifest->digest($wire))) {
            throw new DomainFailure(Outcome::Incompatible, 'manifest_mismatch');
        }
        $bySourceVersion = [];
        /** @var list<JsonObject> $members */
        $members = $wire->get('members');
        foreach ($members as $member) {
            /** @var string $svId */
            $svId = $member->get('sourceVersionId');
            $bySourceVersion[$svId][] = $member;
        }
        /** @var JsonObject $profile */
        $profile = $wire->get('profile');
        $entry = [
            'manifest' => $wire,
            'membersBySourceVersion' => $bySourceVersion,
            'profileParserJcs' => \KnowKit\Domain\Contract\Jcs::canonicalize($profile->get('parserSignature')),
            'profileChunkerJcs' => \KnowKit\Domain\Contract\Jcs::canonicalize($profile->get('chunkerSignature')),
        ];
        if (count($this->cache) >= self::CAPACITY) {
            $oldest = array_key_first($this->cache);
            unset($this->cache[$oldest]);
        }
        $this->cache[$expectedDigest . ':' . $rawSha256] = $entry;

        return $entry;
    }

    public function load(string $bytes, string $expectedDigest, ContractValidator $validator): JsonObject
    {
        return $this->loadIndexed($bytes, $expectedDigest, $validator)['manifest'];
    }
}
