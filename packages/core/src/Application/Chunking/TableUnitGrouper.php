<?php
declare(strict_types=1);

namespace KnowKit\Application\Chunking;

use KnowKit\Domain\Contract\JsonObject;

/**
 * Groups table cells by rowspan closure into indivisible row-group chunking units.
 *
 * @internal
 * @phpstan-import-type UnitShape from StructuralChunker
 */
final readonly class TableUnitGrouper
{
    /**
     * Rowspan closure creates indivisible row groups. Referenced headers/notes are separate search context.
     *
     * @return list<UnitShape>
     */
    public function group(CanonicalMap $map, JsonObject $block): array
    {
        $table = $block->get('table');
        $cells = [];
        $byId = [];
        // IR headerRefs are local to this table, not a document-wide cell namespace.
        foreach ($table->get('cells') as $cell) {
            $cells[] = $cell;
            $byId[$cell->get('cellId')] = $cell;
        }
        usort(
            $cells,
            static fn(JsonObject $a, JsonObject $b): int => [$a->get('row'), $a->get('column'), $a->get('cellId')] <=> [$b->get('row'), $b->get('column'), $b->get('cellId')],
        );
        $units = [];
        $row = 0;
        $index = 0;
        $cellCount = count($cells);
        while ($row < $table->get('rows')) {
            $end = $row + 1;
            $group = [];
            // Cells are ordered by row, so each row group is the next contiguous slice. Rowspan growth
            // stays inside that slice; empty rows do not consume later cells.
            while ($index < $cellCount && $cells[$index]->get('row') < $end) {
                $cell = $cells[$index];
                $index++;
                $group[] = $cell;
                $end = max($end, $cell->get('row') + $cell->get('rowSpan'));
            }
            if ($group === []) {
                $row = $end;
                continue;
            }
            $units[] = $this->buildRowGroupUnit($map, $block, $group, $byId, $row, $end);
            $row = $end;
        }

        return $units;
    }

    /**
     * @param non-empty-list<JsonObject> $group
     * @param array<string, JsonObject> $byId
     * @return UnitShape
     */
    private function buildRowGroupUnit(
        CanonicalMap $map,
        JsonObject $block,
        array $group,
        array $byId,
        int $row,
        int $end,
    ): array {
        $locators = [];
        $headers = [];
        $notes = [];
        $unitsByCell = [];
        foreach ($group as $cell) {
            array_push($locators, ...$cell->get('spans'));
            foreach ($cell->get('headerRefs') as $ref) {
                $headers[$ref] = $byId[$ref];
            }
            foreach ($cell->get('noteRefs') as $ref) {
                $notes[$ref] = $map->blocks[$ref];
            }
            $unitsByCell[] = new JsonObject([
                'cellId' => $cell->get('cellId'),
                'row' => $cell->get('row'),
                'column' => $cell->get('column'),
                'rowSpan' => $cell->get('rowSpan'),
                'colSpan' => $cell->get('colSpan'),
                'header' => $cell->get('header'),
                'headerRefs' => $cell->get('headerRefs'),
                'unit' => $cell->get('unit'),
                'noteRefs' => $cell->get('noteRefs'),
            ]);
        }
        $context = $map->headings($block);
        $requiresRead = false;
        foreach (['repeated_table_header' => $headers, 'table_note' => $notes] as $role => $refs) {
            foreach ($refs as $ref) {
                if ($ref->get('spans') !== []) {
                    $context[] = $map->context($role, $map->spans($ref->get('spans')));
                } else {
                    $requiresRead = true;
                }
            }
        }
        foreach ($group as $cell) {
            if ($cell->get('unit') !== null) {
                $context[] = new JsonObject([
                    'role' => 'table_unit',
                    'origin' => 'structural_metadata',
                    'isQuote' => false,
                    'cellId' => $cell->get('cellId'),
                    'spans' => [],
                    'joiner' => null,
                    'text' => $cell->get('unit'),
                ]);
            }
        }

        return [
            'block' => $block,
            'spans' => $map->spans($locators),
            'context' => $context,
            'whole' => true,
            'requiresRead' => $requiresRead,
            'table' => ['rowRange' => [$row, $end], 'cells' => $unitsByCell],
        ];
    }
}
