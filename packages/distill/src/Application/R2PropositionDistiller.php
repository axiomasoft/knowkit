<?php

declare(strict_types=1);

namespace KnowKit\Distill\Application;

use KnowKit\Application\Access\{AccessContext, PolicyChecks};
use KnowKit\Application\Artifacts\AtomicSpanGuard;
use KnowKit\Distill\Domain\{DistillJobKinds, DistillProfile, DistillRequest};
use KnowKit\Distill\Port\DistillModelTransport;
use KnowKit\Domain\Artifacts\{PropositionItem, PropositionSetArtifact};
use KnowKit\Domain\Contract\{ContractValidator, Jcs, JsonObject};
use KnowKit\Domain\{DocumentRevisionRef, DomainFailure, IrDocument, LocalId, Outcome, ResourceRef, Scope};

/** Distills R2 atomic propositions with a 15-25 token context header and exact R3 TextLocator bindings. */
final readonly class R2PropositionDistiller
{
    private GatedDistillGateway $gateway;

    public function __construct(
        PolicyChecks $policy,
        ContractValidator $validator,
        DistillModelTransport $transport,
        private AtomicSpanGuard $guard = new AtomicSpanGuard(),
    ) {
        $this->gateway = new GatedDistillGateway($policy, $validator, $transport);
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

        $promptPayload = new JsonObject([
            'job' => DistillJobKinds::DISTILL_R2_PROPOSITIONS,
            'contextHeaderTokens' => '15-25',
            'blocks' => $masked['maskedBlocks'],
        ]);
        $request = new DistillRequest(
            DistillJobKinds::r2Propositions(),
            $profile,
            $revisionRef,
            Jcs::canonicalize($promptPayload),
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
        );

        $artifact = new PropositionSetArtifact(
            documentRevisionRef: $revisionRef,
            propositions: $items,
        );
        $this->guard->assertPreserved($ir, $artifact);

        return $artifact;
    }
}
