<?php
declare(strict_types=1);

namespace KnowKit\Domain;

use KnowKit\Domain\Contract\{ContractViolation, Jcs, JsonObject, StrictJson};

/** Owns canonical bytes and a deeply immutable JsonObject without re-parsing JSON. */
final readonly class FrozenJson
{
    private string $canonical;
    private JsonObject $wire;

    public function __construct(JsonObject $value)
    {
        $this->wire = self::freezeObject($value, 1);
        $this->canonical = Jcs::canonicalize($this->wire);
    }

    public function toWire(): JsonObject
    {
        return clone $this->wire;
    }

    public function canonical(): string
    {
        return $this->canonical;
    }

    public function equals(self $other): bool
    {
        return $this->canonical === $other->canonical;
    }

    /** @return array{byteLength: int} */
    public function __debugInfo(): array
    {
        return ['byteLength' => strlen($this->canonical)];
    }

    private static function freezeObject(JsonObject $object, int $depth): JsonObject
    {
        if ($depth > StrictJson::MAX_DEPTH) {
            throw new ContractViolation('depth_exceeded');
        }
        $members = [];
        foreach ($object->members() as $key => $item) {
            $members[(string) $key] = self::freezeValue($item, $depth);
        }
        return new JsonObject($members);
    }

    private static function freezeValue(mixed $value, int $depth): mixed
    {
        if ($value === null || is_bool($value) || is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            if ($value > StrictJson::SAFE_INTEGER || $value < -StrictJson::SAFE_INTEGER) {
                throw new ContractViolation('unsafe_integer');
            }
            return $value;
        }
        if (is_float($value)) {
            throw new ContractViolation('non_integer_number');
        }
        if ($value instanceof JsonObject) {
            return self::freezeObject($value, $depth + 1);
        }
        if (is_array($value)) {
            if ($depth >= StrictJson::MAX_DEPTH) {
                throw new ContractViolation('depth_exceeded');
            }
            if (array_is_list($value)) {
                $out = [];
                foreach ($value as $item) {
                    $out[] = self::freezeValue($item, $depth + 1);
                }
                return $out;
            }
            $members = [];
            foreach ($value as $key => $item) {
                $members[(string) $key] = self::freezeValue($item, $depth + 1);
            }
            return new JsonObject($members);
        }
        throw new ContractViolation('invalid_json');
    }
}
