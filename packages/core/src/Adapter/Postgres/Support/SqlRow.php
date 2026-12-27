<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Support;

use KnowKit\Domain\Contract\{JsonObject, StrictJson};

/** Typed column extractors for PDO associative rows. */
final class SqlRow
{
    /** @param array<string, mixed> $row */
    public static function str(array $row, string $column): string
    {
        return (string) ($row[$column] ?? throw new \LogicException("Missing column: {$column}"));
    }

    /** @param array<string, mixed> $row */
    public static function nullableStr(array $row, string $column): ?string
    {
        if (!array_key_exists($column, $row) || $row[$column] === null) {
            return null;
        }
        return (string) $row[$column];
    }

    /** @param array<string, mixed> $row */
    public static function bool(array $row, string $column): bool
    {
        return (bool) ($row[$column] ?? throw new \LogicException("Missing column: {$column}"));
    }

    /** @param array<string, mixed> $row */
    public static function int(array $row, string $column): int
    {
        return (int) ($row[$column] ?? throw new \LogicException("Missing column: {$column}"));
    }

    /** @param array<string, mixed> $row */
    public static function json(array $row, string $column, int $maxBytes = 4_194_304): JsonObject
    {
        return StrictJson::decode(self::str($row, $column), $maxBytes);
    }
}
