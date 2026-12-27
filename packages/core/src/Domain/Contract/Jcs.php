<?php
declare(strict_types=1);

namespace KnowKit\Domain\Contract;

/**
 * RFC 8785 JSON Canonicalization Scheme for the KnowKit integer-only wire profile.
 * Keys sort by UTF-16 code units; strings are emitted literally except '"', '\', and C0 controls
 * (short escapes or lowercase \u00XX); no Unicode normalization. Floats are rejected
 * (non_integer_number) and integers must stay within +/-(2^53-1); bigints travel as decimal strings.
 * Adapted from the AgenTools CanonicalJson port contract (2054acda51eb69eca1579c78900858c5ff3de01e);
 * core keeps its own encoder because its runtime is vendor-free.
 */
final class Jcs
{
    private const JSON_STRING_FLAGS =
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR;

    /** Accepts any PHP value; anything outside the JSON integer profile is rejected with a typed violation. */
    public static function canonicalize(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            if ($value > StrictJson::SAFE_INTEGER || $value < -StrictJson::SAFE_INTEGER) {
                throw new ContractViolation('unsafe_integer');
            }
            return (string) $value;
        }
        if (is_float($value)) {
            throw new ContractViolation('non_integer_number');
        }
        if (is_string($value)) {
            return self::string($value);
        }
        $hasNulKey = false;
        $prepared = self::prepare($value, $hasNulKey);
        if ($hasNulKey) {
            return self::canonicalizeManual($value);
        }
        try {
            return json_encode($prepared, self::JSON_STRING_FLAGS);
        } catch (\JsonException) {
            throw new ContractViolation('invalid_utf8');
        }
    }

    /** Canonicalize JSON text after strict decoding (duplicate names rejected, {} kept distinct from []). */
    public static function canonicalizeJson(string $json, int $maxBytes = StrictJson::DEFAULT_MAX_BYTES): string
    {
        return self::canonicalize(StrictJson::decode($json, $maxBytes));
    }

    private static function prepare(mixed $value, bool &$hasNulKey): mixed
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
            return self::prepareObject($value->members(), $hasNulKey);
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $out = [];
                foreach ($value as $item) {
                    if ($item === null || is_bool($item) || is_string($item)) {
                        $out[] = $item;
                    } elseif (is_int($item)) {
                        if ($item > StrictJson::SAFE_INTEGER || $item < -StrictJson::SAFE_INTEGER) {
                            throw new ContractViolation('unsafe_integer');
                        }
                        $out[] = $item;
                    } else {
                        $out[] = self::prepare($item, $hasNulKey);
                    }
                }
                return $out;
            }
            return self::prepareObject($value, $hasNulKey);
        }
        throw new ContractViolation('invalid_json');
    }

    /** @param array<array-key, mixed> $members */
    private static function prepareObject(array $members, bool &$hasNulKey): \stdClass
    {
        if ($members === []) {
            return new \stdClass();
        }
        $joined = implode('', array_keys($members));
        if (str_contains($joined, "\x00")) {
            $hasNulKey = true;
            return new \stdClass();
        }
        $asciiOnly = preg_match('/[\x80-\xff]/', $joined) !== 1;
        if ($asciiOnly) {
            if (count($members) > 1) {
                ksort($members, SORT_STRING);
            }
            foreach ($members as $key => $item) {
                if ($item === null || is_bool($item) || is_string($item)) {
                    continue;
                }
                if (is_int($item)) {
                    if ($item > StrictJson::SAFE_INTEGER || $item < -StrictJson::SAFE_INTEGER) {
                        throw new ContractViolation('unsafe_integer');
                    }
                    continue;
                }
                $members[$key] = self::prepare($item, $hasNulKey);
            }
            return (object) $members;
        }
        $keys = array_map(static fn(int|string $key): string => (string) $key, array_keys($members));
        $encoded = [];
        foreach ($keys as $key) {
            $encoded[$key] = self::utf16($key);
        }
        usort($keys, static fn(string $left, string $right): int => strcmp($encoded[$left], $encoded[$right]));
        $sorted = [];
        foreach ($keys as $key) {
            $sorted[$key] = self::prepare($members[$key], $hasNulKey);
        }
        return (object) $sorted;
    }

    private static function canonicalizeManual(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            if ($value > StrictJson::SAFE_INTEGER || $value < -StrictJson::SAFE_INTEGER) {
                throw new ContractViolation('unsafe_integer');
            }
            return (string) $value;
        }
        if (is_float($value)) {
            throw new ContractViolation('non_integer_number');
        }
        if (is_string($value)) {
            return self::string($value);
        }
        if ($value instanceof JsonObject) {
            return self::object($value->members());
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $parts = [];
                foreach ($value as $item) {
                    $parts[] = self::canonicalizeManual($item);
                }
                return '[' . implode(',', $parts) . ']';
            }
            return self::object($value);
        }
        throw new ContractViolation('invalid_json');
    }

    /** @param array<array-key, mixed> $members */
    private static function object(array $members): string
    {
        if ($members === []) {
            return '{}';
        }
        $hasIntKey = false;
        foreach ($members as $key => $_) {
            if (is_int($key)) {
                $hasIntKey = true;
                break;
            }
        }
        $asciiOnly = preg_match('/[\x80-\xff]/', implode('', array_keys($members))) !== 1;
        if ($asciiOnly && !$hasIntKey) {
            if (count($members) > 1) {
                ksort($members, SORT_STRING);
            }
            $parts = [];
            foreach ($members as $key => $item) {
                $parts[] = self::string((string) $key) . ':' . self::canonicalizeManual($item);
            }
            return '{' . implode(',', $parts) . '}';
        }
        $keys = array_map(static fn(int|string $key): string => (string) $key, array_keys($members));
        if ($asciiOnly) {
            sort($keys, SORT_STRING);
        } else {
            $encoded = [];
            foreach ($keys as $key) {
                $encoded[$key] = self::utf16($key);
            }
            usort($keys, static fn(string $left, string $right): int => strcmp($encoded[$left], $encoded[$right]));
        }
        $parts = [];
        foreach ($keys as $key) {
            $parts[] = self::string($key) . ':' . self::canonicalizeManual($members[$key]);
        }
        return '{' . implode(',', $parts) . '}';
    }

    private static function utf16(string $value): string
    {
        return (string) mb_convert_encoding($value, 'UTF-16BE', 'UTF-8');
    }

    private static function string(string $value): string
    {
        try {
            return json_encode($value, self::JSON_STRING_FLAGS);
        } catch (\JsonException) {
            throw new ContractViolation('invalid_utf8');
        }
    }
}
