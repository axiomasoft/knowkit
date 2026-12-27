<?php

declare(strict_types=1);

namespace KnowKit\Distill\Port;

use KnowKit\Distill\Domain\DistillProfile;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\{DocumentRevisionRef, JobType};

/**
 * Builds canonical outbound prompt bytes for distillation jobs from masked IR blocks.
 *
 * Callers always pass blocks whose protected atoms have already been substituted with
 * collision-free @@KK_ATOM_*@@ placeholders; post-distillation AtomicSpanGuard verification
 * remains unconditional regardless of prompt builder customization.
 */
interface DistillPromptBuilder
{
    /**
     * @param list<JsonObject> $maskedBlocks Each block is {blockId, kind, text} with protected atoms masked.
     */
    public function build(
        JobType $jobType,
        DistillProfile $profile,
        DocumentRevisionRef $revisionRef,
        array $maskedBlocks,
    ): string;
}
