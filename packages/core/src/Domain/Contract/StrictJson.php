<?php
declare(strict_types=1);

namespace KnowKit\Domain\Contract;

/**
 * Strict UTF-8 JSON decoder for wire documents (adapted contract of AgenTools Wire/CanonicalJson
 * 2054acda51eb69eca1579c78900858c5ff3de01e: never unserialize, reject duplicate names, keep {} vs []).
 * Rejects duplicate keys, lone surrogates, NaN/Infinity, non-integer numbers, integers outside the
 * IEEE-754 safe range, depth > 64 and oversized documents. Objects decode to JsonObject, arrays to lists.
 * Error precedence (size, UTF-8, depth, syntax/number/duplicate in reading order, surrogate) is the
 * cross-language order in specs/contracts/wire-contract.md.
 */
final class StrictJson
{
    public const MAX_DEPTH = 64;
    public const SAFE_INTEGER = 9007199254740991;
    public const DEFAULT_MAX_BYTES = 1048576;

    private const SIMPLE_ESCAPES = [
        '"' => '"',
        '\\' => '\\',
        '/' => '/',
        'b' => "\x08",
        'f' => "\x0c",
        'n' => "\n",
        'r' => "\r",
        't' => "\t",
    ];
    private const STRING_STOP = "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f";

    private int $offset = 0;
    private readonly int $length;
    private bool $surrogate = false;

    private function __construct(private readonly string $text)
    {
        $this->length = strlen($text);
    }

    public static function decode(string $bytes, int $maxBytes = self::DEFAULT_MAX_BYTES): mixed
    {
        if (strlen($bytes) > $maxBytes) {
            throw new ContractViolation('document_too_large');
        }
        if (preg_match('//u', $bytes) !== 1) {
            throw new ContractViolation('invalid_utf8');
        }
        if (!str_contains($bytes, '\\u')) {
            $fast = self::tryFastDecode($bytes);
            if ($fast !== self::FAST_FALLBACK) {
                return $fast;
            }
        }
        if (self::maxDepth($bytes) > self::MAX_DEPTH) {
            throw new ContractViolation('depth_exceeded');
        }
        $parser = new self($bytes);
        $parser->whitespace();
        $value = $parser->value();
        $parser->whitespace();
        if ($parser->offset !== $parser->length) {
            throw new ContractViolation('invalid_json');
        }
        if ($parser->surrogate) {
            throw new ContractViolation('invalid_surrogate');
        }
        return $value;
    }

    private const FAST_FALLBACK = "\x00__KNOWKIT_STRICT_JSON_FALLBACK__\x00";

    /**
     * C-accelerated fast-path for valid JSON without \u escapes.
     *
     * Soundness proof for duplicate-key detection:
     * In valid RFC 8259 JSON without \u escapes, every ':' byte in $bytes is either inside a
     * string literal (S_raw) or separates an object key from its value (U). Decoding into stdClass
     * yields P <= U total object properties (with P == U iff zero duplicate keys exist) and
     * S_dec <= S_raw ':' bytes across all surviving strings. Therefore P + S_dec == substr_count($bytes, ':')
     * holds if and only if zero duplicate keys were overwritten anywhere in the document.
     * Any syntax error, float, unsafe integer, depth > MAX_DEPTH, or duplicate key falls back to
     * the pure-PHP recursive descent parser to preserve exact wire-contract error precedence.
     */
    private static function tryFastDecode(string $bytes): mixed
    {
        try {
            $decoded = json_decode($bytes, false, self::MAX_DEPTH + 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::FAST_FALLBACK;
        }
        $colons = 0;
        $ok = true;
        $converted = self::fastConvert($decoded, 0, $colons, $ok);
        if (!$ok || $colons !== substr_count($bytes, ':')) {
            return self::FAST_FALLBACK;
        }
        return $converted;
    }

    private static function fastConvert(mixed $value, int $depth, int &$colons, bool &$ok): mixed
    {
        if (is_string($value)) {
            if (str_contains($value, ':')) {
                $colons += substr_count($value, ':');
            }
            return $value;
        }
        if (is_int($value)) {
            if ($value > self::SAFE_INTEGER || $value < -self::SAFE_INTEGER) {
                $ok = false;
            }
            return $value;
        }
        if ($value === null || is_bool($value)) {
            return $value;
        }
        if (is_float($value)) {
            $ok = false;
            return null;
        }
        if ($depth >= self::MAX_DEPTH) {
            $ok = false;
            return null;
        }
        if ($value instanceof \stdClass) {
            $props = get_object_vars($value);
            $colons += count($props);
            foreach ($props as $key => $item) {
                if (is_string($key) && str_contains($key, ':')) {
                    $colons += substr_count($key, ':');
                }
                if (is_string($item)) {
                    if (str_contains($item, ':')) {
                        $colons += substr_count($item, ':');
                    }
                    continue;
                }
                if (is_int($item)) {
                    if ($item > self::SAFE_INTEGER || $item < -self::SAFE_INTEGER) {
                        $ok = false;
                        return null;
                    }
                    continue;
                }
                if ($item === null || is_bool($item)) {
                    continue;
                }
                $props[$key] = self::fastConvert($item, $depth + 1, $colons, $ok);
                if (!$ok) {
                    return null;
                }
            }
            return new JsonObject($props);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $item) {
                if (is_string($item)) {
                    if (str_contains($item, ':')) {
                        $colons += substr_count($item, ':');
                    }
                    $out[] = $item;
                    continue;
                }
                if (is_int($item)) {
                    if ($item > self::SAFE_INTEGER || $item < -self::SAFE_INTEGER) {
                        $ok = false;
                        return null;
                    }
                    $out[] = $item;
                    continue;
                }
                if ($item === null || is_bool($item)) {
                    $out[] = $item;
                    continue;
                }
                $out[] = self::fastConvert($item, $depth + 1, $colons, $ok);
                if (!$ok) {
                    return null;
                }
            }
            return $out;
        }
        $ok = false;
        return null;
    }

