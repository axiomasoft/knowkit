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
    private const NON_ASCII_BYTES =
        "\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8a\x8b\x8c\x8d\x8e\x8f" .
        "\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9a\x9b\x9c\x9d\x9e\x9f" .
        "\xa0\xa1\xa2\xa3\xa4\xa5\xa6\xa7\xa8\xa9\xaa\xab\xac\xad\xae\xaf" .
        "\xb0\xb1\xb2\xb3\xb4\xb5\xb6\xb7\xb8\xb9\xba\xbb\xbc\xbd\xbe\xbf" .
        "\xc0\xc1\xc2\xc3\xc4\xc5\xc6\xc7\xc8\xc9\xca\xcb\xcc\xcd\xce\xcf" .
        "\xd0\xd1\xd2\xd3\xd4\xd5\xd6\xd7\xd8\xd9\xda\xdb\xdc\xdd\xde\xdf" .
        "\xe0\xe1\xe2\xe3\xe4\xe5\xe6\xe7\xe8\xe9\xea\xeb\xec\xed\xee\xef" .
        "\xf0\xf1\xf2\xf3\xf4\xf5\xf6\xf7\xf8\xf9\xfa\xfb\xfc\xfd\xfe\xff";

    private const STRING_NEEDS_ENCODE =
        "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f" .
        "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f" .
        self::NON_ASCII_BYTES;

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
        if ($value instanceof JsonObject) {
            return self::object($value->members());
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $parts = [];
                foreach ($value as $item) {
                    $parts[] = self::canonicalize($item);
                }
                return '[' . implode(',', $parts) . ']';
            }
            return self::object($value);
        }
        throw new ContractViolation('invalid_json');
    }

    /** Canonicalize JSON text after strict decoding (duplicate names rejected, {} kept distinct from []). */
    public static function canonicalizeJson(string $json, int $maxBytes = StrictJson::DEFAULT_MAX_BYTES): string
    {
        return self::canonicalize(StrictJson::decode($json, $maxBytes));
    }

    /** @param array<array-key, mixed> $members */
    private static function object(array $members): string
    {
        if ($members === []) {
            return '{}';
        }
        $asciiOnly = true;
        $hasIntKey = false;
        foreach ($members as $key => $_) {
            if (is_int($key)) {
                $hasIntKey = true;
                continue;
            }
            if (strcspn($key, self::NON_ASCII_BYTES) !== strlen($key)) {
                $asciiOnly = false;
                break;
            }
        }
        if ($asciiOnly && !$hasIntKey) {
            if (count($members) > 1) {
                ksort($members, SORT_STRING);
            }
            $parts = [];
            foreach ($members as $key => $item) {
                $parts[] = self::string((string) $key) . ':' . self::canonicalize($item);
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
            $parts[] = self::string($key) . ':' . self::canonicalize($members[$key]);
        }
        return '{' . implode(',', $parts) . '}';
    }

    private static function utf16(string $value): string
    {
        return (string) mb_convert_encoding($value, 'UTF-16BE', 'UTF-8');
    }

    private static function string(string $value): string
    {
        if (strcspn($value, self::STRING_NEEDS_ENCODE) === strlen($value)) {
            return '"' . $value . '"';
        }
        try {
            return json_encode(
                $value,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR,
            );
        } catch (\JsonException) {
            throw new ContractViolation('invalid_utf8');
        }
    }
}
