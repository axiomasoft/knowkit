<?php
declare(strict_types=1);

namespace KnowKit\Domain;

use KnowKit\Domain\Contract\{HashDomain, JsonObject};

/** @phpstan-consistent-constructor */
readonly class Ulid implements \Stringable
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public function __construct(public string $value)
    {
        if (preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $value) !== 1) {
            throw new \InvalidArgumentException('Canonical uppercase ULID required');
        }
    }

    /**
     * Content-addressed 128-bit ULID derived from a normative HashDomain payload (no clock/randomness).
     * Encodes the leading 16 digest bytes prefixed with 00 bits into 26 Crockford base32 characters.
     */
    public static function fromHashDomain(HashDomain $domain, JsonObject $payload): static
    {
        $raw = hex2bin(substr($domain->digest($payload), 0, 32));
        if ($raw === false || strlen($raw) !== 16) {
            throw new \LogicException('Invalid digest bytes for ULID derivation');
        }
        $id = '';
        $accumulator = 0;
        // Start with 2 leading zero bits so 2 + 128 = 130 bits = 26 * 5-bit base32 characters.
        $bits = 2;
        for ($i = 0; $i < 16; $i++) {
            $accumulator = ($accumulator << 8) | ord($raw[$i]);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $id .= self::ALPHABET[($accumulator >> $bits) & 0x1F];
                $accumulator &= (1 << $bits) - 1;
            }
        }
        return new static($id);
    }

    public function __toString(): string { return $this->value; }
    public function equals(self $other): bool { return $other::class === static::class && $other->value === $this->value; }
}
