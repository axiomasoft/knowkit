<?php

declare(strict_types=1);

namespace KnowKit\Domain;

/**
 * Bounded configurability for CanonicalBuffer preload limits and pruned-subspan projection.
 */
final readonly class DisclosureBufferConfig
{
    public const DEFAULT_MAX_PRELOAD_BYTES = 8388608;
    public const HARD_MAX_PRELOAD_BYTES = 67108864;
    public const DEFAULT_MAX_DERIVED_ARTIFACT_BYTES = 262144;
    public const HARD_MAX_DERIVED_ARTIFACT_BYTES = 16777216;
    public const DEFAULT_PRUNED_JOINER = ' … ';

    public function __construct(
        public int $maxPreloadBytes = self::DEFAULT_MAX_PRELOAD_BYTES,
        public int $maxDerivedArtifactBytes = self::DEFAULT_MAX_DERIVED_ARTIFACT_BYTES,
        public string $prunedJoiner = self::DEFAULT_PRUNED_JOINER,
        public bool $strictAtomRejection = false,
    ) {
        if ($maxPreloadBytes < 1 || $maxPreloadBytes > self::HARD_MAX_PRELOAD_BYTES) {
            throw new \InvalidArgumentException(
                'maxPreloadBytes must be between 1 and ' . self::HARD_MAX_PRELOAD_BYTES,
            );
        }
        if ($maxDerivedArtifactBytes < 1 || $maxDerivedArtifactBytes > self::HARD_MAX_DERIVED_ARTIFACT_BYTES) {
            throw new \InvalidArgumentException(
                'maxDerivedArtifactBytes must be between 1 and ' . self::HARD_MAX_DERIVED_ARTIFACT_BYTES,
            );
        }
        if ($maxDerivedArtifactBytes > $maxPreloadBytes) {
            throw new \InvalidArgumentException('maxDerivedArtifactBytes cannot exceed maxPreloadBytes');
        }
        if (
            strlen($prunedJoiner) > 64
            || !mb_check_encoding($prunedJoiner, 'UTF-8')
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $prunedJoiner) === 1
        ) {
            throw new \InvalidArgumentException('prunedJoiner must be bounded UTF-8 without control bytes');
        }
    }
}
