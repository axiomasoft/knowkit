<?php

declare(strict_types=1);

namespace KnowKit\Domain;

/**
 * Deterministic rank fusion weights and RRF constant using integer-only basis points (10000 = 1.0x).
 */
final readonly class FusionPolicy
{
    public function __construct(
        public int $rrfK = 60,
        public int $lexicalWeightBps = 10000,
        public int $vectorWeightBps = 10000,
    ) {
        if ($rrfK < 1 || $rrfK > 100000) {
            throw new \InvalidArgumentException('rrfK must be between 1 and 100000');
        }
        if ($lexicalWeightBps < 1 || $lexicalWeightBps > 10000) {
            throw new \InvalidArgumentException('lexicalWeightBps must be between 1 and 10000');
        }
        if ($vectorWeightBps < 1 || $vectorWeightBps > 10000) {
            throw new \InvalidArgumentException('vectorWeightBps must be between 1 and 10000');
        }
    }
}
