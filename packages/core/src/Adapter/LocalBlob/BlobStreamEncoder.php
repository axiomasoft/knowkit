<?php
declare(strict_types=1);

namespace KnowKit\Adapter\LocalBlob;

use KnowKit\Domain\{DomainFailure, Outcome};

/**
 * Internal streaming encoder for LocalBlobStore writes.
 *
 * @internal
 */
final class BlobStreamEncoder
{
    private ?\DeflateContext $deflate = null;
    private mixed $zstdCtx = null;

    /** @param resource $handle */
    public function __construct(
        private readonly BlobCompressionCodec $codec,
        private readonly mixed $handle,
    ) {
        $this->codec->assertAvailable();
        if ($this->codec !== BlobCompressionCodec::None) {
            self::writeAll($this->handle, str_repeat("\0", BlobCompressionCodec::HEADER_BYTES));
        }
        if ($this->codec === BlobCompressionCodec::Gzip) {
            $deflate = deflate_init(ZLIB_ENCODING_GZIP);
            if ($deflate === false) {
                throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
            }
            $this->deflate = $deflate;
        } elseif ($this->codec === BlobCompressionCodec::Zstd
            && function_exists('zstd_compress_init')
            && function_exists('zstd_compress_add')
        ) {
            $ctx = @zstd_compress_init();
            if ($ctx === false || $ctx === null) {
                throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
            }
            $this->zstdCtx = $ctx;
        }
    }

    public function write(string $chunk): void
    {
        if ($this->codec === BlobCompressionCodec::None) {
            self::writeAll($this->handle, $chunk);
            return;
        }
        if ($this->codec === BlobCompressionCodec::Gzip && $this->deflate !== null) {
            $compressed = deflate_add($this->deflate, $chunk, ZLIB_NO_FLUSH);
            if ($compressed === false) {
                throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
            }
            if ($compressed !== '') {
                self::writeAll($this->handle, $compressed);
            }
            return;
        }
        if ($this->codec === BlobCompressionCodec::Zstd) {
            if ($this->zstdCtx !== null && function_exists('zstd_compress_add')) {
                $compressed = zstd_compress_add($this->zstdCtx, $chunk);
            } elseif (function_exists('zstd_compress')) {
                $compressed = zstd_compress($chunk);
            } else {
                throw new DomainFailure(Outcome::Unavailable, 'missing_extension_zstd');
            }
            if (!is_string($compressed)) {
                throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
            }
            if ($compressed !== '') {
                self::writeAll($this->handle, $compressed);
            }
        }
    }

    public function finish(int $uncompressedLength): void
    {
        if ($this->codec === BlobCompressionCodec::Gzip && $this->deflate !== null) {
            $tail = deflate_add($this->deflate, '', ZLIB_FINISH);
            if ($tail === false) {
                throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
            }
            if ($tail !== '') {
                self::writeAll($this->handle, $tail);
            }
        } elseif ($this->codec === BlobCompressionCodec::Zstd
            && $this->zstdCtx !== null
            && function_exists('zstd_compress_add')
        ) {
            $tail = zstd_compress_add($this->zstdCtx, '', true);
            if (!is_string($tail)) {
                throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
            }
            if ($tail !== '') {
                self::writeAll($this->handle, $tail);
            }
        }
        if ($this->codec !== BlobCompressionCodec::None) {
            if (rewind($this->handle) === false) {
                throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
            }
            self::writeAll($this->handle, $this->codec->encodeHeader($uncompressedLength));
        }
    }

    /** @param resource $handle */
    private static function writeAll(mixed $handle, string $bytes): void
    {
        $offset = 0;
        $total = strlen($bytes);
        while ($offset < $total) {
            $written = @fwrite($handle, substr($bytes, $offset));
            if ($written === false || $written === 0) {
                throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
            }
            $offset += $written;
        }
    }
}
