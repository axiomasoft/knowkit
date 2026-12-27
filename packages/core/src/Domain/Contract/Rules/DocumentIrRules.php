<?php
declare(strict_types=1);

namespace KnowKit\Domain\Contract\Rules;

use KnowKit\Domain\Contract\JsonObject;

/**
 * Semantic validation rules for Document IR 1.0 documents.
 *
 * @internal
 */
final class DocumentIrRules
{
    /** @return list<array{code: string, path: string}> */
    public static function check(JsonObject $ir): array
    {
        $errors = [];
        $pages = $segments = $blocks = $assets = [];
        foreach ($ir->get('pages') as $page) {
            $pages[$page->get('pageId')] = $page;
        }
        foreach ($ir->get('segments') as $segment) {
            $segments[$segment->get('segmentId')] = $segment;
        }
        foreach ($ir->get('blocks') as $block) {
            $blocks[$block->get('blockId')] = $block;
        }
        foreach ($ir->get('assets') as $asset) {
            $assets[$asset->get('assetId')] = true;
        }
        $tally = ['ok' => 0, 'empty' => 0, 'failed' => 0, 'skipped' => 0];
        foreach (['pages', 'segments'] as $collection) {
            foreach ($ir->get($collection) as $index => $unit) {
                $prefix = '/' . $collection . '/' . $index;
                if (hash('sha256', $unit->get('text')) !== $unit->get('textDigest')) {
                    $errors[] = ['code' => 'digest_mismatch', 'path' => $prefix . '/textDigest'];
                }
                if ($unit->get('status') === 'ok' && $unit->get('text') === '') {
                    $errors[] = ['code' => 'page_status_mismatch', 'path' => $prefix . '/status'];
                }
                if ($unit->get('status') !== 'ok' && $unit->get('text') !== '') {
                    $errors[] = ['code' => 'page_status_mismatch', 'path' => $prefix . '/text'];
                }
                $tally[$unit->get('status')]++;
            }
        }
        $pageList = $ir->get('pages');
        for ($index = 1, $count = count($pageList); $index < $count; $index++) {
            if ($pageList[$index]->get('physicalNo') <= $pageList[$index - 1]->get('physicalNo')) {
                $errors[] = ['code' => 'order_violation', 'path' => '/pages/' . $index . '/physicalNo'];
            }
        }
        $blockList = $ir->get('blocks');
        $inCycle = self::cycleMembers($blocks);
        foreach ($blockList as $index => $block) {
            $prefix = '/blocks/' . $index;
            $blockId = $block->get('blockId');
            if ($index > 0 && $block->get('order') <= $blockList[$index - 1]->get('order')) {
                $errors[] = ['code' => 'order_violation', 'path' => $prefix . '/order'];
            }
            $parent = $block->get('parentId');
            if ($parent !== null) {
                if ($parent === $blockId) {
                    $errors[] = ['code' => 'self_reference', 'path' => $prefix . '/parentId'];
                } elseif (!isset($blocks[$parent])) {
                    $errors[] = ['code' => 'unknown_reference', 'path' => $prefix . '/parentId'];
                } elseif (isset($inCycle[$blockId])) {
                    $errors[] = ['code' => 'reference_cycle', 'path' => $prefix . '/parentId'];
                }
            }
            foreach ($block->get('provenance')->get('supportingRefs') as $refIndex => $ref) {
                $refPath = $prefix . '/provenance/supportingRefs/' . $refIndex;
                if ($ref === $blockId) {
                    $errors[] = ['code' => 'self_reference', 'path' => $refPath];
                } elseif (!isset($blocks[$ref]) && !isset($assets[$ref])) {
                    $errors[] = ['code' => 'unknown_reference', 'path' => $refPath];
                }
            }
            if ($block->has('assetRefs')) {
                foreach ($block->stringList('assetRefs') as $refIndex => $ref) {
                    if (!isset($assets[$ref])) {
                        $errors[] = ['code' => 'unknown_reference', 'path' => $prefix . '/assetRefs/' . $refIndex];
                    }
                }
            }
            foreach ($block->get('spans') as $spanIndex => $span) {
                self::locator($span, $blockId, $prefix . '/spans/' . $spanIndex, $pages, $segments, $errors);
            }
            $table = $block->get('table');
            if ($table instanceof JsonObject) {
                self::table($table, $blockId, $prefix, $pages, $segments, $blocks, $errors);
            }
        }
        foreach ($ir->get('assets') as $index => $asset) {
            if ($asset->get('pageId') !== null && !isset($pages[$asset->get('pageId')])) {
                $errors[] = ['code' => 'unknown_reference', 'path' => '/assets/' . $index . '/pageId'];
            }
        }
        $coverage = $ir->get('coverage');
        $counts = $coverage->get('counts');
        $expected = [
            'processed' => $tally['ok'] + $tally['empty'],
            'empty' => $tally['empty'],
            'failed' => $tally['failed'],
            'skipped' => $tally['skipped'],
        ];
        foreach ($expected as $field => $number) {
            if ($counts->get($field) !== $number) {
                $errors[] = ['code' => 'coverage_mismatch', 'path' => '/coverage/counts/' . $field];
            }
        }
        if ($counts->has('expected') && $counts->get('expected') !== array_sum($tally)) {
            $errors[] = ['code' => 'coverage_mismatch', 'path' => '/coverage/counts/expected'];
        }
        $hasError = false;
        foreach ($coverage->get('diagnostics') as $index => $diagnostic) {
            $hasError = $hasError || $diagnostic->get('severity') === 'error';
            if ($diagnostic->has('segmentId') && !isset($segments[$diagnostic->get('segmentId')]) && !isset($pages[$diagnostic->get('segmentId')])) {
                $errors[] = ['code' => 'unknown_reference', 'path' => '/coverage/diagnostics/' . $index . '/segmentId'];
            }
        }
        if ($coverage->get('state') === 'complete'
            && ($tally['failed'] > 0 || $tally['skipped'] > 0 || $coverage->get('missingFeatures') !== [] || $hasError)) {
            $errors[] = ['code' => 'coverage_mismatch', 'path' => '/coverage/state'];
        }
        return $errors;
    }