    private static function maxDepth(string $text): int
    {
        $depth = $deepest = 0;
        $inString = false;
        $index = 0;
        $length = strlen($text);
        while ($index < $length) {
            if ($inString) {
                $index += strcspn($text, '"\\', $index);
                if ($index >= $length) {
                    break;
                }
                if ($text[$index] === '\\') {
                    $index += 2;
                    continue;
                }
                $inString = false;
                $index++;
            } else {
                $index += strcspn($text, '"[]{}', $index);
                if ($index >= $length) {
                    break;
                }
                $char = $text[$index++];
                if ($char === '"') {
                    $inString = true;
                } elseif ($char === '[' || $char === '{') {
                    if (++$depth > $deepest) {
                        $deepest = $depth;
                    }
                } else {
                    $depth--;
                }
            }
        }
        return $deepest;
    }

    private function whitespace(): void
    {
        $this->offset += strspn($this->text, " \t\n\r", $this->offset);
    }

    private function value(): mixed
    {
        $char = $this->text[$this->offset] ?? '';
        return match ($char) {
            '{' => $this->object(),
            '[' => $this->array(),
            '"' => $this->string(),
            't' => $this->literal('true', true),
            'f' => $this->literal('false', false),
            'n' => $this->literal('null', null),
            default => $this->number(),
        };
    }

    private function literal(string $token, ?bool $value): ?bool
    {
        $len = strlen($token);
        if (substr_compare($this->text, $token, $this->offset, $len) !== 0) {
            throw new ContractViolation('invalid_json');
        }
        $this->offset += $len;
        return $value;
    }

    private function object(): JsonObject
    {
        $this->offset++;
        $pairs = [];
        $this->whitespace();
        if (($this->text[$this->offset] ?? '') === '}') {
            $this->offset++;
            return new JsonObject();
        }
        while (true) {
            if (($this->text[$this->offset] ?? '') !== '"') {
                throw new ContractViolation('invalid_json');
            }
            $name = $this->string();
            $this->whitespace();
            if (($this->text[$this->offset] ?? '') !== ':') {
                throw new ContractViolation('invalid_json');
            }
            $this->offset++;
            $this->whitespace();
            $pairs[] = [$name, $this->value()];
            $this->whitespace();
            $char = $this->text[$this->offset] ?? '';
            $this->offset++;
            if ($char === '}') {
                break;
            }
            if ($char !== ',') {
                throw new ContractViolation('invalid_json');
            }
            $this->whitespace();
        }
        $members = [];
        foreach ($pairs as [$name, $value]) {
            if (array_key_exists($name, $members)) {
                throw new ContractViolation('duplicate_key');
            }
            $members[$name] = $value;
        }
        return new JsonObject($members);
    }

