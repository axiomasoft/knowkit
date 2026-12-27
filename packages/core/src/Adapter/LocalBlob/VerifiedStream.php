<?php
declare(strict_types=1);

namespace KnowKit\Adapter\LocalBlob;

use KnowKit\Domain\{BlobRef, DomainFailure, Outcome, SourceBytes};
use KnowKit\Port\DigestVerifiedStream;

/** Private buffers only. A disclosure workflow still owns Usage commit and exact-version checks. */
final class VerifiedStream implements DigestVerifiedStream
{
    private const FATAL_READ_ERROR_CODES = [
        'digest_mismatch',
        'blob_digest_mismatch',
        'missing_extension_zstd',
    ];

    private bool $closed = false;
    private readonly BlobDecoder $decoder;
    private readonly BlobRef $ref;

    /** @param resource $handle */
    public function __construct(
        private mixed $handle,
        PrivateFilesystem $fs,
        BlobRef $ref,
        int $maxBytes,
        \Closure $authorize,
        ?BlobCompressionCodec $expectedCodec = null,
    ) {
        $this->ref = $ref;
        $codec = self::verifyHandle($this->handle, $fs, $ref, $maxBytes, $expectedCodec);
        $expectedLength = self::expectedByteLength($ref, $maxBytes);
        $this->decoder = $codec->createDecoder($this->handle, $fs, $ref, $maxBytes, $expectedLength, $authorize);
    }

    /** @param resource $handle */
    public static function verifyHandle(
        mixed $handle,
        PrivateFilesystem $fs,
        BlobRef $ref,
        int $maxBytes,
        ?BlobCompressionCodec $expectedCodec = null,
    ): BlobCompressionCodec {
        if ($expectedCodec === BlobCompressionCodec::None) {
            $fs->verify($handle, $ref, $maxBytes);
            return BlobCompressionCodec::None;
        }

        $stat = fstat($handle);
        if ($stat === false) {
            throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
        }
        $offset = ftell($handle);
        if ($offset === false || fseek($handle, 0) !== 0) {
            throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
        }
        $peek = $stat['size'] >= strlen(BlobCompressionCodec::MAGIC)
            ? fread($handle, BlobCompressionCodec::HEADER_BYTES)
            : '';
        if ($peek === false) {
            throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
        }
        if (fseek($handle, $offset) !== 0) {
            throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
        }

        $expectedLength = self::expectedByteLength($ref, $maxBytes);
        $startsWithMagic = str_starts_with($peek, BlobCompressionCodec::MAGIC);

        // In auto-detect mode, verify exact raw uncompressed identity first when file size matches
        // expectedLength so raw user payloads beginning with "KKBLOB1\0" cannot smuggle compressed headers.
        if ($expectedCodec === null && $stat['size'] === $expectedLength) {
            try {
                $fs->verify($handle, $ref, $maxBytes);
                return BlobCompressionCodec::None;
            } catch (DomainFailure $e) {
                if (!$startsWithMagic || ($e->errorCode !== 'blob_digest_mismatch' && $e->errorCode !== 'blob_length_mismatch')) {
                    throw $e;
                }
                if (fseek($handle, $offset) !== 0) {
                    throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
                }
            }
        }

        $header = BlobCompressionCodec::decodeHeader($peek);
        if ($header === null) {
            if ($expectedCodec !== null) {
                throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
            }
            $fs->verify($handle, $ref, $maxBytes);
            return BlobCompressionCodec::None;
        }

        $codec = $header['codec'];
        if ($expectedCodec !== null && $codec !== $expectedCodec) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }
        $codec->assertAvailable();

        if ($header['byteLength'] > SourceBytes::MAX_BYTES || $header['byteLength'] !== $expectedLength) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }

        $decoder = $codec->createCompressedDecoder($handle, $expectedLength);
        try {
            $decoder->verify($ref->digest->value);
        } finally {
            $decoder->detach();
        }

        if (fseek($handle, $offset) !== 0) {
            throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
        }

        return $codec;
    }

    private static function expectedByteLength(BlobRef $ref, int $maxBytes): int
    {
        $raw = $ref->byteLength->value;
        if (strlen($raw) > 19 || (int) $raw > $maxBytes) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }
        $expected = (int) $raw;
        if ((string) $expected !== $raw) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }

        return $expected;
    }

    public function read(int $maxBytes): string
    {
        if ($this->closed || $maxBytes < 1) {
            throw new \InvalidArgumentException('Open bounded stream required');
        }
        $limit = max(1, min(BlobCompressionCodec::CHUNK_BYTES, $maxBytes));
        try {
            return $this->decoder->read($limit);
        } catch (DomainFailure $e) {
            if (in_array($e->errorCode, self::FATAL_READ_ERROR_CODES, true)) {
                $this->close();
            }
            throw $e;
        }
    }

    public function eof(): bool
    {
        return $this->closed || $this->decoder->eof();
    }

    public function verifiedDigestHex(): ?string
    {
        return $this->decoder->isDigestVerified() ? $this->ref->digest->value : null;
    }

    public function close(): void
    {
        if (!$this->closed) {
            $this->decoder->detach();
            fclose($this->handle);
            $this->closed = true;
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
