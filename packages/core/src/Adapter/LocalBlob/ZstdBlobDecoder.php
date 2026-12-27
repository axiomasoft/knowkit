<?php
declare(strict_types=1);

namespace KnowKit\Adapter\LocalBlob;

use KnowKit\Domain\{BlobRef, DomainFailure, Outcome};

/**
 * Zstd streaming decoder with bounded expansion buffering.
 *
 * @internal
 */
final class ZstdBlobDecoder extends CompressedBlobDecoder
{
    public const COMPRESSED_SLICE_BYTES = 4096;

    private mixed $context = null;
    private string $buffer = '';

    /** @param resource $handle */
    public function __construct(
        mixed $handle,
        int $expectedLength,
        ?\Closure $authorize = null,
        ?BlobRef $ref = null,
    ) {
        BlobCompressionCodec::Zstd->assertAvailable();
        if (!function_exists('zstd_uncompress_init') || !function_exists('zstd_uncompress_add')) {
            throw new DomainFailure(Outcome::Unavailable, 'missing_extension_zstd');
        }
        parent::__construct($handle, $expectedLength, $authorize, $ref);
        $ctx = @zstd_uncompress_init();
        if ($ctx === false || $ctx === null) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }
        $this->context = $ctx;
    }

    protected function pullChunk(int $limit): string
    {
        if (!function_exists('zstd_uncompress_add')) {
            throw new DomainFailure(Outcome::Unavailable, 'missing_extension_zstd');
        }
        while (strlen($this->buffer) < $limit && !feof($this->handle)) {
            $compressed = @fread($this->handle, self::COMPRESSED_SLICE_BYTES);
            if ($compressed === false) {
                throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
            }
            if ($compressed === '') {
                if (!feof($this->handle)) {
                    throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
                }
                break;
            }
            $decoded = @zstd_uncompress_add($this->context, $compressed);
            if (!is_string($decoded)) {
                $this->buffer = '';
                throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
            }
            if ($this->uncompressedRead + strlen($this->buffer) + strlen($decoded) > $this->expectedLength) {
                $this->buffer = '';
                throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
            }
            $this->buffer .= $decoded;
        }
        $chunk = substr($this->buffer, 0, $limit);
        $this->buffer = substr($this->buffer, strlen($chunk));

        return $chunk;
    }

    protected function rawEof(): bool
    {
        return $this->buffer === '' && feof($this->handle);
    }

    public function detach(): void
    {
        $this->context = null;
        $this->buffer = '';
    }
}