    /**
     * @param array<string, JsonObject> $pages
     * @param array<string, JsonObject> $segments
     * @param array<string, JsonObject> $blocks
     * @param list<array{code: string, path: string}> $errors
     */
    private static function table(
        JsonObject $table,
        string $blockId,
        string $prefix,
        array $pages,
        array $segments,
        array $blocks,
        array &$errors,
    ): void {
        $headers = [];
        foreach ($table->get('cells') as $cell) {
            if ($cell->get('header') === true) {
                $headers[$cell->get('cellId')] = true;
            }
        }
        foreach ($table->get('cells') as $cellIndex => $cell) {
            $cellPath = $prefix . '/table/cells/' . $cellIndex;
            if ($cell->get('row') + $cell->get('rowSpan') > $table->get('rows')
                || $cell->get('column') + $cell->get('colSpan') > $table->get('columns')) {
                $errors[] = ['code' => 'table_cell_out_of_range', 'path' => $cellPath];
            }
            foreach ($cell->get('headerRefs') as $refIndex => $ref) {
                if (!isset($headers[$ref])) {
                    $errors[] = ['code' => 'unknown_reference', 'path' => $cellPath . '/headerRefs/' . $refIndex];
                }
            }
            foreach ($cell->get('noteRefs') as $refIndex => $ref) {
                if (!isset($blocks[$ref])) {
                    $errors[] = ['code' => 'unknown_reference', 'path' => $cellPath . '/noteRefs/' . $refIndex];
                }
            }
            foreach ($cell->get('spans') as $spanIndex => $span) {
                self::locator($span, $blockId, $cellPath . '/spans/' . $spanIndex, $pages, $segments, $errors);
            }
        }
    }

    /**
     * @param array<string, JsonObject> $pages
     * @param array<string, JsonObject> $segments
     * @param list<array{code: string, path: string}> $errors
     */
    private static function locator(JsonObject $locator, string $blockId, string $prefix, array $pages, array $segments, array &$errors): void
    {
        if ($locator->get('blockId') !== $blockId) {
            $errors[] = ['code' => 'binding_mismatch', 'path' => $prefix . '/blockId'];
        }
        if ($locator->get('kind') === 'page') {
            $page = $pages[$locator->get('pageId')] ?? null;
            if ($page === null) {
                $errors[] = ['code' => 'unknown_reference', 'path' => $prefix . '/pageId'];
                return;
            }
            if ($page->get('physicalNo') !== $locator->get('physicalNo')) {
                $errors[] = ['code' => 'binding_mismatch', 'path' => $prefix . '/physicalNo'];
            }
            if ($page->get('printedLabel') !== $locator->get('printedLabel')) {
                $errors[] = ['code' => 'binding_mismatch', 'path' => $prefix . '/printedLabel'];
            }
            $text = $page->get('text');
        } else {
            $segment = $segments[$locator->get('segmentId')] ?? null;
            if ($segment === null) {
                $errors[] = ['code' => 'unknown_reference', 'path' => $prefix . '/segmentId'];
                return;
            }
            $text = $segment->get('text');
        }
        $length = strlen($text);
        if ($locator->get('byteEnd') > $length) {
            $errors[] = ['code' => 'span_out_of_range', 'path' => $prefix . '/byteEnd'];
            return;
        }
        foreach (['byteStart', 'byteEnd'] as $field) {
            $offset = $locator->get($field);
            if ($offset < $length && (ord($text[$offset]) & 0xC0) === 0x80) {
                $errors[] = ['code' => 'utf8_boundary', 'path' => $prefix . '/' . $field];
            }
        }
    }

    /**
     * Blocks whose parent chain returns to themselves (linear in block count).
     *
     * @param array<string, JsonObject> $blocks
     * @return array<string, true>
     */
    private static function cycleMembers(array $blocks): array
    {
        $color = [];
        $inCycle = [];
        foreach ($blocks as $start => $_) {
            if (($color[$start] ?? 0) !== 0) {
                continue;
            }
            $stack = [];
            $node = $start;
            while (($color[$node] ?? 0) === 0) {
                $color[$node] = 1;
                $stack[] = $node;
                $parent = $blocks[$node]->get('parentId');
                if ($parent === null || !isset($blocks[$parent])) {
                    break;
                }
                if (($color[$parent] ?? 0) === 1) {
                    $parentId = (string) $parent;
                    for ($index = count($stack) - 1; $index >= 0; $index--) {
                        $id = (string) $stack[$index];
                        $inCycle[$id] = true;
                        if ($id === $parentId) {
                            break;
                        }
                    }
                    break;
                }
                if (($color[$parent] ?? 0) === 2) {
                    break;
                }
                $node = $parent;
            }
            while ($stack !== []) {
                $color[array_pop($stack)] = 2;
            }
        }

        return $inCycle;
    }
}
