<?php

declare(strict_types=1);

namespace KnowKit\Distill\Application;

use KnowKit\Application\Access\{AccessContext, PolicyChecks};
use KnowKit\Application\Artifacts\AtomicSpanGuard;
use KnowKit\Distill\Domain\{DistillJobKinds, DistillProfile, DistillRequest};
use KnowKit\Distill\Port\DistillModelTransport;
use KnowKit\Domain\Artifacts\{DigestArtifact, DigestBlock, ProtectedAtom};
use KnowKit\Domain\Contract\{ContractValidator, Jcs, JsonObject};
use KnowKit\Domain\{DocumentRevisionRef, DomainFailure, IrDocument, LocalId, Outcome, ResourceRef, Scope};

/**
 * Distills R1 digest while protecting formula/code/table/atomic spans with collision-free
 * @@KK_ATOM_<nonce>_<index>@@ placeholders and verifying byte-exact preservation via AtomicSpanGuard.
 */
final readonly class R1DigestDistiller
{
    public const SMALL_DOCUMENT_FLOOR_BYTES = AtomMaskingCodec::SMALL_DOCUMENT_FLOOR_BYTES;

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
    ): DigestArtifact {
        $atoms = $this->guard->extractRequiredAtoms($ir);
        $extracted = DistillationOrchestrator::extractIrBlocks($ir);
        $masked = AtomMaskingCodec::maskBlocks($revisionRef, $atoms, $extracted);

        $promptPayload = new JsonObject([
            'job' => DistillJobKinds::DISTILL_R1_DIGEST,
            'blocks' => $masked['maskedBlocks'],
        ]);
        $request = new DistillRequest(
            DistillJobKinds::r1Digest(),
            $profile,
            $revisionRef,
            Jcs::canonicalize($promptPayload),
        );

        $decoded = $this->gateway->transmitJsonObject(
            $context,
            $request,
            $currentBinding,
            'invalid_r1_digest_output',
            $collections,
        );
        if (!is_array($decoded->get('blocks'))) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_r1_digest_output');
        }

        $rawBlocks = $decoded->get('blocks');
        $combinedTexts = [];
        foreach ($rawBlocks as $rawBlock) {
            if (!$rawBlock instanceof JsonObject || !is_string($rawBlock->get('blockId')) || !is_string($rawBlock->get('text'))) {
                throw new DomainFailure(Outcome::Incompatible, 'invalid_r1_digest_output');
            }
            $combinedTexts[] = $rawBlock->get('text');
        }
        AtomMaskingCodec::assertExactMarkers($masked['nonce'], $masked['indexedAtoms'], implode("\n", $combinedTexts));

        $digestBlocks = [];
        $nonAtomOutputBytes = 0;
        foreach ($rawBlocks as $rawBlock) {
            /** @var JsonObject $rawBlock */
            $blockId = (string) $rawBlock->get('blockId');
            $restored = AtomMaskingCodec::restoreMarkers((string) $rawBlock->get('text'), $masked['indexedAtoms']);
            $atomBytes = 0;
            foreach ($restored['atoms'] as $atom) {
                $atomBytes += strlen($atom->content);
            }
            $nonAtomOutputBytes += max(0, strlen($restored['text']) - $atomBytes);
            $digestBlocks[] = new DigestBlock(
                blockId: new LocalId($blockId),
                text: $restored['text'],
                verbatimAtoms: $restored['atoms'],
                supportingSpans: $masked['blockLocators'][$blockId] ?? [],
            );
        }

        AtomMaskingCodec::assertWithinRatioCeiling(
            $nonAtomOutputBytes,
            $masked['sourceProseBytes'],
            $profile->r1MaxRatioBps,
        );

        $artifact = new DigestArtifact(
            documentRevisionRef: $revisionRef,
            blocks: $digestBlocks,
        );
        $this->guard->assertPreserved($ir, $artifact);

        return $artifact;
    }

    /** @param list<ProtectedAtom> $atoms */
    public static function selectCollisionFreeNonce(
        DocumentRevisionRef $revisionRef,
        array $atoms,
        string $corpusText,
    ): string {
        return AtomMaskingCodec::selectCollisionFreeNonce($revisionRef, $atoms, $corpusText);
    }

    public static function markerFor(string $nonce, int $index): string
    {
        return AtomMaskingCodec::markerFor($nonce, $index);
    }

    /** @param list<array{marker: string, atom: ProtectedAtom}> $indexedAtoms */
    public static function assertExactMarkers(string $nonce, array $indexedAtoms, string $combinedText): void
    {
        AtomMaskingCodec::assertExactMarkers($nonce, $indexedAtoms, $combinedText);
    }

    /**
     * @param list<array{marker: string, atom: ProtectedAtom}> $indexedAtoms
     * @return array{text: string, atoms: list<ProtectedAtom>}
     */
    public static function restoreMarkers(string $text, array $indexedAtoms): array
    {
        return AtomMaskingCodec::restoreMarkers($text, $indexedAtoms);
    }

    public static function assertWithinRatioCeiling(
        int $nonAtomOutputBytes,
        int $sourceProseBytes,
        int $maxRatioBps,
    ): void {
        AtomMaskingCodec::assertWithinRatioCeiling($nonAtomOutputBytes, $sourceProseBytes, $maxRatioBps);
    }
}
