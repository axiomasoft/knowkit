<?php

declare(strict_types=1);

namespace KnowKit\Port;

use KnowKit\Domain\IrDocument;
use KnowKit\Domain\ManifestCandidate;
use KnowKit\Domain\SelectionInventory;
use KnowKit\Domain\SnapshotRef;

/** On-demand canonical verification; materializes and span-verifies SelectionUnits lazily per accessed chunk. */
interface LazySelectionInventoryBuilder extends SelectionInventoryBuilder
{
    /** @param array<string, IrDocument> $documents */
    public function buildLazy(SnapshotRef $snapshot, ManifestCandidate $manifest, array $documents): SelectionInventory;
}
