<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Support;

use KnowKit\Domain\UtcInstant;

/** Canonical UTC timestamp normalization and comparison for PostgreSQL timestamptz values. */
final class PgTime
{
    private static ?\DateTimeZone $utc = null;

    public static function utc(): \DateTimeZone
    {
        return self::$utc ??= new \DateTimeZone('UTC');
    }

    public static function normalize(string $timestamp): string
    {
        return (new \DateTimeImmutable($timestamp))->setTimezone(self::utc())->format('Y-m-d\TH:i:s.u\Z');
    }

    public static function instant(string $timestamp): UtcInstant
    {
        return new UtcInstant(self::normalize($timestamp));
    }

    public static function equals(string $left, string $right): bool
    {
        return self::normalize($left) === self::normalize($right);
    }
}
