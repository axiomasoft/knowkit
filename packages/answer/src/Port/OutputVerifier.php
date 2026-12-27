<?php

declare(strict_types=1);

namespace KnowKit\Answer\Port;

use KnowKit\Answer\Domain\AnsweredContent;
use KnowKit\Answer\Domain\AnswerRequest;
use KnowKit\Answer\Domain\GroundingEvidence;
use KnowKit\Answer\Domain\RefusalReason;

/**
 * Optional post-citation output verifier executed strictly AFTER CitationValidator.
 * Returning a RefusalReason refuses the answer; returning null accepts it.
 * Can only tighten or refuse an already citation-verified answer, never weaken provenance.
 */
interface OutputVerifier
{
    public function verify(
        AnswerRequest $request,
        GroundingEvidence $evidence,
        AnsweredContent $content,
    ): ?RefusalReason;
}
