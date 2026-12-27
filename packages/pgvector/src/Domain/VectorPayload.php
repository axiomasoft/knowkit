<?php

declare(strict_types=1);

namespace KnowKit\PgVector\Domain;

use KnowKit\Domain as D;

/** pgvector stores float32. Bind the digest to those bytes, independently of JSON formatting. */
final readonly class VectorPayload
{
    public string $literal;
    public string $digest;
    public int $dimensions;
    /** @var list<float> */
    public array $values;

    public function __construct(D\Vector $vector)
    {
        self::assertSpace($vector->space);
        [$values, $bytes] = self::normalizeFloat32($vector->values, $vector->space);
        $this->values = $values;
        $this->literal = json_encode($values, JSON_THROW_ON_ERROR);
        $this->digest = hash('sha256', "knowkit:pgvector-float32:v1\0" . $bytes);
        $this->dimensions = count($values);
    }

    public static function assertSpace(D\EmbeddingSpace $space): void
    {
        if ($space->dimensions > 2000) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'pgvector_dimensions_unsupported');
        }
    }

    public static function decode(string $literal, D\SpaceRef $space): self
    {
        $rawValues = self::parseLiteral($literal, $space);
        try {
            return new self(new D\Vector($rawValues, $space));
        } catch (\InvalidArgumentException) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'stored_vector_invalid');
        }
    }

    /**
     * Lightweight verification decode: validates space/dimensions/normalization and computes
     * float32 canonical digest in a single pack/unpack pass without re-encoding JSON.
     *
     * @return array{digest: string, values: list<float>}
     */
    public static function decodeForVerification(string $literal, D\SpaceRef $space): array
    {
        self::assertSpace($space);
        $rawValues = self::parseLiteral($literal, $space);
        try {
            [$values, $bytes] = self::normalizeFloat32($rawValues, $space);
        } catch (\InvalidArgumentException) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'stored_vector_invalid');
        }

        return [
            'digest' => hash('sha256', "knowkit:pgvector-float32:v1\0" . $bytes),
            'values' => $values,
        ];
    }

    /** @return list<float|int> */
    private static function parseLiteral(string $literal, D\SpaceRef $space): array
    {
        try {
            $values = json_decode($literal, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($values) || !array_is_list($values) || count($values) !== $space->dimensions) {
                throw new \InvalidArgumentException('Vector list required');
            }
            foreach ($values as $value) {
                if (!is_int($value) && !is_float($value)) {
                    throw new \InvalidArgumentException('Numeric vector element required');
                }
                if (is_float($value) && !is_finite($value)) {
                    throw new \InvalidArgumentException('Finite numeric vector element required');
                }
            }
            /** @var list<float|int> $values */
            return $values;
        } catch (\InvalidArgumentException | \JsonException) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'stored_vector_invalid');
        }
    }

    /**
     * @param list<float|int> $input
     * @return array{0: list<float>, 1: string}
     */
    private static function normalizeFloat32(array $input, D\SpaceRef $space): array
    {
        $bytes = pack('G*', ...$input);
        $unpacked = unpack('G*', $bytes);
        if ($unpacked === false) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'vector_float32_overflow');
        }
        /** @var list<float> $values */
        $values = array_values($unpacked);
        $hadNegZero = false;
        foreach ($values as $index => $value) {
            if (!is_finite($value)) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'vector_float32_overflow');
            }
            if ($value == 0.0 && fdiv(1.0, $value) < 0.0) {
                $values[$index] = 0.0;
                $hadNegZero = true;
            }
        }
        if ($hadNegZero) {
            $bytes = pack('G*', ...$values);
        }
        // Conversion must also preserve the space's normalization invariant.
        new D\Vector($values, $space);

        return [$values, $bytes];
    }
}
