<?php
declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\{EffectiveProfile, Fingerprint, Query, QueryBinding, SelectionLimits};

/** Strategy port for query binding and optional non-destructive normalization. */
interface QueryNormalizer
{
    public function bind(
        Query $query,
        EffectiveProfile $profile,
        SelectionLimits $limits,
        ?Fingerprint $space = null,
        ?string $rewrite = null,
        string $revision = 'whitespace:1',
    ): QueryBinding;
}
