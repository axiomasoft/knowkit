<?php

declare(strict_types=1);

namespace KnowKit\Answer\Port;

use KnowKit\Answer\Domain\AnswerRequest;
use KnowKit\Answer\Domain\GroundingEvidence;
use KnowKit\Answer\Domain\ResolvedModelBinding;
use KnowKit\ContextCompilers\Domain\CompiledContextEnvelope;

/** Optional seam supplying a prompt-cache CompiledContextEnvelope for grounded answering. */
interface ContextEnvelopeProvider
{
    public function envelopeFor(
        AnswerRequest $request,
        ResolvedModelBinding $binding,
        GroundingEvidence $evidence,
    ): ?CompiledContextEnvelope;
}
