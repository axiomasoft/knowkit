<?php

declare(strict_types=1);

namespace KnowKit\Distill\Application;

use KnowKit\Domain\Artifacts\ProtectedAtom;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\{DocumentRevisionRef, DomainFailure, Outcome, TextLocator};

/**
 * Collision-free placeholder masking, verbatim restoration, and ratio ceiling guards
 * shared across R0/R1/R2 distillers without horizontal distiller-to-distiller coupling.
 */
final readonly class AtomMaskingCodec
{
    public const SMALL_DOCUMENT_FLOOR_BYTES = 4096;

    /**
     * @param list<ProtectedAtom> $atoms
     * @param array{blocks: list<array{blockId: string, kind: string, text: string, locators: list<TextLocator>}>, corpusText: string} $extracted
     * @return array{
     *     nonce: string,
     *     indexedAtoms: list<array{marker: string, atom: ProtectedAtom}>,
     *     maskedBlocks: list<JsonObject>,
     *     blockLocators: array<string, list<TextLocator>>,
     *     sourceProseBytes: int,
     * }
     */
    public static function maskBlocks(DocumentRevisionRef $revisionRef, array $atoms, array $extracted): array
    {
        $nonce = self::selectCollisionFreeNonce($revisionRef, $atoms, $extracted['corpusText']);

        /** @var array<string, string> $markerByBlockId */
        $markerByBlockId = [];
        /** @var list<array{marker: string, atom: ProtectedAtom}> $indexedAtoms */
        $indexedAtoms = [];
        foreach ($atoms as $index => $atom) {
            $marker = self::markerFor($nonce, $index);
            $markerByBlockId[$atom->atomId->value] = $marker;
            $indexedAtoms[] = ['marker' => $marker, 'atom' => $atom];
        }

        $maskedBlocks = [];
        /** @var array<string, list<TextLocator>> $blockLocators */
        $blockLocators = [];
        $sourceProseBytes = 0;
        foreach ($extracted['blocks'] as $block) {
            $blockId = $block['blockId'];
            $blockLocators[$blockId] = $block['locators'];
            if (!isset($markerByBlockId[$blockId])) {
                $sourceProseBytes += strlen($block['text']);
            }
            $maskedBlocks[] = new JsonObject([
                'blockId' => $blockId,
                'kind' => $block['kind'],
                'text' => $markerByBlockId[$blockId] ?? $block['text'],
            ]);
        }

        return [
            'nonce' => $nonce,
            'indexedAtoms' => $indexedAtoms,
            'maskedBlocks' => $maskedBlocks,
            'blockLocators' => $blockLocators,
            'sourceProseBytes' => $sourceProseBytes,
        ];
    }

    /** @param list<ProtectedAtom> $atoms */
    public static function selectCollisionFreeNonce(
        DocumentRevisionRef $revisionRef,
        array $atoms,
        string $corpusText,
    ): string {
        $digestHex = $revisionRef->irDigest->value;
        $haystack = $corpusText;
        foreach ($atoms as $atom) {
            $haystack .= "\n" . $atom->content;
        }

        foreach ([8, 12, 16, 24, 32, 64] as $length) {
            $candidate = substr($digestHex, 0, $length);
            $prefix = '@@KK_ATOM_' . $candidate . '_';
            if (!str_contains($haystack, $prefix)) {
                return $candidate;
            }
        }

        throw new DomainFailure(Outcome::Incompatible, 'atom_placeholder_collision');
    }

    public static function markerFor(string $nonce, int $index): string
    {
        return '@@KK_ATOM_' . $nonce . '_' . $index . '@@';
    }

    /** @param list<array{marker: string, atom: ProtectedAtom}> $indexedAtoms */
    public static function assertExactMarkers(string $nonce, array $indexedAtoms, string $combinedText): void
    {
        foreach ($indexedAtoms as $entry) {
            if (substr_count($combinedText, $entry['marker']) !== 1) {
                throw new DomainFailure(Outcome::Incompatible, 'atom_integrity_failed');
            }
        }

        $pattern = '/@@KK_ATOM_' . preg_quote($nonce, '/') . '_[0-9]+@@/';
        $matches = [];
        $count = preg_match_all($pattern, $combinedText, $matches);
        if ($count === false || $count !== count($indexedAtoms)) {
            throw new DomainFailure(Outcome::Incompatible, 'atom_integrity_failed');
        }
    }

    /**
     * @param list<array{marker: string, atom: ProtectedAtom}> $indexedAtoms
     * @return array{text: string, atoms: list<ProtectedAtom>}
     */
    public static function restoreMarkers(string $text, array $indexedAtoms): array
    {
        $replacements = [];
        $usedAtoms = [];
        foreach ($indexedAtoms as $entry) {
            if (str_contains($text, $entry['marker'])) {
                $replacements[$entry['marker']] = $entry['atom']->content;
                $usedAtoms[] = $entry['atom'];
            }
        }
        // str_replace would rescan inserted atom text and can mint the next marker.
        if ($replacements !== []) {
            $text = strtr($text, $replacements);
        }

        return ['text' => $text, 'atoms' => $usedAtoms];
    }

    public const MAX_SMALL_DOCUMENT_FLOOR_BYTES = 1048576;

    public static function assertWithinRatioCeiling(
        int $nonAtomOutputBytes,
        int $sourceProseBytes,
        int $maxRatioBps,
        int $smallDocumentFloorBytes = self::SMALL_DOCUMENT_FLOOR_BYTES,
    ): void {
        if ($smallDocumentFloorBytes < 0 || $smallDocumentFloorBytes > self::MAX_SMALL_DOCUMENT_FLOOR_BYTES) {
            throw new \InvalidArgumentException('smallDocumentFloorBytes must be 0..' . self::MAX_SMALL_DOCUMENT_FLOOR_BYTES);
        }
        if ($sourceProseBytes <= $smallDocumentFloorBytes) {
            return;
        }
        if ($nonAtomOutputBytes * 10000 > $sourceProseBytes * $maxRatioBps) {
            throw new DomainFailure(Outcome::Incompatible, 'limit_exceeded');
        }
    }
}
