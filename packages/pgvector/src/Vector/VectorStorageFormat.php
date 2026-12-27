<?php

declare(strict_types=1);

namespace KnowKit\PgVector\Vector;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Domain as D;

/** Centralizes pgvector storage format metadata (table, columns, operators, and quantization). */
enum VectorStorageFormat: string
{
    case Float32 = 'float32';
    case Halfvec = 'halfvec';
    case BinaryQuantized = 'binary_quantized';

    public static function fromString(string $format): self
    {
        return self::tryFrom($format)
            ?? throw new D\DomainFailure(D\Outcome::Incompatible, 'storage_format_unsupported');
    }

    public function table(Connection $db): string
    {
        return match ($this) {
            self::Float32 => $db->table('vector_documents'),
            self::Halfvec => $db->table('vector_documents_halfvec'),
            self::BinaryQuantized => $db->table('vector_documents_binary'),
        };
    }

    public function selectColumns(): string
    {
        return match ($this) {
            self::Float32, self::Halfvec => 'v.embedding::text AS vector_literal',
            self::BinaryQuantized => 'v.quantized::text AS quantized_bits, v.rescore_halfvec::text AS vector_literal',
        };
    }

    /** @param list<float|int> $values */
    public static function bitString(array $values): string
    {
        $bits = '';
        foreach ($values as $value) {
            $bits .= $value > 0 ? '1' : '0';
        }

        return $bits;
    }
}
