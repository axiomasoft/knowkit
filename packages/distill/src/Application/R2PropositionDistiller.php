<?php

declare(strict_types=1);

namespace KnowKit\Distill\Application;

use KnowKit\Application\Access\{AccessContext, PolicyChecks};
use KnowKit\Application\Artifacts\AtomicSpanGuard;
use KnowKit\Distill\Domain\{DistillJobKinds, DistillProfile, DistillRequest};
use KnowKit\Distill\Port\{DistillModelTransport, DistillPromptBuilder};
use KnowKit\Domain\Artifacts\{PropositionItem, PropositionSetArtifact};
use KnowKit\Domain\Contract\{ContractValidator, JsonObject};
use KnowKit\Domain\{DocumentRevisionRef, DomainFailure, IrDocument, LocalId, Outcome, ResourceRef, Scope};
use KnowKit\Port\AtomVerifier;

/** Distills R2 atomic propositions with a 15-25 token context header and exact R3 TextLocator bindings. */
final readonly class R2PropositionDistiller
{
    public const SMALL_DOCUMENT_FLOOR_BYTES = AtomMaskingCodec::SMALL_DOCUMENT_FLOOR_BYTES;

    private GatedDistillGateway $gateway;

    private DistillPromptBuilder $promptBuilder;

    public function __construct(
        PolicyChecks $policy,
        ContractValidator $validator,
        DistillModelTransport $transport,
        private AtomicSpanGuard $guard = new AtomicSpanGuard(),
        private ?AtomVerifier $atomVerifier = null,
        private int $smallDocumentFloorBytes = self::SMALL_DOCUMENT_FLOOR_BYTES,
        ?DistillPromptBuilder $promptBuilder = null,
    ) {
        if ($smallDocumentFloorBytes < 0 || $smallDocumentFloorBytes > AtomMaskingCodec::MAX_SMALL_DOCUMENT_FLOOR_BYTES) {
            throw new \InvalidArgumentException('smallDocumentFloorBytes must be 0..' . AtomMaskingCodec::MAX_SMALL_DOCUMENT_FLOOR_BYTES);
        }
        $this->gateway = new GatedDistillGateway($policy, $validator, $transport);
        $this->promptBuilder = $promptBuilder ?? new DefaultDistillPromptBuilder();
    }

    /**
     * @param \Closure(Scope, \KnowKit\Domain\EgressRequest): JsonObject $currentBinding
     * @param list<ResourceRef> $collections
     */
    public function distill(
        AccessContext $context,
        IrDocument $ir,
        DocumentRevisionRef $revisionRef,
        DistillProfile $profile,
        \Closure $currentBinding,
        array $collections = [],
    ): PropositionSetArtifact {
        $atoms = $this->guard->extractRequiredAtoms($ir);
        $extracted = DistillationOrchestrator::extractIrBlocks($ir);
        $masked = AtomMaskingCodec::maskBlocks($revisionRef, $atoms, $extracted);

        $jobType = DistillJobKinds::r2Propositions();
        $request = new DistillRequest(
            $jobType,
            $profile,
            $revisionRef,
            $this->promptBuilder->build($jobType, $profile, $revisionRef, $masked['maskedBlocks']),
        );

        $decoded = $this->gateway->transmitJsonObject(
            $context,
            $request,
            $currentBinding,
            'invalid_r2_propositions_output',
            $collections,
        );
        if (!is_array($decoded->get('propositions'))) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_r2_propositions_output');
        }

        $rawProps = $decoded->get('propositions');
        $combinedStatements = [];
        foreach ($rawProps as $prop) {
            if (!$prop instanceof JsonObject
                || !is_string($prop->get('propositionId'))
                || !is_string($prop->get('statement'))
                || !is_array($prop->get('blockIds'))) {
                throw new DomainFailure(Outcome::Incompatible, 'invalid_r2_propositions_output');
            }
            $combinedStatements[] = $prop->get('statement');
        }
        AtomMaskingCodec::assertExactMarkers($masked['nonce'], $masked['indexedAtoms'], implode("\n", $combinedStatements));

        $items = [];
        $nonAtomOutputBytes = 0;
        foreach ($rawProps as $prop) {
            /** @var JsonObject $prop */
            $restored = AtomMaskingCodec::restoreMarkers((string) $prop->get('statement'), $masked['indexedAtoms']);
            $atomBytes = 0;
            foreach ($restored['atoms'] as $atom) {
                $atomBytes += strlen($atom->content);
            }
            $nonAtomOutputBytes += max(0, strlen($restored['text']) - $atomBytes);
            $locators = [];
            foreach ($prop->get('blockIds') as $blockId) {
                if (!is_string($blockId) || !isset($masked['blockLocators'][$blockId])) {
                    throw new DomainFailure(Outcome::Incompatible, 'invalid_r2_propositions_output');
                }
                foreach ($masked['blockLocators'][$blockId] as $locator) {
                    $locators[] = $locator;
                }
            }
            $items[] = new PropositionItem(
                propositionId: new LocalId((string) $prop->get('propositionId')),
                statement: $restored['text'],
                verbatimAtoms: $restored['atoms'],
                supportingSpans: $locators,
            );
        }

        AtomMaskingCodec::assertWithinRatioCeiling(
            $nonAtomOutputBytes,
            $masked['sourceProseBytes'],
            $profile->r2MaxRatioBps,
            $this->smallDocumentFloorBytes,
        );

        $artifact = new PropositionSetArtifact(
            documentRevisionRef: $revisionRef,
            propositions: $items,
        );
        $this->guard->assertPreserved($ir, $artifact, $this->atomVerifier);

        return $artifact;
    }
}
