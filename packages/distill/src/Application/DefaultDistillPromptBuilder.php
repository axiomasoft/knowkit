<?php

declare(strict_types=1);

namespace KnowKit\Distill\Application;

use KnowKit\Distill\Domain\{DistillJobKinds, DistillProfile};
use KnowKit\Distill\Port\DistillPromptBuilder;
use KnowKit\Domain\Contract\{Jcs, JsonObject};
use KnowKit\Domain\{DocumentRevisionRef, JobType};

/** Default JCS prompt builder preserving exact canonical payloads for R1 and R2 distillers. */
final readonly class DefaultDistillPromptBuilder implements DistillPromptBuilder
{
    /** @param list<JsonObject> $maskedBlocks */
    public function build(
        JobType $jobType,
        DistillProfile $profile,
        DocumentRevisionRef $revisionRef,
        array $maskedBlocks,
    ): string {
        $fields = match ($jobType->value) {
            DistillJobKinds::DISTILL_R1_DIGEST => [
                'job' => DistillJobKinds::DISTILL_R1_DIGEST,
                'blocks' => $maskedBlocks,
            ],
            DistillJobKinds::DISTILL_R2_PROPOSITIONS => [
                'job' => DistillJobKinds::DISTILL_R2_PROPOSITIONS,
                'contextHeaderTokens' => '15-25',
                'blocks' => $maskedBlocks,
            ],
            default => [
                'job' => $jobType->value,
                'blocks' => $maskedBlocks,
            ],
        };

        return Jcs::canonicalize(new JsonObject($fields));
    }
}
