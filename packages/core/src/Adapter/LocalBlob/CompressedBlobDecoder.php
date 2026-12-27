<?php
declare(strict_types=1);

namespace KnowKit\Adapter\LocalBlob;

use KnowKit\Domain\{BlobRef, DomainFailure, Outcome};

/**
 * Shared length/digest/EOF state machine for compressed blob decoders.
 *
 * @internal
 */
abstract class CompressedBlobDecoder implements BlobDecoder
{
    protected int $uncompressedRead = 0;
    private bool $streamEof = false;

    /** @param resource $handle */
    public function __construct(
        protected readonly mixed $handle,
        protected readonly int $expectedLength,
        private readonly ?\Closure $authorize = null,
        private readonly ?BlobRef $ref = null,
    ) {
        if (fseek($this->handle, BlobCompressionCodec::HEADER_BYTES) !== 0) {
            throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
        }
    }

    public function verify(string $expectedDigest): void
    {
        $hash = hash_init('sha256');
        $total = 0;
        while (!$this->rawEof()) {
            $chunk = $this->pullChunk(BlobCompressionCodec::CHUNK_BYTES);
            if ($chunk === '') {
                break;
            }
            $total += strlen($chunk);
            $this->uncompressedRead = $total;
            if ($total > $this->expectedLength) {
                throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
            }
            hash_update($hash, $chunk);
        }
        if ($total !== $this->expectedLength || !hash_equals($expectedDigest, hash_final($hash))) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }
    }

    public function read(int $limit): string
    {
        if ($this->authorize !== null && $this->ref !== null) {
            ($this->authorize)($this->ref);
        }
        if ($this->streamEof) {
            return '';
        }
        $chunk = $this->pullChunk($limit);
        $this->uncompressedRead += strlen($chunk);
        if ($this->uncompressedRead > $this->expectedLength) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }
        if ($chunk === '') {
            if ($this->uncompressedRead < $this->expectedLength) {
                throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
            }
            $this->streamEof = true;
        } elseif ($this->uncompressedRead >= $this->expectedLength) {
            $this->streamEof = true;
        }

        return $chunk;
    }

    public function eof(): bool
    {
        return $this->streamEof || $this->uncompressedRead >= $this->expectedLength || $this->rawEof();
    }

    /** @param int<1, max> $limit */
    abstract protected function pullChunk(int $limit): string;

    abstract protected function rawEof(): bool;
}
