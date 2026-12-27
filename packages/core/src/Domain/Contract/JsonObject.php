<?php
declare(strict_types=1);

namespace KnowKit\Domain\Contract;

/**
 * Immutable decoded JSON object. Keeps {} distinct from [] and preserves member order;
 * member names are always exposed as strings (PHP int-like array keys are cast back).
 *
 * @implements \IteratorAggregate<string, mixed>
 */
final readonly class JsonObject implements \IteratorAggregate, \Countable
{
    /** @param array<array-key, mixed> $members */
    public function __construct(private array $members = [])
    {
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->members);
    }

    public function get(string $name): mixed
    {
        return $this->members[$name] ?? null;
    }

    public function string(string $name): string
    {
        $value = $this->members[$name] ?? null;
        if (!is_string($value)) {
            throw new ContractViolation('type', SchemaSet::pointer($name));
        }

        return $value;
    }

    public function optionalString(string $name): ?string
    {
        $value = $this->members[$name] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new ContractViolation('type', SchemaSet::pointer($name));
        }

        return $value;
    }

    public function int(string $name): int
    {
        $value = $this->members[$name] ?? null;
        if (!is_int($value)) {
            throw new ContractViolation('type', SchemaSet::pointer($name));
        }

        return $value;
    }

    public function optionalInt(string $name): ?int
    {
        $value = $this->members[$name] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_int($value)) {
            throw new ContractViolation('type', SchemaSet::pointer($name));
        }

        return $value;
    }

    public function bool(string $name): bool
    {
        $value = $this->members[$name] ?? null;
        if (!is_bool($value)) {
            throw new ContractViolation('type', SchemaSet::pointer($name));
        }

        return $value;
    }

    public function optionalBool(string $name): ?bool
    {
        $value = $this->members[$name] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_bool($value)) {
            throw new ContractViolation('type', SchemaSet::pointer($name));
        }

        return $value;
    }

    public function object(string $name): self
    {
        $value = $this->members[$name] ?? null;
        if (!$value instanceof self) {
            throw new ContractViolation('type', SchemaSet::pointer($name));
        }

        return $value;
    }

    public function optionalObject(string $name): ?self
    {
        $value = $this->members[$name] ?? null;
        if ($value === null) {
            return null;
        }
        if (!$value instanceof self) {
            throw new ContractViolation('type', SchemaSet::pointer($name));
        }

        return $value;
    }

    /** @return list<mixed> */
    public function list(string $name): array
    {
        $value = $this->members[$name] ?? null;
        if (!is_array($value) || !array_is_list($value)) {
            throw new ContractViolation('type', SchemaSet::pointer($name));
        }

        return $value;
    }

    /** @return list<mixed>|null */
    public function optionalList(string $name): ?array
    {
        $value = $this->members[$name] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new ContractViolation('type', SchemaSet::pointer($name));
        }

        return $value;
    }

    /** @return list<string> */
    public function stringList(string $name): array
    {
        $items = $this->list($name);
        $out = [];
        foreach ($items as $item) {
            if (!is_string($item)) {
                throw new ContractViolation('type', SchemaSet::pointer($name));
            }
            $out[] = $item;
        }

        return $out;
    }

    /** @return list<self> */
    public function objectList(string $name): array
    {
        $items = $this->list($name);
        $out = [];
        foreach ($items as $item) {
            if (!$item instanceof self) {
                throw new ContractViolation('type', SchemaSet::pointer($name));
            }
            $out[] = $item;
        }

        return $out;
    }

    /** @return array<array-key, mixed> */
    public function members(): array
    {
        return $this->members;
    }

    /**
     * Recursively convert JsonObject trees into plain PHP arrays without JSON round-tripping.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return self::exportArray($this->members);
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function exportArray(array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            if ($value instanceof self) {
                $out[$key] = $value->toArray();
            } elseif (is_array($value)) {
                $out[$key] = self::exportArray($value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    public function with(string $name, mixed $value): self
    {
        $members = $this->members;
        $members[$name] = $value;
        return new self($members);
    }

    public function without(string $name): self
    {
        $members = $this->members;
        unset($members[$name]);
        return new self($members);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_map(static fn(int|string $key): string => (string) $key, array_keys($this->members));
    }

    public function getIterator(): \Generator
    {
        foreach ($this->members as $name => $value) {
            yield (string) $name => $value;
        }
    }

    public function count(): int
    {
        return count($this->members);
    }

    public function equals(self $other): bool
    {
        return Jcs::canonicalize($this) === Jcs::canonicalize($other);
    }
}