    /** @return list<mixed> */
    private function array(): array
    {
        $this->offset++;
        $items = [];
        $this->whitespace();
        if (($this->text[$this->offset] ?? '') === ']') {
            $this->offset++;
            return $items;
        }
        while (true) {
            $items[] = $this->value();
            $this->whitespace();
            $char = $this->text[$this->offset] ?? '';
            $this->offset++;
            if ($char === ']') {
                return $items;
            }
            if ($char !== ',') {
                throw new ContractViolation('invalid_json');
            }
            $this->whitespace();
        }
    }

    private function string(): string
    {
        $this->offset++;
        $out = '';
        while (true) {
            $span = strcspn($this->text, self::STRING_STOP, $this->offset);
            $next = $this->offset + $span;
            if ($next >= $this->length) {
                throw new ContractViolation('invalid_json');
            }
            $stop = $this->text[$next];
            if ($stop === '"') {
                $chunk = $span === 0 ? '' : substr($this->text, $this->offset, $span);
                $this->offset = $next + 1;
                return $out === '' ? $chunk : $out . $chunk;
            }
            if ($stop !== '\\') {
                throw new ContractViolation('invalid_json');
            }
            if ($span > 0) {
                $out .= substr($this->text, $this->offset, $span);
            }
            $escape = $this->text[$next + 1] ?? '';
            $this->offset = $next + 2;
            if (isset(self::SIMPLE_ESCAPES[$escape])) {
                $out .= self::SIMPLE_ESCAPES[$escape];
            } elseif ($escape === 'u') {
                $out .= $this->unicode();
            } else {
                throw new ContractViolation('invalid_json');
            }
        }
    }

    private function hex(): int
    {
        if (strspn($this->text, '0123456789ABCDEFabcdef', $this->offset, 4) !== 4) {
            throw new ContractViolation('invalid_json');
        }
        $hex = substr($this->text, $this->offset, 4);
        $this->offset += 4;
        return (int) hexdec($hex);
    }

    private function unicode(): string
    {
        $code = $this->hex();
        if ($code >= 0xD800 && $code <= 0xDBFF) {
            if (substr($this->text, $this->offset, 2) === '\\u') {
                $saved = $this->offset;
                $this->offset += 2;
                $low = $this->hex();
                if ($low >= 0xDC00 && $low <= 0xDFFF) {
                    return mb_chr(0x10000 + (($code - 0xD800) << 10) + ($low - 0xDC00), 'UTF-8');
                }
                $this->offset = $saved;
            }
            return $this->loneSurrogate($code);
        }
        if ($code >= 0xDC00 && $code <= 0xDFFF) {
            return $this->loneSurrogate($code);
        }
        return mb_chr($code, 'UTF-8');
    }

    /** Keep lone surrogates distinct (as for Python) until the deferred invalid_surrogate rejection. */
    private function loneSurrogate(int $code): string
    {
        $this->surrogate = true;
        return chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
    }

    private function number(): int
    {
        $start = $this->offset;
        $pos = $start;
        $len = $this->length;
        if ($pos < $len && $this->text[$pos] === '-') {
            $pos++;
        }
        if ($pos >= $len) {
            throw new ContractViolation('invalid_json');
        }
        $digitStart = $pos;
        $first = $this->text[$pos];
        if ($first === '0') {
            $pos++;
        } elseif ($first >= '1' && $first <= '9') {
            $pos += 1 + strspn($this->text, '0123456789', $pos + 1);
        } else {
            throw new ContractViolation('invalid_json');
        }
        $digitEnd = $pos;
        $nonInteger = false;
        if ($pos < $len && $this->text[$pos] === '.') {
            $fracDigits = strspn($this->text, '0123456789', $pos + 1);
            if ($fracDigits > 0) {
                $pos += 1 + $fracDigits;
                $nonInteger = true;
            }
        }
        if ($pos < $len && ($this->text[$pos] === 'e' || $this->text[$pos] === 'E')) {
            $expPos = $pos + 1;
            if ($expPos < $len && ($this->text[$expPos] === '+' || $this->text[$expPos] === '-')) {
                $expPos++;
            }
            $expDigits = strspn($this->text, '0123456789', $expPos);
            if ($expDigits > 0) {
                $pos = $expPos + $expDigits;
                $nonInteger = true;
            }
        }
        $this->offset = $pos;
        if ($nonInteger) {
            throw new ContractViolation('non_integer_number');
        }
        $digitLen = $digitEnd - $digitStart;
        if ($digitLen > 16 || ($digitLen === 16 && substr_compare($this->text, '9007199254740991', $digitStart, 16) > 0)) {
            throw new ContractViolation('unsafe_integer');
        }
        return (int) substr($this->text, $start, $pos - $start);
    }
}
