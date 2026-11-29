<?php

declare(strict_types=1);

namespace KnowKit\PgVector\Vector;

/** Validates and renders configurable pgvector extension_schema SQL identifiers (default: public). */
final readonly class PgVectorSchema
{
    public static function normalize(string $extensionSchema = 'public'): string
    {
        if (preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/D', $extensionSchema) !== 1) {
            throw new \InvalidArgumentException('Safe extension_schema identifier required');
        }

        return $extensionSchema;
    }

    public static function migrationSql(string $extensionSchema = 'public'): string
    {
        $schema = self::normalize($extensionSchema);
        $path = dirname(__DIR__, 2) . '/migrations/001_pgvector_schema.sql';
        $sql = file_get_contents($path);
        if (!is_string($sql) || $sql === '') {
            throw new \RuntimeException('Unable to read pgvector migration SQL');
        }

        return str_replace('{{extension_schema}}', $schema, $sql);
    }
}
