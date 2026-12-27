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
    private ?\HashContext $readHash = null;
    private bool $verified = false;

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
        if ($this->ref !== null) {
            $this->readHash = hash_init('sha256');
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
        if ($chunk !== '') {
            $this->uncompressedRead += strlen($chunk);
            if ($this->uncompressedRead > $this->expectedLength) {
                throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
            }
            if ($this->readHash !== null) {
                hash_update($this->readHash, $chunk);
            }
        }
        if ($chunk === '') {
            if ($this->uncompressedRead < $this->expectedLength) {
                throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
            }
            $this->finalizeReadHash();
            $this->streamEof = true;
        } elseif ($this->uncompressedRead >= $this->expectedLength) {
            $this->finalizeReadHash();
            $this->streamEof = true;
        }

        return $chunk;
    }

    public function eof(): bool
    {
        return $this->streamEof || $this->uncompressedRead >= $this->expectedLength || $this->rawEof();
    }

    public function isDigestVerified(): bool
    {
        return $this->verified;
    }

    private function finalizeReadHash(): void
    {
        if ($this->readHash === null || $this->ref === null) {
            return;
        }
        $digest = hash_final($this->readHash);
        $this->readHash = null;
        if ($this->uncompressedRead !== $this->expectedLength || !hash_equals($this->ref->digest->value, $digest)) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }
        $this->verified = true;
    }

    /** @param int<1, max> $limit */
    abstract protected function pullChunk(int $limit): string;

    abstract protected function rawEof(): bool;
}
