<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Support;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Domain\UtcInstant;

/** Canonical UTC timestamp normalization, parsing, and comparison for PostgreSQL timestamptz values. */
final class PgTime
{
    private static ?\DateTimeZone $utc = null;

    public static function utc(): \DateTimeZone
    {
        return self::$utc ??= new \DateTimeZone('UTC');
    }

    public static function parse(string $timestamp): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($timestamp))->setTimezone(self::utc());
    }

    public static function normalize(string $timestamp): string
    {
        return self::parse($timestamp)->format('Y-m-d\TH:i:s.u\Z');
    }

    /** Formats a nullable UTC instant, omitting `.000000` when fractional microseconds are zero. */
    public static function formatCompact(?string $timestamp): ?string
    {
        if ($timestamp === null) {
            return null;
        }
        $date = self::parse($timestamp);
        $micros = $date->format('u');
        return $date->format('Y-m-d\TH:i:s') . ($micros === '000000' ? '' : '.' . $micros) . 'Z';
    }

    public static function instant(string $timestamp): UtcInstant
    {
        return new UtcInstant(self::normalize($timestamp));
    }

    public static function dbNow(Connection $db): UtcInstant
    {
        return self::instant((string) $db->execute('SELECT clock_timestamp()')->fetchColumn());
    }

    public static function equals(string $left, string $right): bool
    {
        return self::normalize($left) === self::normalize($right);
    }
}
