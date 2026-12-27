<?php
declare(strict_types=1);

namespace KnowKit\ContextCompilers\Codec;

/**
 * Explicit registry of ContextFormatCodec implementations (ARCH-INSTALL: no auto-discovery).
 */
final class CodecRegistry
{
    /** @var array<string, ContextFormatCodec> */
    private array $codecs = [];

    /** @param list<ContextFormatCodec> $codecs */
    public function __construct(array $codecs = [])
    {
        foreach ($codecs as $codec) {
            $this->register($codec);
        }
    }

    public static function defaults(): self
    {
        return new self([
            new ToonCodec(),
            new CompactMarkdownCodec(),
            new CanonicalJsonCodec(),
        ]);
    }

    public function register(ContextFormatCodec $codec): self
    {
        $id = $codec->formatId();
        if (preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $id) !== 1) {
            throw new \InvalidArgumentException('Invalid codec formatId: ' . $id);
        }
        $this->codecs[$id] = $codec;

        return $this;
    }

    public function has(string $formatId): bool
    {
        return isset($this->codecs[$formatId]);
    }

    public function resolve(string $formatId): ContextFormatCodec
    {
        return $this->codecs[$formatId]
            ?? throw new \InvalidArgumentException('Unknown context format codec: ' . $formatId);
    }
}
