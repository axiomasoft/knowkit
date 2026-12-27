<?php
declare(strict_types=1);

namespace KnowKit\Application\Artifacts;

use KnowKit\Application\Validation\IndexedIrDocument;
use KnowKit\Domain\{DocumentRevisionRef, IrDocument, LocalId};
use KnowKit\Domain\Artifacts\{NavigationTreeArtifact, NavigationTreeNode};
use KnowKit\Domain\Contract\JsonObject;

final readonly class DeterministicOutlineBuilder
{
    /** @var array<string, true> */
    public const DEFAULT_STOPWORDS = [
        'the' => true, 'and' => true, 'for' => true, 'that' => true, 'with' => true,
        'this' => true, 'from' => true, 'are' => true, 'was' => true, 'were' => true,
        'have' => true, 'has' => true, 'had' => true, 'not' => true, 'but' => true,
        'can' => true, 'will' => true, 'into' => true, 'than' => true, 'then' => true,
        'when' => true, 'where' => true, 'which' => true, 'while' => true, 'about' => true,
        'если' => true, 'что' => true, 'это' => true, 'как' => true, 'для' => true,
        'при' => true, 'или' => true, 'все' => true, 'всех' => true, 'его' => true,
        'она' => true, 'они' => true, 'быть' => true, 'так' => true, 'уже' => true,
        'под' => true, 'над' => true, 'между' => true, 'через' => true, 'после' => true,
    ];

    /** @var array<string, true> */
    private array $stopwords;

    /** @param list<string>|null $stopwords Optional custom stopwords (null uses built-in EN/RU defaults). */
    public function __construct(
        ?array $stopwords = null,
        private int $maxTitleBytes = 96,
    ) {
        if ($maxTitleBytes < 8 || $maxTitleBytes > 512) {
            throw new \InvalidArgumentException('maxTitleBytes must be between 8 and 512');
        }
        if ($stopwords === null) {
            $this->stopwords = self::DEFAULT_STOPWORDS;
        } else {
            $map = [];
            foreach ($stopwords as $word) {
                /** @var mixed $word */
                if (!is_string($word) || trim($word) === '') {
                    throw new \InvalidArgumentException('Non-empty string stopword required');
                }
                $map[mb_strtolower(trim($word), 'UTF-8')] = true;
            }
            $this->stopwords = $map;
        }
    }

    public function build(IrDocument $ir, DocumentRevisionRef $revision): NavigationTreeArtifact
    {
        $index = IndexedIrDocument::fromDocument($ir);
        $sourceBytes = $index->totalTextBytes();
        $blocks = $index->orderedBlocks();

        /** @var array<string, bool> $headingIds */
        $headingIds = [];
        foreach ($blocks as $block) {
            if ((string) $block->get('kind') === 'heading') {
                $headingIds[(string) $block->get('blockId')] = true;
            }
        }

        if ($headingIds === []) {
            return $this->buildFallbackOutline($index, $blocks, $revision, $sourceBytes);
        }

        /** @var array<string, array{parentId: ?string, title: string, depth: int, firstUnit: ?string, lastUnit: ?string, formulaCount: int, codeCount: int, tableCount: int, terms: array<string, int>}> $sections */
        $sections = [];
        /** @var list<string> $sectionOrder */
        $sectionOrder = [];
        $currentHeadingId = null;

        foreach ($blocks as $block) {
            $blockId = (string) $block->get('blockId');
            $kind = (string) $block->get('kind');
            $text = trim($index->sliceBlockText($block, ' '));
            [$firstUnit, $lastUnit] = $this->extractUnitEndpoints($index, $block);

            if ($kind === 'heading') {
                $parentHeadingId = $this->resolveParentHeading($block, $index->blocks, $headingIds);
                $depth = $parentHeadingId !== null && isset($sections[$parentHeadingId])
                    ? min(32, $sections[$parentHeadingId]['depth'] + 1)
                    : 0;
                $title = $this->truncateTitle($text !== '' ? $text : $blockId);

                $sections[$blockId] = [
                    'parentId' => $parentHeadingId,
                    'title' => $title,
                    'depth' => $depth,
                    'firstUnit' => $firstUnit,
                    'lastUnit' => $lastUnit,
                    'formulaCount' => 0,
                    'codeCount' => 0,
                    'tableCount' => 0,
                    'terms' => [],
                ];
                $this->accumulateTerms($sections[$blockId]['terms'], $text);
                $sectionOrder[] = $blockId;
                $currentHeadingId = $blockId;
                continue;
            }

            $ownerId = $this->resolveParentHeading($block, $index->blocks, $headingIds) ?? $currentHeadingId;
            if ($ownerId === null || !isset($sections[$ownerId])) {
                continue;
            }

            if ($kind === 'formula') {
                $sections[$ownerId]['formulaCount']++;
            } elseif ($kind === 'code') {
                $sections[$ownerId]['codeCount']++;
            } elseif ($kind === 'table') {
                $sections[$ownerId]['tableCount']++;
            }

            if ($firstUnit !== null) {
                if ($sections[$ownerId]['firstUnit'] === null) {
                    $sections[$ownerId]['firstUnit'] = $firstUnit;
                }
                $sections[$ownerId]['lastUnit'] = $lastUnit ?? $firstUnit;
            }
            $this->accumulateTerms($sections[$ownerId]['terms'], $text);
        }

        $nodes = [];
        foreach ($sectionOrder as $id) {
            $sec = $sections[$id];
            $unitRange = [];
            if ($sec['firstUnit'] !== null) {
                $unitRange[] = $sec['firstUnit'];
                if ($sec['lastUnit'] !== null && $sec['lastUnit'] !== $sec['firstUnit']) {
                    $unitRange[] = $sec['lastUnit'];
                }
            }
            $nodes[] = new NavigationTreeNode(
                nodeId: new LocalId($id),
                parentId: $sec['parentId'] !== null ? new LocalId($sec['parentId']) : null,
                title: $sec['title'],
                depth: $sec['depth'],
                unitRange: $unitRange,
                formulaCount: $sec['formulaCount'],
                codeCount: $sec['codeCount'],
                tableCount: $sec['tableCount'],
                terms: $this->topTerms($sec['terms']),
            );
        }

        return new NavigationTreeArtifact($revision, $nodes, $sourceBytes);
    }

    /**
     * @param list<JsonObject> $blocks
     */
    private function buildFallbackOutline(
        IndexedIrDocument $index,
        array $blocks,
        DocumentRevisionRef $revision,
        int $sourceBytes,
    ): NavigationTreeArtifact {
        if ($blocks === []) {
            return new NavigationTreeArtifact($revision, [], $sourceBytes);
        }

        $firstUnit = null;
        $lastUnit = null;
        $formulaCount = 0;
        $codeCount = 0;
        $tableCount = 0;
        /** @var array<string, int> $terms */
        $terms = [];

        foreach ($blocks as $block) {
            $kind = (string) $block->get('kind');
            if ($kind === 'formula') {
                $formulaCount++;
            } elseif ($kind === 'code') {
                $codeCount++;
            } elseif ($kind === 'table') {
                $tableCount++;
            }
            [$u1, $u2] = $this->extractUnitEndpoints($index, $block);
            if ($u1 !== null) {
                $firstUnit ??= $u1;
                $lastUnit = $u2 ?? $u1;
            }
            $this->accumulateTerms($terms, trim($index->sliceBlockText($block, ' ')));
        }

        $unitRange = [];
        if ($firstUnit !== null) {
            $unitRange[] = $firstUnit;
            if ($lastUnit !== null && $lastUnit !== $firstUnit) {
                $unitRange[] = $lastUnit;
            }
        }

        $node = new NavigationTreeNode(
            nodeId: new LocalId('doc-root'),
            parentId: null,
            title: 'Document',
            depth: 0,
            unitRange: $unitRange,
            formulaCount: $formulaCount,
            codeCount: $codeCount,
            tableCount: $tableCount,
            terms: $this->topTerms($terms),
        );

        return new NavigationTreeArtifact($revision, [$node], $sourceBytes);
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function extractUnitEndpoints(IndexedIrDocument $index, JsonObject $block): array
    {
        $first = null;
        $last = null;
        foreach ($block->get('spans') as $span) {
            if (!$span instanceof JsonObject) {
                continue;
            }
            $unit = (string) $span->get('kind') === 'page'
                ? $index->pageLabel((string) $span->get('pageId'))
                : (string) $span->get('segmentId');
            $first ??= $unit;
            $last = $unit;
        }
        return [$first, $last];
    }

    /**
     * @param array<string, JsonObject> $blockMap
     * @param array<string, bool> $headingIds
     */
    private function resolveParentHeading(JsonObject $block, array $blockMap, array $headingIds): ?string
    {
        $visited = [];
        $parentId = $block->get('parentId');
        while (is_string($parentId) && $parentId !== '' && !isset($visited[$parentId])) {
            $visited[$parentId] = true;
            if (isset($headingIds[$parentId])) {
                return $parentId;
            }
            $parentBlock = $blockMap[$parentId] ?? null;
            $parentId = $parentBlock?->get('parentId');
        }
        return null;
    }

    private function truncateTitle(string $text): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
        if ($normalized === '') {
            return 'Untitled';
        }
        if (strlen($normalized) <= $this->maxTitleBytes) {
            return $normalized;
        }
        $cut = mb_strcut($normalized, 0, $this->maxTitleBytes - 3, 'UTF-8');
        return rtrim($cut) . '...';
    }

    /**
     * @param array<string, int> $counts
     */
    private function accumulateTerms(array &$counts, string $text): void
    {
        if ($text === '') {
            return;
        }
        $lower = preg_match('/[\x80-\xff]/', $text) === 1
            ? mb_strtolower($text, 'UTF-8')
            : strtolower($text);
        if (preg_match_all('/\p{L}[\p{L}\p{N}_-]{2,31}/u', $lower, $matches) !== false) {
            foreach ($matches[0] as $term) {
                if (isset($this->stopwords[$term])) {
                    continue;
                }
                $counts[$term] = ($counts[$term] ?? 0) + 1;
            }
        }
    }

    /**
     * @param array<string, int> $counts
     * @return list<string>
     */
    private function topTerms(array $counts): array
    {
        if ($counts === []) {
            return [];
        }
        $terms = array_keys($counts);
        usort($terms, static function (string $a, string $b) use ($counts): int {
            $cmp = $counts[$b] <=> $counts[$a];
            return $cmp !== 0 ? $cmp : strcmp($a, $b);
        });
        return array_slice($terms, 0, NavigationTreeNode::MAX_TERMS);
    }
}
