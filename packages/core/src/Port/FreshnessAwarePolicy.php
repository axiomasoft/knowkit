<?php
declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\DecisionReceipt;

/** Implemented by access/egress policies that enforce external-owner freshness ceilings. */
interface FreshnessAwarePolicy
{
    public function maxAgeSeconds(): int;

    public function assertFresh(DecisionReceipt $receipt): void;
}
