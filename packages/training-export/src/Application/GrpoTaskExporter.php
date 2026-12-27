<?php

declare(strict_types=1);

namespace KnowKit\TrainingExport\Application;

use KnowKit\Domain\{DomainFailure, Outcome};
use KnowKit\Domain\Contract\Jcs;
use KnowKit\TrainingExport\Domain\TrainingTraceRecord;
use KnowKit\TrainingExport\Port\TraceExporter;
use KnowKit\TrainingExport\Rewards\{GroundingRewardVerifier, InvariantComplianceVerifier};

final readonly class GrpoTaskExporter implements TraceExporter
{
    /** @param list<array<string, mixed>> $extraVerifierSpecs */
    public function __construct(
        private array $extraVerifierSpecs = [],
    ) {
        foreach ($extraVerifierSpecs as $spec) {
            if (!is_string($spec['id'] ?? null) || $spec['id'] === '') {
                throw new \InvalidArgumentException('Each extra verifier spec requires a non-empty string id');
            }
            if (in_array($spec['id'], ['grounding', 'invariants'], true)) {
                throw new \InvalidArgumentException('Extra verifier spec cannot override built-in verifier: ' . $spec['id']);
            }
            Jcs::canonicalize($spec);
        }
    }

    /** @return array<string, mixed> */
    public function exportRecord(TrainingTraceRecord $trace): array
    {
        if ($trace->promptEnvelopeDigest === null) {
            throw new DomainFailure(Outcome::Incompatible, 'missing_prompt_envelope');
        }

        $disclosedEvidenceDigests = [];
        $fragments = $trace->evidenceSet->toWire()->get('fragments');
        if (is_array($fragments)) {
            foreach ($fragments as $fragment) {
                $digest = $fragment->get('fragmentDigest');
                if (is_string($digest)) {
                    $disclosedEvidenceDigests[] = $digest;
                }
            }
        }
        sort($disclosedEvidenceDigests, SORT_STRING);

        $lockedInvariants = $trace->lockedInvariants;
        ksort($lockedInvariants, SORT_STRING);

        $verifierSpecs = [
            [
                'hallucinationPenaltyPermille' => GroundingRewardVerifier::HALLUCINATION_PENALTY_PERMILLE,
                'id' => 'grounding',
                'passRewardPermille' => GroundingRewardVerifier::PASS_PERMILLE,
            ],
            [
                'id' => 'invariants',
                'passRewardPermille' => InvariantComplianceVerifier::PASS_PERMILLE,
                'violationPenaltyPermille' => InvariantComplianceVerifier::VIOLATION_PENALTY_PERMILLE,
            ],
            ...$this->extraVerifierSpecs,
        ];

        return [
            'disclosedEvidenceDigests' => $disclosedEvidenceDigests,
            'lockedInvariants' => $lockedInvariants,
            'promptEnvelopeDigest' => $trace->promptEnvelopeDigest->value,
            'traceId' => $trace->traceId->value,
            'verifierSpecs' => $verifierSpecs,
        ];
    }

    public function exportJsonlLine(TrainingTraceRecord $trace): string
    {
        return Jcs::canonicalize($this->exportRecord($trace));
    }
}
