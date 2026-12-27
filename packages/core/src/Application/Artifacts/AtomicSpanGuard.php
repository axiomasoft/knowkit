<?php
declare(strict_types=1);

namespace KnowKit\Application\Artifacts;

use KnowKit\Application\Validation\IndexedIrDocument;
use KnowKit\Domain\{DomainFailure, IrDocument, LocalId, Outcome, TextLocator};
use KnowKit\Domain\Artifacts\{DigestArtifact, PropositionSetArtifact, ProtectedAtom};
use KnowKit\Domain\Contract\{Jcs, JsonObject};
use KnowKit\Port\AtomVerifier;

final readonly class AtomicSpanGuard
{
    private const MANDATORY_KINDS = ['formula', 'code', 'table'];

    /** @return list<ProtectedAtom> */
    public function extractRequiredAtoms(IrDocument $ir): array
    {
        $index = IndexedIrDocument::fromDocument($ir);

        $atoms = [];
        foreach ($index->blocks as $block) {
            $kind = (string) $block->get('kind');
            $isMandatoryKind = in_array($kind, self::MANDATORY_KINDS, true);
            $isMetadataAtomic = false;
            if ($block->has('metadata')) {
                $meta = $block->get('metadata');
                if ($meta instanceof JsonObject && $meta->has('atomic') && $meta->get('atomic') === true) {
                    $isMetadataAtomic = true;
                }
            }
            if (!$isMandatoryKind && !$isMetadataAtomic) {
                continue;
            }

            $content = $this->extractAtomContent($index, $block);
            if ($content === '') {
                throw new DomainFailure(Outcome::Incompatible, 'atom_integrity_failed');
            }

            $firstLocator = null;
            foreach ($block->get('spans') as $span) {
                if ($span instanceof JsonObject) {
                    $firstLocator = TextLocator::fromWire($span);
                    break;
                }
            }

            $atomKind = $isMandatoryKind ? $kind : 'atomic';
            $atoms[] = ProtectedAtom::fromContent(
                atomId: new LocalId((string) $block->get('blockId')),
                kind: $atomKind,
                content: $content,
                locator: $firstLocator,
            );
        }

        return $atoms;
    }

    public function assertPreserved(
        IrDocument $ir,
        DigestArtifact|PropositionSetArtifact $artifact,
        ?AtomVerifier $verifier = null,
    ): void {
        $required = $this->extractRequiredAtoms($ir);
        if ($required === []) {
            return;
        }

        $derivedAtoms = $artifact->allVerbatimAtoms();
        $exactIndex = [];
        $byKind = [];
        foreach ($derivedAtoms as $derivedAtom) {
            $exactIndex[$derivedAtom->kind . "\0" . $derivedAtom->contentDigest->value][] = $derivedAtom;
            $byKind[$derivedAtom->kind][] = $derivedAtom;
        }

        foreach ($required as $sourceAtom) {
            if ($this->isAtomPreservedIndexed($sourceAtom, $exactIndex, $byKind, $verifier)) {
                continue;
            }
            throw new DomainFailure(Outcome::Incompatible, 'atom_integrity_failed');
        }
    }

    /**
     * @param array<string, list<ProtectedAtom>> $exactIndex
     * @param array<string, list<ProtectedAtom>> $byKind
     */
    private function isAtomPreservedIndexed(
        ProtectedAtom $sourceAtom,
        array $exactIndex,
        array $byKind,
        ?AtomVerifier $verifier,
    ): bool {
        foreach ($exactIndex[$sourceAtom->kind . "\0" . $sourceAtom->contentDigest->value] ?? [] as $derivedAtom) {
            if ($sourceAtom->equals($derivedAtom)) {
                return true;
            }
        }

        if ($verifier !== null) {
            foreach ($byKind[$sourceAtom->kind] ?? [] as $derivedAtom) {
                if ($verifier->equivalent($sourceAtom, $derivedAtom)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function extractAtomContent(IndexedIrDocument $index, JsonObject $block): string
    {
        $joined = $index->sliceBlockText($block, '');
        if ((string) $block->get('kind') === 'table' && $block->has('table')) {
            $canonicalTable = Jcs::canonicalize($block->get('table'));
            return $joined !== '' ? $joined . "\n" . $canonicalTable : $canonicalTable;
        }

        return $joined;
    }
}
