<?php

declare(strict_types=1);

namespace KnowKit\Bridge\AgenTools\Qualification;

use Composer\InstalledVersions;
use KnowKit\Domain\Contract\Jcs;
use ReflectionClass;
use RuntimeException;

/**
 * Read-only installed surface probe. It performs no provider, database or network IO.
 *
 * @phpstan-import-type TypeDefinition from Surface
 * @phpstan-type SourcePin array{path: string, sha256: string}
 * @phpstan-type UpstreamDelivery array{
 *     status: string,
 *     mergedCommit?: mixed,
 *     packageVersion?: mixed,
 *     signatureDigest: string,
 *     schemaDigest: string,
 *     schemaManifest?: string,
 *     sourceFiles: list<SourcePin>,
 * }
 */
final class InstalledSeam
{
    /**
     * @return array{
     *     fixture: false,
     *     upstream_seam: 'installed-surface-qualified',
     *     runtimeQualified: false,
     *     owningTask: mixed,
     * }
     */
    public static function probe(string $root): array
    {
        $matrix = self::json($root . '/contracts/agentools/pin-matrix.json');
        /** @var UpstreamDelivery $delivery */
        $delivery = $matrix['upstreamDelivery'];
        if ($delivery['status'] !== 'merged' || !InstalledVersions::isInstalled('agentools/platform-chatom')) {
            throw new RuntimeException('unavailable: real merged+installed seam required; owner task KAT-EVIDENCE-CONTEXT-1 (Agentools)');
        }
        if (!is_string($delivery['mergedCommit'] ?? null)
            || InstalledVersions::getReference('agentools/platform-chatom') !== $delivery['mergedCommit']
            || InstalledVersions::getPrettyVersion('agentools/platform-chatom') !== ($delivery['packageVersion'] ?? null)) {
            throw new RuntimeException('unavailable: installed package pin differs from merged delivery');
        }
        $request = self::json($root . '/contracts/agentools/evidence-context/change-request.v1.json');
        $fixture = self::json($root . '/contracts/agentools/evidence-context/fixture.v1.json');
        /** @var array<class-string, TypeDefinition> $signatures */
        $signatures = $request['signatures'];
        self::assertDigest(value: $signatures, expected: $delivery['signatureDigest']);
        self::assertDigest(value: $fixture['signatures'], expected: $delivery['signatureDigest']);
        self::assertDigest(value: $fixture['schemas'], expected: $delivery['schemaDigest']);
        Surface::assertMatches($signatures);
        self::assertSources($delivery);
        self::assertInstalledOrigin(definitions: $signatures, delivery: $delivery);

        return ['fixture' => false, 'upstream_seam' => 'installed-surface-qualified',
            'runtimeQualified' => false, 'owningTask' => $request['id']];
    }

    /**
     * @param array<class-string, TypeDefinition> $definitions
     * @param UpstreamDelivery $delivery
     */
    private static function assertInstalledOrigin(array $definitions, array $delivery): void
    {
        $install = realpath(InstalledVersions::getInstallPath('agentools/platform-chatom') ?? '');
        if ($install === false) {
            throw new RuntimeException('unavailable: installed schema manifest missing');
        }
        $schemaManifest = $delivery['schemaManifest'] ?? '';
        $manifest = realpath($install . '/' . $schemaManifest);
        $pinned = array_column($delivery['sourceFiles'], 'path');
        if ($manifest === false || !is_file($manifest) || !str_starts_with($manifest, $install . DIRECTORY_SEPARATOR)
            || !in_array($schemaManifest, $pinned, true)) {
            throw new RuntimeException('unavailable: installed schema manifest missing');
        }
        self::assertDigest(value: self::json($manifest), expected: $delivery['schemaDigest']);
        foreach (array_keys($definitions) as $name) {
            if (!class_exists($name) && !interface_exists($name) && !enum_exists($name)) {
                throw new RuntimeException('unavailable: installed FQN/source pin mismatch');
            }
            $class = new ReflectionClass($name);
            $file = realpath($class->getFileName() ?: '');
            if ($class->getName() !== $name || $file === false || !str_starts_with($file, $install . DIRECTORY_SEPARATOR)
                || !in_array(substr($file, strlen($install) + 1), $pinned, true)) {
                throw new RuntimeException('unavailable: installed FQN/source pin mismatch');
            }
        }
    }

    /** @param UpstreamDelivery $delivery */
    private static function assertSources(array $delivery): void
    {
        $install = realpath(InstalledVersions::getInstallPath('agentools/platform-chatom') ?? '');
        if ($install === false || $delivery['sourceFiles'] === []) {
            throw new RuntimeException('unavailable: missing installed source/hash manifest');
        }
        foreach ($delivery['sourceFiles'] as $source) {
            $path = realpath($install . '/' . $source['path']);
            if ($path === false || !str_starts_with($path, $install . DIRECTORY_SEPARATOR)
                || !is_file($path) || hash_file('sha256', $path) !== $source['sha256']) {
                throw new RuntimeException('unavailable: installed source/hash mismatch');
            }
        }
    }

    private static function assertDigest(mixed $value, mixed $expected): void
    {
        $bytes = Jcs::canonicalizeJson(json_encode($value, JSON_THROW_ON_ERROR));
        if (!is_string($expected) || hash('sha256', $bytes) !== $expected) {
            throw new RuntimeException('unavailable: signature/schema digest mismatch');
        }
    }

    /** @return array<string, mixed> */
    private static function json(string $path): array
    {
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException('unavailable: missing contract file: ' . $path);
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($bytes, associative: true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
