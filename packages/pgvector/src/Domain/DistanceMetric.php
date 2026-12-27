<?php

declare(strict_types=1);

namespace KnowKit\PgVector\Domain;

/** Supported pgvector distance metrics and their SQL operators / HNSW opclasses. */
enum DistanceMetric: string
{
    case L2 = 'l2';
    case Cosine = 'cosine';
    case InnerProduct = 'inner_product';

    public function operator(string $extensionSchema = 'public'): string
    {
        $op = match ($this) {
            self::L2 => '<->',
            self::Cosine => '<=>',
            self::InnerProduct => '<#>',
        };

        return "OPERATOR({$extensionSchema}.{$op})";
    }

    public function vectorOpsClass(string $extensionSchema = 'public'): string
    {
        $ops = match ($this) {
            self::L2 => 'vector_l2_ops',
            self::Cosine => 'vector_cosine_ops',
            self::InnerProduct => 'vector_ip_ops',
        };

        return "{$extensionSchema}.{$ops}";
    }

    public function halfvecOpsClass(string $extensionSchema = 'public'): string
    {
        $ops = match ($this) {
            self::L2 => 'halfvec_l2_ops',
            self::Cosine => 'halfvec_cosine_ops',
            self::InnerProduct => 'halfvec_ip_ops',
        };

        return "{$extensionSchema}.{$ops}";
    }

    public function allowsNegativeDistance(): bool
    {
        return $this === self::InnerProduct;
    }
}
