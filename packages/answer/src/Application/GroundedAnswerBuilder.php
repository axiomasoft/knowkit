<?php

declare(strict_types=1);

namespace KnowKit\Answer\Application;

use KnowKit\Answer\Domain\PromptTemplate;
use KnowKit\Answer\Port\AnswerBudget;
use KnowKit\Answer\Port\ContextEnvelopeProvider;
use KnowKit\Answer\Port\InvocationAuthorization;
use KnowKit\Answer\Port\InvocationLedger;
use KnowKit\Answer\Port\InvocationPayloads;
use KnowKit\Answer\Port\ModelBindingResolver;
use KnowKit\Answer\Port\ModelTransport;
use KnowKit\Answer\Port\OutputVerifier;
use KnowKit\Answer\Port\WireRequestEncoder;
use KnowKit\Answer\Profile\ProfileMode;
use KnowKit\Domain\Contract\ContractValidator;
use KnowKit\Port\Clock;
use KnowKit\Port\Tokenizer;

/** Fluent single-use assembler for GroundedAnswerService (do not share builder instances across tenants). */
final class GroundedAnswerBuilder
{
    private ?InvocationLedger $ledger = null;
    private ?InvocationPayloads $payloads = null;
    private ?ModelBindingResolver $bindings = null;
    private ?GroundingEvidenceReader $evidence = null;
    private ?InvocationAuthorization $authorization = null;
    private ?CurrentModelEgress $egress = null;
    private ?AnswerBudget $budget = null;
    private ?ModelTransport $transport = null;
    private ?ContractValidator $validator = null;
    private ?Clock $clock = null;
    private ?Tokenizer $tokenizer = null;
    private ?PromptTemplate $promptTemplate = null;
    private ?WireRequestEncoder $requestEncoder = null;
    private ?ContextEnvelopeProvider $envelopeProvider = null;
    private ?OutputVerifier $outputVerifier = null;
    private ProfileMode $mode = ProfileMode::Production;
    private int $retentionSeconds = 86400;
    private int $egressLeadSeconds = 5;

    public static function create(): self
    {
        return new self();
    }

    public function withLedger(InvocationLedger $ledger): self
    {
        $this->ledger = $ledger;
        return $this;
    }

    public function withPayloads(InvocationPayloads $payloads): self
    {
        $this->payloads = $payloads;
        return $this;
    }

    public function withBindings(ModelBindingResolver $bindings): self
    {
        $this->bindings = $bindings;
        return $this;
    }

    public function withEvidenceReader(GroundingEvidenceReader $evidence): self
    {
        $this->evidence = $evidence;
        return $this;
    }

    public function withAuthorization(InvocationAuthorization $authorization): self
    {
        $this->authorization = $authorization;
        return $this;
    }

    public function withEgress(CurrentModelEgress $egress): self
    {
        $this->egress = $egress;
        return $this;
    }

    public function withBudget(AnswerBudget $budget): self
    {
        $this->budget = $budget;
        return $this;
    }

    public function withTransport(ModelTransport $transport): self
    {
        $this->transport = $transport;
        return $this;
    }

    public function withValidator(ContractValidator $validator): self
    {
        $this->validator = $validator;
        return $this;
    }

    public function withClock(Clock $clock): self
    {
        $this->clock = $clock;
        return $this;
    }

    public function withTokenizer(?Tokenizer $tokenizer): self
    {
        $this->tokenizer = $tokenizer;
        return $this;
    }

    public function withPromptTemplate(?PromptTemplate $promptTemplate): self
    {
        $this->promptTemplate = $promptTemplate;
        return $this;
    }

    public function withRequestEncoder(?WireRequestEncoder $encoder): self
    {
        $this->requestEncoder = $encoder;
        return $this;
    }

    public function withContextEnvelopeProvider(?ContextEnvelopeProvider $provider): self
    {
        $this->envelopeProvider = $provider;
        return $this;
    }

    public function withOutputVerifier(?OutputVerifier $verifier): self
    {
        $this->outputVerifier = $verifier;
        return $this;
    }

    public function withEgressLeadSeconds(int $seconds): self
    {
        if ($seconds < 1 || $seconds > 300) {
            throw new \InvalidArgumentException('egressLeadSeconds must be between 1 and 300');
        }
        $this->egressLeadSeconds = $seconds;
        return $this;
    }

    public function withMode(ProfileMode $mode): self
    {
        $this->mode = $mode;
        return $this;
    }

    public function withRetentionSeconds(int $seconds): self
    {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('Observation retention required');
        }
        $this->retentionSeconds = $seconds;
        return $this;
    }

    public function build(): GroundedAnswerService
    {
        $ledger = $this->ledger ?? throw new \LogicException('InvocationLedger required');
        $payloads = $this->payloads ?? throw new \LogicException('InvocationPayloads required');
        $bindings = $this->bindings ?? throw new \LogicException('ModelBindingResolver required');
        $evidence = $this->evidence ?? throw new \LogicException('GroundingEvidenceReader required');
        $authorization = $this->authorization ?? throw new \LogicException('InvocationAuthorization required');
        $egress = $this->egress ?? throw new \LogicException('CurrentModelEgress required');
        $budget = $this->budget ?? throw new \LogicException('AnswerBudget required');
        $transport = $this->transport ?? throw new \LogicException('ModelTransport required');
        $validator = $this->validator ?? throw new \LogicException('ContractValidator required');
        $clock = $this->clock ?? throw new \LogicException('Clock required');

        return new GroundedAnswerService(
            new InvocationAdmission($ledger, $bindings),
            $ledger,
            new InvocationReplay($ledger, $payloads, $authorization, $validator),
            $evidence,
            new GroundingPromptComposer($this->tokenizer, $this->promptTemplate, $this->requestEncoder),
            $authorization,
            $egress,
            $budget,
            $transport,
            new AnswerOutcomeMapper(new CitationValidator($validator), $this->tokenizer, $this->outputVerifier),
            new AnswerSettlement($payloads, $budget, $clock, $this->retentionSeconds),
            $clock,
            $this->mode,
            $this->envelopeProvider,
            $this->egressLeadSeconds,
        );
    }
}
