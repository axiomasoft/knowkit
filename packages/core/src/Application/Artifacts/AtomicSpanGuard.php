<?php
declare(strict_types=1);

namespace KnowKit\Application\Artifacts;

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
        $wire = $ir->toWire();
        $pageTexts = [];
        foreach ($wire->get('pages') as $page) {
            if ($page instanceof JsonObject) {
                $pageTexts[(string) $page->get('pageId')] = (string) $page->get('text');
            }
        }
        $segmentTexts = [];
        foreach ($wire->get('segments') as $segment) {
            if ($segment instanceof JsonObject) {
                $segmentTexts[(string) $segment->get('segmentId')] = (string) $segment->get('text');
            }
        }

        $atoms = [];
        foreach ($wire->get('blocks') as $block) {
            if (!$block instanceof JsonObject) {
                continue;
            }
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

            $content = $this->extractAtomContent($block, $pageTexts, $segmentTexts);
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

    /**
     * @param array<string, string> $pageTexts
     * @param array<string, string> $segmentTexts
     */
    private function extractAtomContent(JsonObject $block, array $pageTexts, array $segmentTexts): string
    {
        $parts = [];
        foreach ($block->get('spans') as $span) {
            if (!$span instanceof JsonObject) {
                continue;
            }
            $kind = (string) $span->get('kind');
            $start = (int) $span->get('byteStart');
            $end = (int) $span->get('byteEnd');
            $unitText = $kind === 'page'
                ? ($pageTexts[(string) $span->get('pageId')] ?? '')
                : ($segmentTexts[(string) $span->get('segmentId')] ?? '');
            if ($unitText !== '' && $end > $start && $end <= strlen($unitText)) {
                $parts[] = substr($unitText, $start, $end - $start);
            }
        }
        $joined = implode('', $parts);
        if ((string) $block->get('kind') === 'table' && $block->has('table')) {
            $canonicalTable = Jcs::canonicalize($block->get('table'));
            return $joined !== '' ? $joined . "\n" . $canonicalTable : $canonicalTable;
        }
        return $joined;
    }
}
